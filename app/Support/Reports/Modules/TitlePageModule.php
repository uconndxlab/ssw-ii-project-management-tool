<?php

namespace App\Support\Reports\Modules;

use App\Enums\CertificationDuty;
use App\Enums\PrivilegeScopeType;
use App\Models\Activity;
use App\Models\Agreement;
use App\Models\Program;
use App\Models\User;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TitlePageModule extends BaseReportModule
{
    /** @var array<string, string> People source => default heading; the editor shows the same defaults. */
    public const SOURCE_HEADINGS = [
        'national_coaches' => 'National Coaches',
        'activity_deliverers' => 'Activity Deliverers',
        'principal_investigators' => 'Principal Investigators',
        'agreement_staff' => 'Agreement Staff',
        'custom' => 'People',
    ];

    public const SUBTITLE = 'Technical Assistance & Training Report';

    /** @var list<string> */
    private const PERIOD_DISPLAYS = ['full', 'months', 'custom'];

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

    public function pickFields(): array
    {
        return ['selected_user_ids' => ['noun' => 'person', 'model' => User::class]];
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        $custom = $config['people_source'] === 'custom';
        // Chosen people only print with "Choose people", and the dates only without custom text.
        $issues = $custom ? parent::issues($saved, $config, $data, $context) : [];
        if ($config['period_display'] !== 'custom' || $config['period_label_override'] === '') {
            $issues = [...$issues, ...$this->periodIssues($config['period_start'], $config['period_end'], $this->carbonDate($context->periodStart), $this->carbonDate($context->periodEnd))];
        }
        if ($data['people'] === [] && ! $this->hasMissingPicks($issues)) {
            $issues[] = new ReportIssue(
                'people_source',
                $custom ? 'Nobody is chosen' : 'No '.mb_strtolower(self::SOURCE_HEADINGS[$config['people_source']]).' found for this report',
                'Add names, or the title page leaves this row off.',
            );
        }

        return $issues;
    }

    public function defaultConfig(ReportContext $context): array
    {
        return [
            'agreement_title' => '',
            'subtitle' => '',
            'period_start' => '',
            'period_end' => '',
            'period_display' => 'full',
            'period_label_override' => '',
            'people_heading' => '',
            'people_source' => 'national_coaches',
            'selected_user_ids' => [],
            'custom_people' => [],
            'show_program_badges' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $source = $this->stringValue($config['people_source'] ?? null);
        $source = array_key_exists($source, self::SOURCE_HEADINGS) ? $source : 'national_coaches';
        $override = $this->stringValue($config['period_label_override'] ?? null);
        if ($override !== '') {
            $override = $this->textOverride($override, $this->periodLabel(['period_display' => 'full'] + $config, $context));
        }
        $display = $this->stringValue($config['period_display'] ?? null);
        if (! in_array($display, self::PERIOD_DISPLAYS, true)) {
            $display = $override !== '' ? 'custom' : 'full';
        }

        $userIds = $this->intList($config['selected_user_ids'] ?? []);

        return [
            'agreement_title' => $this->textOverride($config['agreement_title'] ?? null, $context->agreement()->name),
            'subtitle' => $this->textOverride($config['subtitle'] ?? null, self::SUBTITLE),
            'period_start' => $this->periodOverride($config['period_start'] ?? null, $context->periodStart),
            'period_end' => $this->periodOverride($config['period_end'] ?? null, $context->periodEnd),
            'period_display' => $display,
            'period_label_override' => $override,
            'people_heading' => $this->textOverride($config['people_heading'] ?? null, self::SOURCE_HEADINGS[$source]),
            'people_source' => $source,
            'selected_user_ids' => $userIds === [] ? [] : $this->selectionIds($userIds, $this->selectablePeople($context->agreement())->pluck('id')->all()),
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

        $source = $config['people_source'];
        $people = $this->appendNames(match ($source) {
            'custom' => $this->namesForIds($config['selected_user_ids']),
            'activity_deliverers' => $this->names($deliverers),
            'principal_investigators' => $this->names($investigators),
            'agreement_staff' => $this->names($staff),
            default => $this->names($coaches),
        }, $config['custom_people']);
        $defaultHeading = self::SOURCE_HEADINGS[$source];

        return [
            'agreement_title' => $config['agreement_title'] !== '' ? $config['agreement_title'] : $agreement->name,
            'subtitle' => $this->filledString($config['subtitle'], self::SUBTITLE),
            'period_label' => $this->periodLabel($config, $context),
            'default_period_label' => $this->periodLabel(['period_display' => 'full'] + $config, $context),
            'period_range_invalid' => $this->periodOverrideInvalid($config, $context),
            'people_heading' => $this->filledString($config['people_heading'], $defaultHeading),
            'default_people_heading' => $defaultHeading,
            'people' => $people,
            'empty_sources' => array_keys(array_filter([
                'national_coaches' => $coaches->isEmpty(),
                'activity_deliverers' => $deliverers->isEmpty(),
                'principal_investigators' => $investigators->isEmpty(),
                'agreement_staff' => $staff->isEmpty(),
            ])),
            'programs' => $this->involvedPrograms($agreement, $context),
            'show_program_badges' => $config['show_program_badges'],
            'is_pdf' => $context->isPdf,
            'available_users' => $this->selectablePeople($agreement),
        ];
    }

    /**
     * Everyone who can be chosen: on the agreement now, or on any of its activities whatever the report's dates.
     *
     * @return Collection<int, User>
     */
    private function selectablePeople(Agreement $agreement): Collection
    {
        $onActivities = User::query()
            ->whereIn('id', $agreement->activities()->select('activities.user_id'))
            ->orWhereHas('activities.agreements', fn (Builder $query) => $query->whereKey($agreement->id))
            ->get();

        return $this->sortUsers($agreement->allUsers()
            ->concat($this->assignedCoaches($agreement))
            ->concat($agreement->principalInvestigators)
            ->concat($onActivities));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function outlineSubtitle(array $config, ReportContext $context): string
    {
        $title = $this->stringValue($config['agreement_title'] ?? null);

        return $title !== '' ? $title : $context->agreement()->name;
    }

    protected function viewName(): string
    {
        return 'title-page';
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
        if (($config['period_display'] ?? 'full') === 'custom' && $override !== '') {
            return $override;
        }

        [$from, $to] = $this->titlePeriod($config, $context);
        $label = ($config['period_display'] ?? 'full') === 'months'
            ? $this->monthSpanLabel($from, $to)
            : $this->rangeLabel($from, $to);

        return $label !== '' ? $label : 'Reporting period not set';
    }

    /**
     * Dates the title page should print. A start or end left blank uses the report date.
     * An end before the start is ignored and the report dates are used instead.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function titlePeriod(array $config, ReportContext $context): array
    {
        $reportFrom = $this->carbonDate($context->periodStart);
        $reportTo = $this->carbonDate($context->periodEnd);
        if ($this->periodOverrideInvalid($config, $context)) {
            return [$reportFrom, $reportTo];
        }

        $start = $this->dateString($config['period_start'] ?? null);
        $end = $this->dateString($config['period_end'] ?? null);

        return [
            $start !== '' ? $this->configDate($start) : $reportFrom,
            $end !== '' ? $this->configDate($end) : $reportTo,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function periodOverrideInvalid(array $config, ReportContext $context): bool
    {
        $start = $this->dateString($config['period_start'] ?? null);
        $end = $this->dateString($config['period_end'] ?? null);
        if ($start === '' && $end === '') {
            return false;
        }

        $from = $start !== '' ? $this->configDate($start) : $this->carbonDate($context->periodStart);
        $to = $end !== '' ? $this->configDate($end) : $this->carbonDate($context->periodEnd);

        return $from instanceof Carbon && $to instanceof Carbon && $to->lt($from);
    }

    /**
     * The editor shows the report date in the picker, so that date saves as blank and keeps following the report.
     */
    private function periodOverride(mixed $value, mixed $reportDate): string
    {
        $date = $this->dateString($value);

        return $date !== '' && $date === $this->carbonDate($reportDate)?->toDateString() ? '' : $date;
    }

    private function monthSpanLabel(?Carbon $from, ?Carbon $to): string
    {
        if ($from !== null && $to !== null) {
            if ($from->year !== $to->year) {
                return $from->format('M Y').' – '.$to->format('M Y');
            }

            if ($from->month === $to->month) {
                return $from->format('F Y');
            }

            return $from->format('F').' – '.$to->format('F Y');
        }

        $single = $from ?? $to;

        return $single instanceof Carbon ? $single->format('F Y') : '';
    }
}
