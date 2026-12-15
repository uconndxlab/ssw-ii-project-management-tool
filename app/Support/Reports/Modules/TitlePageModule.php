<?php

namespace App\Support\Reports\Modules;

use App\Enums\CertificationDuty;
use App\Enums\PrivilegeScopeType;
use App\Models\Activity;
use App\Models\Agreement;
use App\Models\Program;
use App\Models\User;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class TitlePageModule implements ReportModule
{
    use InterpretsReportConfig;

    public const FALLBACK_DELIVERERS = 'No national coaches are assigned. Showing people who delivered activities in this period.';

    public const FALLBACK_STAFF = 'No national coaches or activity deliverers were found. Showing agreement staff.';

    /** @var list<string> */
    private const SOURCES = [
        'national_coaches',
        'activity_deliverers',
        'principal_investigators',
        'agreement_staff',
        'custom',
    ];

    public function key(): string
    {
        return 'title_page';
    }

    public function label(): string
    {
        return 'Title Page';
    }

    public function description(): string
    {
        return 'Cover page with agreement title, reporting period, coaches, and involved programs.';
    }

    public function icon(): string
    {
        return 'bi-file-earmark-richtext';
    }

    public function allowsMultiple(): bool
    {
        return false;
    }

    public function orientation(): string
    {
        return 'portrait';
    }

    public function supports(Model $reportable): bool
    {
        return $reportable instanceof Agreement;
    }

    public function defaultConfig(ReportContext $context): array
    {
        return [
            'agreement_title' => $context->agreement()->name,
            'subtitle' => 'Technical Assistance & Training Report',
            'period_label_override' => '',
            'people_heading' => 'National Coaches',
            'people_source' => 'national_coaches',
            'selected_user_ids' => [],
            'custom_people' => [],
            'show_program_badges' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $source = $this->stringValue($config['people_source'] ?? null);

        return [
            'agreement_title' => $this->stringValue($config['agreement_title'] ?? null),
            'subtitle' => $this->stringValue($config['subtitle'] ?? null, 'Technical Assistance & Training Report'),
            'period_label_override' => $this->stringValue($config['period_label_override'] ?? null),
            'people_heading' => $this->filledString($config['people_heading'] ?? null, 'National Coaches'),
            'people_source' => in_array($source, self::SOURCES, true) ? $source : 'national_coaches',
            'selected_user_ids' => $this->intList($config['selected_user_ids'] ?? []),
            'custom_people' => $this->appendNames([], $this->cleanLines($config['custom_people'] ?? [])),
            'show_program_badges' => $this->boolValue($config['show_program_badges'] ?? true, true),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $agreement = $context->agreement();
        $agreement->loadMissing(['programs', 'principalInvestigators', 'users', 'teams.users']);

        $coaches = $this->assignedCoaches($agreement);
        $deliverers = $this->activityDeliverers($context);
        $staff = $this->sortUsers($agreement->allUsers());
        $investigators = $this->sortUsers($agreement->principalInvestigators);

        $note = null;
        if ($config['people_source'] === 'custom') {
            $people = $this->namesForIds($config['selected_user_ids']);
        } else {
            [$people, $note] = $this->peopleForSource($config['people_source'], $coaches, $deliverers, $investigators, $staff);
        }

        $people = $this->appendNames($people, $config['custom_people']);

        return [
            'agreement_title' => $config['agreement_title'] !== '' ? $config['agreement_title'] : $agreement->name,
            'subtitle' => $config['subtitle'],
            'period_label' => $this->periodLabel($config, $context),
            'people_heading' => $config['people_heading'],
            'people' => $people,
            'programs' => $this->involvedPrograms($agreement, $context),
            'show_program_badges' => $config['show_program_badges'],
            'resolved_source_note' => $note,
            'is_pdf' => $context->isPdf,
            'available_users' => $this->sortUsers($staff->concat($coaches)->concat($deliverers)->concat($investigators)),
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        $title = $this->stringValue($config['agreement_title'] ?? null);

        return $title !== '' ? $title : $context->agreement()->name;
    }

    public function printView(): string
    {
        return 'reports.modules.print.title-page';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.title-page';
    }

    /**
     * @param  Collection<int, User>  $coaches
     * @param  Collection<int, User>  $deliverers
     * @param  Collection<int, User>  $investigators
     * @param  Collection<int, User>  $staff
     * @return array{0: list<string>, 1: ?string}
     */
    private function peopleForSource(string $source, Collection $coaches, Collection $deliverers, Collection $investigators, Collection $staff): array
    {
        if ($source === 'activity_deliverers') {
            return [$this->names($deliverers), null];
        }

        if ($source === 'principal_investigators') {
            return [$this->names($investigators), null];
        }

        if ($source === 'agreement_staff') {
            return [$this->names($staff), null];
        }

        if ($source === 'custom') {
            return [[], null];
        }

        if ($coaches->isNotEmpty()) {
            return [$this->names($coaches), null];
        }

        if ($deliverers->isNotEmpty()) {
            return [$this->names($deliverers), self::FALLBACK_DELIVERERS];
        }

        return [$this->names($staff), self::FALLBACK_STAFF];
    }

    /**
     * @return Collection<int, User>
     */
    private function assignedCoaches(Agreement $agreement): Collection
    {
        $agreement->loadMissing([
            'certificationCandidates.candidate.enrollments.supervisingCoach',
            'programs.projects',
            'users',
            'teams.users',
        ]);

        /** @var Collection<int, User> $coaches */
        $coaches = collect();

        foreach ($agreement->certificationCandidates as $roster) {
            $enrollments = $roster->candidate?->enrollments;
            if ($enrollments === null) {
                continue;
            }

            foreach ($enrollments as $enrollment) {
                $coach = $enrollment->supervisingCoach;
                if ($coach instanceof User) {
                    $coaches->push($coach);
                }
            }
        }

        $memberIds = $agreement->allUsers()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        if ($memberIds !== []) {
            $programIds = $agreement->programs->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
            $projectIds = $agreement->programs
                ->flatMap(fn (Program $program) => $program->projects->pluck('id'))
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $dutyCoaches = User::query()
                ->where('active', true)
                ->whereIn('id', $memberIds)
                ->whereHas('certificationDuties', function (Builder $query) use ($programIds, $projectIds): void {
                    $query->where('duty', CertificationDuty::Coach)
                        ->whereNull('revoked_at')
                        ->where(function (Builder $scope) use ($programIds, $projectIds): void {
                            $scope->where('scope_type', PrivilegeScopeType::System);

                            if ($programIds !== []) {
                                $scope->orWhere(fn (Builder $inner): Builder => $inner
                                    ->where('scope_type', PrivilegeScopeType::Program)
                                    ->whereIn('scope_id', $programIds));
                            }

                            if ($projectIds !== []) {
                                $scope->orWhere(fn (Builder $inner): Builder => $inner
                                    ->where('scope_type', PrivilegeScopeType::Project)
                                    ->whereIn('scope_id', $projectIds));
                            }
                        });
                })
                ->get();

            foreach ($dutyCoaches as $coach) {
                $coaches->push($coach);
            }
        }

        return $this->sortUsers($coaches);
    }

    /**
     * @return Collection<int, User>
     */
    private function activityDeliverers(ReportContext $context): Collection
    {
        /** @var Collection<int, User> $users */
        $users = collect();
        $activities = $context->baseActivitiesQuery()->with(['participants', 'user'])->get();

        foreach ($activities as $activity) {
            foreach ($activity->participants as $participant) {
                $users->push($participant);
            }

            if ($activity->user instanceof User) {
                $users->push($activity->user);
            }
        }

        return $this->sortUsers($users);
    }

    /**
     * @return Collection<int, Program>
     */
    private function involvedPrograms(Agreement $agreement, ReportContext $context): Collection
    {
        $activityPrograms = $context->baseActivitiesQuery()
            ->with('programs')
            ->get()
            ->flatMap(fn (Activity $activity) => $activity->programs);

        return $agreement->programs
            ->concat($activityPrograms)
            ->unique('id')
            ->sortBy(fn (Program $program): string => mb_strtolower($program->name))
            ->values();
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function namesForIds(array $ids): array
    {
        $users = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        $names = [];

        foreach ($ids as $id) {
            $user = $users->get($id);
            if ($user instanceof User) {
                $names[] = $user->name;
            }
        }

        return $names;
    }

    /**
     * @param  Collection<int, User>  $users
     * @return Collection<int, User>
     */
    private function sortUsers(Collection $users): Collection
    {
        return $users
            ->unique('id')
            ->sortBy(fn (User $user): string => mb_strtolower($user->name))
            ->values();
    }

    /**
     * @param  Collection<int, User>  $users
     * @return list<string>
     */
    private function names(Collection $users): array
    {
        $names = [];
        foreach ($users as $user) {
            $names[] = $user->name;
        }

        return $names;
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $extra
     * @return list<string>
     */
    private function appendNames(array $names, array $extra): array
    {
        $seen = [];
        foreach ($names as $name) {
            $seen[mb_strtolower($name)] = true;
        }

        foreach ($extra as $name) {
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $names[] = $name;
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function periodLabel(array $config, ReportContext $context): string
    {
        $override = $this->stringValue($config['period_label_override'] ?? null);
        if ($override !== '') {
            return $override;
        }

        $label = $this->rangeLabel(
            $this->carbonDate($context->periodStart),
            $this->carbonDate($context->periodEnd),
        );

        return $label !== '' ? $label : 'Reporting period not set';
    }
}
