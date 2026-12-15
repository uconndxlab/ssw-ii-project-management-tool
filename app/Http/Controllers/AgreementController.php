<?php

namespace App\Http\Controllers;

use App\Enums\ProgramScopeMode;
use App\Http\Requests\AgreementRequest;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementAttachment;
use App\Models\AgreementCertificationCandidate;
use App\Models\AgreementDeliverable;
use App\Models\Certificate;
use App\Models\CertificateEnrollment;
use App\Models\ContactFamily;
use App\Models\KfsAccount;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Project;
use App\Models\ReportRequest;
use App\Models\State;
use App\Models\SubActivity;
use App\Models\Team;
use App\Models\User;
use App\Services\AgreementDuplicationService;
use App\Services\CertificationAssignmentSyncService;
use App\Services\DeliverableContributionService;
use App\Services\PrivateFileService;
use App\Support\ActivityTypeDuration;
use App\Support\AgreementDeliverableDisplay;
use App\Support\AgreementOverview;
use App\Support\Authorization\AccessReasons;
use App\Support\Authorization\ScopeSync;
use App\Support\CarbonDate;
use App\Support\DeliverableActivityHistogram;
use App\Support\DeliverableAssignmentTargets;
use App\Support\DeliverableHistoryScope;
use App\Support\ProjectProgramScope;
use App\Support\Reports\AgreementReportListing;
use App\Support\TablePagination;
use App\Support\TextSort;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AgreementController extends Controller
{
    public function __construct(
        private DeliverableContributionService $deliverableContributionService,
        private AgreementDuplicationService $agreementDuplicationService,
        private PrivateFileService $privateFiles,
        private CertificationAssignmentSyncService $certificationAssignmentSync,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Agreement::class);

        $user = $this->actor();
        $query = Agreement::query()
            ->visibleTo($user)
            ->with([
                'states',
                'programs.projects:id,name',
                'principalInvestigators:id,name',
            ]);
        $user->access()->applyAgreementIndexVisibility($query);

        if ($request->filled('active')) {
            $query->where('agreements.active', $request->input('active') === '1');
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                    ->orWhereHas('states', fn ($stateQuery) => $stateQuery->whereLike('name', "%{$search}%"))
                    ->orWhereHas('programs.projects', fn ($projectQuery) => $projectQuery->whereLike('name', "%{$search}%"))
                    ->orWhereHas('programs', fn ($programQuery) => $programQuery->whereLike('name', "%{$search}%"));
            });
        }

        if ($request->filled('state_id')) {
            $query->whereHas('states', fn ($q) => $q->where('states.id', $request->integer('state_id')));
        }

        if ($request->filled('project_id')) {
            $projectId = (int) $request->input('project_id');
            $query->where(function ($q) use ($projectId) {
                $q->whereHas('programs.projects', fn ($relation) => $relation->where('projects.id', $projectId))
                    ->orWhere('agreements.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        if ($request->filled('program_id')) {
            $programId = (int) $request->input('program_id');
            $query->where(function ($q) use ($programId) {
                $q->whereHas('programs', fn ($relation) => $relation->where('programs.id', $programId))
                    ->orWhere('agreements.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        $sort = $request->input('sort', 'name');
        $direction = $request->input('direction', 'asc') === 'desc' ? 'desc' : 'asc';

        $this->applyAgreementIndexSort($query, $sort, $direction);

        $agreements = $query->paginate(TablePagination::perPage($request))->withQueryString();
        $roleReasons = AccessReasons::forPage($agreements->getCollection(), $this->actor());

        if ($request->header('HX-Request') === 'true' && $request->input('partial') !== 'filters') {
            return view('agreements.partials.table', compact('agreements', 'roleReasons', 'sort', 'direction'));
        }

        $states = State::query()->get(['id', 'name'])->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values();
        $filterProjects = Project::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);
        $filterPrograms = Program::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);

        if ($request->header('HX-Request') === 'true' && $request->input('partial') === 'filters') {
            return view('agreements.partials.filters', compact(
                'states',
                'filterProjects',
                'filterPrograms',
                'sort',
                'direction',
            ));
        }

        return view('agreements.index', compact(
            'agreements', 'roleReasons',
            'states',
            'filterProjects',
            'filterPrograms',
            'sort',
            'direction',
        ));
    }

    /**
     * @param  Builder<Agreement>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applyAgreementIndexSort(Builder $query, string $sort, string $direction): void
    {
        match ($sort) {
            'start_date' => $query->orderBy('agreements.start_date', $direction),
            'end_date' => $query->orderBy('agreements.end_date', $direction),
            'active' => $query->orderBy('agreements.active', $direction)->orderBy(TextSort::lower('agreements.name'), 'asc'),
            'projects' => $query->orderByRaw($this->minAgreementProjectNameSql().($direction === 'desc' ? ' DESC' : ' ASC')),
            'programs' => $query->orderByRaw($this->minAgreementProgramNameSql().($direction === 'desc' ? ' DESC' : ' ASC')),
            'states' => $query->orderByRaw($this->minAgreementStateNameSql().($direction === 'desc' ? ' DESC' : ' ASC')),
            'principal_investigators' => $query->orderByRaw($this->minAgreementPrincipalInvestigatorNameSql().($direction === 'desc' ? ' DESC' : ' ASC')),
            default => $query->orderBy(TextSort::lower('agreements.name'), $direction),
        };
    }

    /**
     * @return literal-string
     */
    private function minAgreementProjectNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM projects p
            INNER JOIN program_project pp ON pp.project_id = p.id
            INNER JOIN agreement_program ap ON ap.program_id = pp.program_id AND ap.agreement_id = agreements.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minAgreementProgramNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM programs p
            INNER JOIN agreement_program ap ON ap.program_id = p.id AND ap.agreement_id = agreements.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minAgreementStateNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(s.name))
            FROM states s
            INNER JOIN agreement_state ast ON ast.state_id = s.id AND ast.agreement_id = agreements.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minAgreementPrincipalInvestigatorNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(u.name))
            FROM users u
            INNER JOIN agreement_principal_investigator api ON api.user_id = u.id AND api.agreement_id = agreements.id
        ), '')";
    }

    public function create(): View
    {
        // Admin-only authorization
        $this->authorize('create', Agreement::class);

        return view('agreements.create', $this->agreementFormData());
    }

    public function store(AgreementRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $validated['active'] = $request->boolean('active', true);
        $validated['coi_required'] = $request->boolean('coi_required');
        $validated['coi_approved'] = $request->boolean('coi_approved');

        [$agreement, $allocationWarnings] = DB::transaction(function () use ($validated) {
            $agreement = Agreement::create([
                'name' => $validated['name'],
                'active' => $validated['active'],
                'program_scope_mode' => $validated['program_scope_mode'],
                'abstract' => $validated['abstract'] ?? null,
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'extension_start_date' => $validated['extension_start_date'] ?? null,
                'extension_end_date' => $validated['extension_end_date'] ?? null,
                'time_tracking_mode' => $validated['time_tracking_mode'] === 'none' ? null : $validated['time_tracking_mode'],
                'require_payor' => $validated['require_payor'],
                'require_payee' => $validated['require_payee'],
                'coi_required' => $validated['coi_required'],
                'coi_approved' => $validated['coi_required'] && $validated['coi_approved'],
            ]);

            $this->syncAgreementRelations($agreement, $validated);
            $this->softUnassignDeliverableUsersOutsideAgreementMembership($agreement);
            $this->syncAgreementCertificationCandidates($agreement, $validated['certification_candidates'] ?? []);
            $allocationWarnings = $this->syncAgreementDeliverables($agreement, $validated['deliverables'] ?? []);
            $freshAgreement = $agreement->fresh();
            assert($freshAgreement instanceof Agreement);
            $this->deliverableContributionService->syncForAgreement($freshAgreement);

            return [$agreement, $allocationWarnings];
        });

        $this->syncAgreementAttachments($agreement, $request);

        return redirect()
            ->route('agreements.edit', $agreement)
            ->with('success', 'Agreement created')
            ->with('success_detail', 'You can now add deliverables below.')
            ->with('allocation_warnings', $allocationWarnings);
    }

    public function show(Request $request, Agreement $agreement): View
    {
        $this->authorize('view', $agreement);

        $reportData = [];
        if ($this->actor()->can('create', [ReportRequest::class, $agreement])) {
            $reportData = AgreementReportListing::data(
                $agreement,
                $request->query('report_sort'),
                $request->query('report_direction'),
            );

            if ($request->header('HX-Target') === 'agreement-reports') {
                return view('agreements.partials.reporting-tab', ['agreement' => $agreement] + $reportData);
            }
        }

        $agreement->load([
            'organizations',
            'organizationKfsAccounts',
            'states',
            'programs.projects',
            'users',
            'teams.users',
            'deliverables.contactFamily',
            'deliverables.activityType',
            'deliverables.subActivity',
            'deliverables.program',
            'deliverables.users',
            'deliverables.teams',
            'deliverables.contributions.contributor',
            'deliverables.contributions.activityHistory',
            'attachments',
            'certificationCandidates.candidate.enrollments.certificate.programs',
            'certificationCandidates.candidate.enrollments.supervisingCoach',
            'principalInvestigators',
        ]);

        $recentActivities = $agreement->activities()
            ->visibleTo($this->actor())
            ->with(['subActivity', 'activityType.contactFamily', 'user', 'participants', 'agreements'])
            ->orderByRecentDisplay()
            ->limit(5)
            ->get();

        $programs = Program::query()
            ->whereHas('activities', fn ($activityQuery) => $activityQuery->whereHas(
                'agreements',
                fn ($agreementQuery) => $agreementQuery->where('agreements.id', $agreement->id),
            ))
            ->orderBy(TextSort::lower('name'))
            ->get();

        $lifetimeTotals = [
            'activities' => $agreement->activities()->count(),
        ];

        [$deliverableFrom, $deliverableTo] = $this->deliverableWindow($request, $agreement);
        $deliverableGroups = AgreementDeliverableDisplay::buildGroupedProgress(
            $agreement,
            $deliverableFrom,
            $deliverableTo
        );
        $deliverableActivityBuckets = DeliverableActivityHistogram::buildAgreementBuckets($agreement);
        $startDate = CarbonDate::parse($agreement->start_date);
        $effectiveEnd = CarbonDate::parse($agreement->extension_end_date ?? $agreement->end_date);
        $extensionEnd = CarbonDate::parse($agreement->extension_end_date);
        $usingExtendedEnd = $extensionEnd
            && $deliverableTo
            && $deliverableTo->toDateString() === $extensionEnd->toDateString();

        $certificationRosterDisplay = $this->certificationRosterDisplay($agreement);
        $overview = new AgreementOverview($agreement, $this->actor());
        $overviewGroups = $deliverableGroups;
        if ($request->query->has('from') || $request->query->has('to')) {
            [$overviewFrom, $overviewTo] = $this->deliverableWindow(new Request, $agreement);
            $overviewGroups = AgreementDeliverableDisplay::buildGroupedProgress($agreement, $overviewFrom, $overviewTo);
        }

        return view('agreements.show', compact(
            'agreement',
            'recentActivities',
            'programs',
            'lifetimeTotals',
            'deliverableGroups',
            'deliverableActivityBuckets',
            'deliverableFrom',
            'deliverableTo',
            'usingExtendedEnd',
            'certificationRosterDisplay',
        ) + $reportData + [
            'overviewDeliverables' => $overview->deliverableSummary($overviewGroups),
            'overviewTimeline' => $overview->activityTimeline(),
            'overviewStaff' => $overview->staff(),
            'overviewOrganizations' => $overview->organizations(),
            'restrictedActivityCount' => $overview->restrictedActivityCount(),
            'missingAgreementDates' => ! $startDate || ! $effectiveEnd,
            'startDateAfterToday' => $startDate
                && $startDate->toDateString() > now()->toDateString(),
        ]);
    }

    /**
     * Compact assignment summary for the agreement show page: each roster candidate with the
     * enrollments whose certificate applies to this agreement's own effective program scope and
     * is visible to the viewer. Not a progress view — no percentages or completion counts.
     *
     * @return Collection<int, array{roster: AgreementCertificationCandidate, enrollments: Collection<int, CertificateEnrollment>, restricted_count: int}>
     */
    private function certificationRosterDisplay(Agreement $agreement): Collection
    {
        $agreementMode = $agreement->program_scope_mode;
        $agreementProgramIds = $agreementMode === ProgramScopeMode::All
            ? Program::query()->where('active', true)->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
            : $agreement->programs->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $visibleCertificateIds = Certificate::query()->visibleTo($this->actor())->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return $agreement->certificationCandidates->map(function (AgreementCertificationCandidate $roster) use ($agreementMode, $agreementProgramIds, $visibleCertificateIds) {
            $candidate = $roster->candidate;
            $enrollmentModels = $candidate !== null ? $candidate->enrollments->all() : [];

            $applicable = collect($enrollmentModels)->filter(function (CertificateEnrollment $enrollment) use ($agreementMode, $agreementProgramIds) {
                $certificate = $enrollment->certificate;

                if ($certificate === null) {
                    return false;
                }

                return ProjectProgramScope::scopedEntityVisibleToCertificatePrograms(
                    $certificate->program_scope_mode,
                    $certificate->programs->pluck('id'),
                    $agreementMode,
                    $agreementProgramIds,
                );
            })->values();

            $enrollments = $applicable->filter(fn (CertificateEnrollment $enrollment) => in_array($enrollment->certificate_id, $visibleCertificateIds, true))->values();

            return ['roster' => $roster, 'enrollments' => $enrollments, 'restricted_count' => $applicable->count() - $enrollments->count()];
        })->values();
    }

    public function edit(Agreement $agreement): View
    {
        // Admin-only authorization
        $this->authorize('update', $agreement);

        return view('agreements.edit', $this->agreementFormData($agreement));
    }

    public function duplicate(Agreement $agreement): RedirectResponse
    {
        $this->authorize('duplicate', $agreement);

        $copy = $this->agreementDuplicationService->duplicate($agreement, $this->actor());

        return redirect()
            ->route('agreements.edit', $copy)
            ->with('success', 'Agreement duplicated')
            ->with('success_detail', 'Review the copy and save any changes.');
    }

    public function update(AgreementRequest $request, Agreement $agreement): RedirectResponse
    {
        $validated = $request->validated();
        $validated['active'] = $request->boolean('active');
        $validated['coi_required'] = $request->boolean('coi_required');
        $validated['coi_approved'] = $request->boolean('coi_approved');

        $allocationWarnings = DB::transaction(function () use ($agreement, $validated) {
            $agreement->update([
                'name' => $validated['name'],
                'active' => $validated['active'],
                'program_scope_mode' => $validated['program_scope_mode'],
                'abstract' => $validated['abstract'] ?? null,
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'extension_start_date' => $validated['extension_start_date'] ?? null,
                'extension_end_date' => $validated['extension_end_date'] ?? null,
                'time_tracking_mode' => $validated['time_tracking_mode'] === 'none' ? null : $validated['time_tracking_mode'],
                'require_payor' => $validated['require_payor'],
                'require_payee' => $validated['require_payee'],
                'coi_required' => $validated['coi_required'],
                'coi_approved' => $validated['coi_required'] && $validated['coi_approved'],
            ]);

            $this->syncAgreementRelations($agreement, $validated);
            $this->softUnassignDeliverableUsersOutsideAgreementMembership($agreement);
            $this->syncAgreementCertificationCandidates($agreement, $validated['certification_candidates'] ?? []);

            return $this->syncAgreementDeliverables($agreement, $validated['deliverables'] ?? []);
        });

        $freshAgreement = $agreement->fresh();
        assert($freshAgreement instanceof Agreement);
        $this->deliverableContributionService->syncForAgreement($freshAgreement);
        $this->syncAgreementAttachments($agreement, $request);

        $redirect = $this->redirectAfterSave($agreement, 'Agreement updated');

        if (! empty($allocationWarnings)) {
            $redirect->with('allocation_warnings', $allocationWarnings);
        }

        return $redirect;
    }

    private function syncAgreementAttachments(Agreement $agreement, Request $request): void
    {
        /** @var list<mixed> $deletedAttachmentIdsInput */
        $deletedAttachmentIdsInput = $request->input('deleted_attachment_ids', []);
        $deletedAttachmentIds = collect($deletedAttachmentIdsInput)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        if (! empty($deletedAttachmentIds)) {
            $agreement->attachments()
                ->whereIn('id', $deletedAttachmentIds)
                ->get()
                ->each(function ($attachment) {
                    $attachment->delete();
                });
        }

        if ($request->hasFile('attachments')) {
            foreach ($request->file('attachments') as $file) {
                if (! $file->isValid()) {
                    throw ValidationException::withMessages([
                        'attachments' => 'One or more attachments failed to upload. Check the file size and try again.',
                    ]);
                }

                $agreement->attachments()->create([
                    'filename' => $file->getClientOriginalName(),
                    'file_path' => $this->privateFiles->store($file, 'agreement-attachments'),
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'file_size' => $file->getSize(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncAgreementRelations(Agreement $agreement, array $validated): void
    {
        ScopeSync::applyTo(
            $this->actor(),
            $agreement,
            ProgramScopeMode::from($validated['program_scope_mode'] ?? ProgramScopeMode::Specific->value),
            $validated['program_ids'] ?? [],
        );

        /** @var list<mixed> $organizationIdsInput */
        $organizationIdsInput = $validated['organization_ids'] ?? [];
        $organizationIds = collect($organizationIdsInput)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        /** @var list<mixed> $payorSourceIdsInput */
        $payorSourceIdsInput = $validated['organization_payor_source_ids'] ?? [];
        $payorSourceIds = collect($payorSourceIdsInput)
            ->map(fn ($id) => (int) $id)
            ->unique();
        /** @var list<mixed> $recipientIdsInput */
        $recipientIdsInput = $validated['organization_recipient_ids'] ?? [];
        $recipientIds = collect($recipientIdsInput)
            ->map(fn ($id) => (int) $id)
            ->unique();

        $organizationSync = $organizationIds
            ->mapWithKeys(fn (int $organizationId) => [
                $organizationId => [
                    'payor_source' => $payorSourceIds->contains($organizationId),
                    'recipient' => $recipientIds->contains($organizationId),
                ],
            ])
            ->all();

        $agreementKfsAccounts = $this->resolveKfsAccounts($validated['kfs_numbers'] ?? []);
        $agreementKfsByNumber = $agreementKfsAccounts->keyBy(fn (KfsAccount $account) => strtoupper($account->number));

        $agreement->organizations()->sync($organizationSync);
        $agreement->kfsAccounts()->sync($agreementKfsAccounts->pluck('id')->all());
        $this->syncAgreementOrganizationKfsAssignments(
            $agreement,
            $organizationIds->all(),
            $validated['organization_kfs_numbers'] ?? [],
            $agreementKfsByNumber
        );
        $agreement->states()->sync($validated['state_ids'] ?? []);

        $teamIds = array_values(array_unique($validated['team_ids'] ?? []));
        $teamUserIds = collect();

        if (! empty($teamIds)) {
            $teamUserIds = Team::query()
                ->whereKey($teamIds)
                ->with(['users:id'])
                ->get()
                ->flatMap(fn (Team $team) => $team->users->pluck('id'))
                ->unique()
                ->values();
        }

        /** @var list<mixed> $directUserIdsInput */
        $directUserIdsInput = $validated['user_ids'] ?? [];
        $directUserIds = collect($directUserIdsInput)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => ! $teamUserIds->contains($id))
            ->unique()
            ->values()
            ->all();

        $agreement->users()->sync($directUserIds);
        $agreement->teams()->sync($teamIds);
        $agreement->principalInvestigators()->sync($validated['principal_investigator_ids'] ?? []);

        $loggingFieldIds = $validated['agreement_logging_field_ids'] ?? [];
        $requiredFieldIds = $validated['required_agreement_logging_field_ids'] ?? [];
        $syncData = [];
        foreach (array_values(array_unique($loggingFieldIds)) as $index => $fieldId) {
            $syncData[$fieldId] = [
                'is_required' => in_array($fieldId, $requiredFieldIds),
                'sort_order' => $index + 1,
            ];
        }
        $agreement->agreementLoggingFields()->sync($syncData);
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return Collection<int, KfsAccount>
     */
    private function resolveKfsAccounts(array $values)
    {
        $numbers = collect($values)
            ->filter(fn ($value) => is_string($value) || is_numeric($value))
            ->map(fn ($value) => strtoupper(trim((string) $value)))
            ->filter()
            ->unique()
            ->values();

        if ($numbers->isEmpty()) {
            return collect();
        }

        return $numbers->map(function (string $number) {
            return KfsAccount::query()->firstOrCreate([
                'number' => $number,
            ]);
        })->values();
    }

    /**
     * @param  array<int, int>  $selectedOrganizationIds
     * @param  array<string, mixed>  $organizationKfsNumbers
     * @param  Collection<string, KfsAccount>  $agreementKfsByNumber
     */
    private function syncAgreementOrganizationKfsAssignments(
        Agreement $agreement,
        array $selectedOrganizationIds,
        array $organizationKfsNumbers,
        $agreementKfsByNumber,
    ): void {
        $rows = [];
        $selectedOrganizationIdSet = collect($selectedOrganizationIds)
            ->map(fn ($id) => (int) $id)
            ->unique();

        foreach ($organizationKfsNumbers as $organizationId => $numbers) {
            $normalizedOrganizationId = (int) $organizationId;

            if (! $selectedOrganizationIdSet->contains($normalizedOrganizationId) || ! is_array($numbers)) {
                continue;
            }

            $normalizedNumbers = collect($numbers)
                ->filter(fn ($value) => is_string($value) || is_numeric($value))
                ->map(fn ($value) => strtoupper(trim((string) $value)))
                ->filter()
                ->unique()
                ->values();

            foreach ($normalizedNumbers as $number) {
                $account = $agreementKfsByNumber->get($number);

                if (! $account) {
                    continue;
                }

                $rows[] = [
                    'agreement_id' => $agreement->id,
                    'organization_id' => $normalizedOrganizationId,
                    'kfs_account_id' => $account->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        DB::table('agreement_organization_kfs_account')
            ->where('agreement_id', $agreement->id)
            ->delete();

        if ($rows !== []) {
            DB::table('agreement_organization_kfs_account')->insert($rows);
        }
    }

    private function softUnassignDeliverableUsersOutsideAgreementMembership(Agreement $agreement): void
    {
        $agreement->loadMissing(['users', 'teams.users', 'deliverables.users']);

        $memberUserIds = $agreement->users
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->merge(
                $agreement->teams->flatMap(
                    fn (Team $team) => $team->users->pluck('id')->map(fn ($id) => (int) $id)
                )
            )
            ->unique();

        foreach ($agreement->deliverables as $deliverable) {
            foreach ($deliverable->users as $user) {
                if ($user->pivot?->unassigned_at || $memberUserIds->contains((int) $user->id)) {
                    continue;
                }

                $deliverable->users()->updateExistingPivot($user->id, [
                    'unassigned_at' => now(),
                ]);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $deliverables
     * @return list<string>
     */
    private function syncAgreementDeliverables(Agreement $agreement, array $deliverables): array
    {
        $agreement->loadMissing(['agreementActivityHistories', 'programs:id']);
        $selectedProgramIds = $agreement->programs->pluck('id')->map(fn ($id) => (int) $id)->all();
        $scopedActivityTypes = ActivityType::query()->with(['programs:id', 'subActivities.programs:id'])->get();

        $existingDeliverables = $agreement->deliverables()
            ->with(['users', 'teams', 'contributions'])
            ->get()
            ->keyBy('id');
        $retainedDeliverableIds = collect();
        $histories = $agreement->agreementActivityHistories;
        $allocationWarnings = [];

        foreach ($deliverables as $row) {
            $rowId = isset($row['id']) && $row['id'] !== '' ? (int) $row['id'] : null;
            $markedForDeletion = filter_var($row['_delete'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $rowHasContent = $this->deliverableRowHasContent($row);

            if ($markedForDeletion) {
                if ($rowId && $existingDeliverables->has($rowId)) {
                    $deliverable = $existingDeliverables->get($rowId);
                    if ($deliverable instanceof AgreementDeliverable) {
                        $this->retireOrDeleteDeliverable($deliverable, $histories);
                    }
                }

                continue;
            }

            if (! $rowHasContent) {
                continue;
            }

            $timeBasis = ($row['metric_type'] ?? null) === 'time'
                ? ($row['time_basis'] ?? 'observed')
                : 'observed';
            $allottedTimeUnit = null;

            // determine which ats are in scope then determine the allotted time unit
            if ($timeBasis === 'allotted') {
                $contactFamilyId = ! empty($row['contact_family_id']) ? (int) $row['contact_family_id'] : null;
                $activityTypeId = ! empty($row['activity_type_id']) ? (int) $row['activity_type_id'] : null;
                $activityTypesInScope = ActivityTypeDuration::filterActivityTypesInScope(
                    $scopedActivityTypes,
                    $contactFamilyId,
                    $activityTypeId,
                    $selectedProgramIds
                );

                $allottedTimeUnit = ActivityTypeDuration::normalizeAllottedTimeUnit(
                    $contactFamilyId,
                    $activityTypeId,
                    $activityTypesInScope,
                    $row['allotted_time_unit'] ?? null,
                    ! empty($row['sub_activity_id']) ? (int) $row['sub_activity_id'] : null
                );
            }

            $data = [
                'activity_type_id' => $row['activity_type_id'] ?? null,
                'sub_activity_id' => $row['sub_activity_id'] ?? null,
                'contact_family_id' => $row['contact_family_id'] ?? null,
                'program_id' => $row['program_id'] ?? null,
                'metric_type' => $row['metric_type'] ?? null,
                'time_basis' => $timeBasis,
                'allotted_time_unit' => $allottedTimeUnit,
                'contribution_basis' => $row['contribution_basis'] ?? null,
                'user_grouping_mode' => ($row['contribution_basis'] ?? null) === 'user'
                    ? ($row['user_grouping_mode'] ?? null)
                    : null,
                'include_additional_time' => filter_var($row['include_additional_time'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'target_quantity' => $row['target_quantity'] ?? null,
                'suggested_due_date' => $row['suggested_due_date'] ?? null,
                'sort_order' => $row['sort_order'] ?? 0,
                'notes' => $row['notes'] ?? null,
                'retired_at' => null,
            ];

            $isNewDeliverable = ! $rowId || ! $existingDeliverables->has($rowId);

            if ($rowId && $existingDeliverables->has($rowId)) {
                $deliverable = $existingDeliverables->get($rowId);

                if ($deliverable instanceof AgreementDeliverable) {
                    if (DeliverableHistoryScope::hasMatchingHistory($histories, $deliverable)) {
                        $data = array_merge($data, [
                            'contact_family_id' => $deliverable->contact_family_id,
                            'activity_type_id' => $deliverable->activity_type_id,
                            'sub_activity_id' => $deliverable->sub_activity_id,
                            'program_id' => $deliverable->program_id,
                            'metric_type' => $deliverable->metric_type,
                            'time_basis' => $deliverable->time_basis,
                            'allotted_time_unit' => $deliverable->allotted_time_unit,
                            'contribution_basis' => $deliverable->contribution_basis,
                            'user_grouping_mode' => $deliverable->user_grouping_mode,
                            'include_additional_time' => (bool) $deliverable->include_additional_time,
                        ]);
                    }

                    $deliverable->update($data);
                    $this->syncDeliverableParticipants($deliverable, $row, $isNewDeliverable);
                    $deliverable->load(['users', 'teams']);
                    $warning = $this->describeDeliverableAllocationWarning($deliverable, $agreement);
                    if ($warning !== null) {
                        $allocationWarnings[] = $warning;
                    }
                    $retainedDeliverableIds->push($deliverable->id);
                }
            } else {
                $deliverable = $agreement->deliverables()->create($data);
                $this->syncDeliverableParticipants($deliverable, $row, $isNewDeliverable);
                $deliverable->load(['users', 'teams']);
                $warning = $this->describeDeliverableAllocationWarning($deliverable, $agreement);
                if ($warning !== null) {
                    $allocationWarnings[] = $warning;
                }
                $retainedDeliverableIds->push($deliverable->id);
            }
        }

        $staleDeliverableIds = $existingDeliverables->keys()->diff($retainedDeliverableIds)->values();
        if ($staleDeliverableIds->isNotEmpty()) {
            $existingDeliverables
                ->only($staleDeliverableIds->all())
                ->each(fn (AgreementDeliverable $deliverable) => $this->retireOrDeleteDeliverable($deliverable, $histories));
        }

        return $allocationWarnings;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function syncDeliverableParticipants(AgreementDeliverable $deliverable, array $row, bool $isNewDeliverable): void
    {
        $contributionBasis = $row['contribution_basis'] ?? null;
        $groupingMode = $row['user_grouping_mode'] ?? null;
        $existingUsersById = $deliverable->users->keyBy(fn ($user) => (int) $user->id);
        $existingTeamsById = $deliverable->teams->keyBy(fn ($team) => (int) $team->id);
        $userTargets = $row['user_targets'] ?? [];
        $teamTargets = $row['team_targets'] ?? [];

        /** @var list<mixed> $directUserIdsInput */
        $directUserIdsInput = $row['user_ids'] ?? [];
        $directUserIds = collect($directUserIdsInput)
            ->filter(fn ($id) => $id !== null && $id !== '')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $usesTeamExpansion = $contributionBasis === 'contact' || $groupingMode === 'joint';
        /** @var list<mixed> $teamIdsInput */
        $teamIdsInput = $row['team_ids'] ?? [];
        $teamIds = $usesTeamExpansion
            ? collect($teamIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
            : collect();

        $teamMembersByUser = Team::query()
            ->whereKey($teamIds)
            ->with('users:id')
            ->get()
            ->flatMap(function (Team $team) {
                return $team->users->map(fn ($user) => [
                    'user_id' => (int) $user->id,
                    'team_id' => (int) $team->id,
                ]);
            })
            ->groupBy('user_id');

        $allUserIds = $directUserIds
            ->merge($teamMembersByUser->keys()->map(fn ($id) => (int) $id))
            ->unique()
            ->values();

        foreach ($allUserIds as $userId) {
            $teamMatches = collect($teamMembersByUser->get($userId, []));
            $sourceTeamId = null;

            if (! $directUserIds->contains($userId) && $teamMatches->count() === 1) {
                $sourceTeamId = $teamMatches->first()['team_id'] ?? null;
            }

            $existingUser = $existingUsersById->get($userId);
            $wasUnassigned = $existingUser?->pivot?->unassigned_at !== null;
            $submittedUserAssignedAt = $row['user_assigned_at'] ?? [];
            $attributes = [
                'assigned_at' => $this->resolveDeliverableAssignmentTimestamp(
                    $existingUser !== null && ! $wasUnassigned,
                    $existingUser?->pivot?->assigned_at,
                    $submittedUserAssignedAt[$userId] ?? $submittedUserAssignedAt[(string) $userId] ?? null,
                    $isNewDeliverable
                ),
                'unassigned_at' => null,
                'source_team_id' => $sourceTeamId,
                'target_quantity' => $this->resolveUserPivotTargetQuantity(
                    $existingUser?->pivot?->target_quantity,
                    $userTargets[$userId] ?? $userTargets[(string) $userId] ?? null,
                    $existingUser === null,
                    $wasUnassigned
                ),
            ];

            if ($existingUser) {
                $deliverable->users()->updateExistingPivot($userId, $attributes);
            } else {
                $deliverable->users()->attach($userId, $attributes);
            }
        }

        $staleUserIds = $existingUsersById->keys()->diff($allUserIds)->values();
        foreach ($staleUserIds as $userId) {
            $user = $existingUsersById->get((int) $userId);
            if ($user instanceof User) {
                $deliverable->users()->updateExistingPivot($userId, [
                    'unassigned_at' => $user->pivot->unassigned_at ?? now(),
                ]);
            }
        }

        foreach ($teamIds as $teamId) {
            $existingTeam = $existingTeamsById->get($teamId);
            $wasUnassigned = $existingTeam?->pivot?->unassigned_at !== null;
            $submittedTeamAssignedAt = $row['team_assigned_at'] ?? [];
            $attributes = [
                'assigned_at' => $this->resolveDeliverableAssignmentTimestamp(
                    $existingTeam !== null && ! $wasUnassigned,
                    $existingTeam?->pivot?->assigned_at,
                    $submittedTeamAssignedAt[$teamId] ?? $submittedTeamAssignedAt[(string) $teamId] ?? null,
                    $isNewDeliverable
                ),
                'unassigned_at' => null,
                'target_quantity' => $this->resolveTeamPivotTargetQuantity(
                    $existingTeam?->pivot?->target_quantity,
                    $teamTargets[$teamId] ?? $teamTargets[(string) $teamId] ?? null,
                    $existingTeam === null,
                    $wasUnassigned
                ),
            ];

            if ($existingTeam) {
                $deliverable->teams()->updateExistingPivot($teamId, $attributes);
            } else {
                $deliverable->teams()->attach($teamId, $attributes);
            }
        }

        $staleTeamIds = $existingTeamsById->keys()->diff($teamIds)->values();
        foreach ($staleTeamIds as $teamId) {
            $team = $existingTeamsById->get((int) $teamId);
            if ($team instanceof Team) {
                $deliverable->teams()->updateExistingPivot($teamId, [
                    'unassigned_at' => $team->pivot->unassigned_at ?? now(),
                ]);
            }
        }
    }

    private function resolveUserPivotTargetQuantity(
        mixed $existingTarget,
        mixed $submittedTarget,
        bool $isNewPivotRow,
        bool $wasUnassigned
    ): ?float {
        $normalized = DeliverableAssignmentTargets::normalizeQuantity($submittedTarget);

        if ($normalized !== null) {
            return $normalized;
        }

        if (! $isNewPivotRow && ($wasUnassigned || $existingTarget !== null)) {
            return DeliverableAssignmentTargets::normalizeQuantity($existingTarget);
        }

        return null;
    }

    private function resolveTeamPivotTargetQuantity(
        mixed $existingTarget,
        mixed $submittedTarget,
        bool $isNewPivotRow,
        bool $wasUnassigned
    ): ?float {
        return $this->resolveUserPivotTargetQuantity($existingTarget, $submittedTarget, $isNewPivotRow, $wasUnassigned);
    }

    private function describeDeliverableAllocationWarning(AgreementDeliverable $deliverable, Agreement $agreement): ?string
    {
        $teamLookup = $agreement->teams->keyBy(fn (Team $team) => (int) $team->id);
        $memberIds = AgreementDeliverableDisplay::buildAgreementMemberUserIdsPublic($agreement);

        $liveUsers = $deliverable->users
            ->filter(fn (User $user) => AgreementDeliverableDisplay::isActivelyAssignedUserPublic(
                $user,
                $deliverable,
                $teamLookup,
                $memberIds
            ))
            ->values();
        $liveTeams = $deliverable->teams->filter(fn (Team $team) => ! $team->pivot?->unassigned_at)->values();

        $summary = DeliverableAssignmentTargets::summarizeFromDeliverable($deliverable, $liveUsers, $liveTeams, $teamLookup);

        if (! DeliverableAssignmentTargets::hasAllocationMismatch($deliverable, $summary)) {
            return null;
        }

        $contactFamily = $deliverable->contactFamily;
        $label = $deliverable->classificationLabel()
            ?? ($contactFamily !== null ? $contactFamily->name : null)
            ?? 'Deliverable';

        $parts = [];
        if (! $summary['is_balanced']) {
            if ($summary['is_over_assigned']) {
                $parts[] = 'over-assigned by '.number_format(abs($summary['remainder']), 1);
            } else {
                $parts[] = number_format($summary['remainder'], 1).' unassigned';
            }
        }

        foreach ($summary['team_warnings'] as $teamWarning) {
            $parts[] = $teamWarning['team_name'].' team members do not match the team target';
        }

        return $label.': '.implode('; ', $parts);
    }

    private function resolveDeliverableAssignmentTimestamp(
        bool $alreadyAssigned,
        mixed $existingAssignedAt,
        mixed $submittedAssignedAt,
        bool $isNewDeliverable
    ): mixed {
        if ($alreadyAssigned) {
            return $existingAssignedAt;
        }

        if ($submittedAssignedAt !== null && $submittedAssignedAt !== '') {
            return $submittedAssignedAt;
        }

        return $isNewDeliverable ? null : now();
    }

    /**
     * @param  Collection<int, AgreementActivityHistory>|null  $histories
     */
    private function retireOrDeleteDeliverable(AgreementDeliverable $deliverable, ?Collection $histories = null): void
    {
        if ($histories === null) {
            $deliverable->loadMissing('agreement.agreementActivityHistories');
            $agreement = $deliverable->agreement;
            $histories = $agreement !== null ? $agreement->agreementActivityHistories : collect();
        }

        if (DeliverableHistoryScope::hasMatchingHistory($histories, $deliverable)) {
            $deliverable->update(['retired_at' => now()]);

            return;
        }

        AgreementDeliverable::query()->whereKey($deliverable->id)->delete();
    }

    /**
     * @param  array<int|string, mixed>  $rows
     */
    private function syncAgreementCertificationCandidates(Agreement $agreement, array $rows): void
    {
        $this->certificationAssignmentSync->sync($agreement, $this->actor(), $rows);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function deliverableRowHasContent(array $row): bool
    {
        $fields = [
            $row['activity_type_id'] ?? null,
            $row['sub_activity_id'] ?? null,
            $row['contact_family_id'] ?? null,
            $row['program_id'] ?? null,
            $row['metric_type'] ?? null,
            $row['contribution_basis'] ?? null,
            $row['user_grouping_mode'] ?? null,
            $row['target_quantity'] ?? null,
            $row['suggested_due_date'] ?? null,
            $row['notes'] ?? null,
        ];

        foreach ($fields as $value) {
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        if (! empty($row['user_ids']) || ! empty($row['team_ids'])) {
            return true;
        }

        if (! empty($row['user_targets']) || ! empty($row['team_targets'])) {
            return true;
        }

        return array_key_exists('include_additional_time', $row);
    }

    /**
     * @return array<string, mixed>
     */
    private function agreementFormData(?Agreement $agreement = null): array
    {
        $states = State::query()->get()->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values();
        $organizations = Organization::query()
            ->active()
            ->with(['states', 'programs.projects'])
            ->get();
        $kfsAccounts = KfsAccount::query()->ordered()->get();

        if ($agreement) {
            $agreement->loadMissing([
                'organizations.states',
                'organizations.programs.projects',
                'kfsAccounts',
                'organizationKfsAccounts',
            ]);
            $organizations = $organizations
                ->merge($agreement->organizations ?? collect())
                ->unique('id');
            $kfsAccounts = $kfsAccounts
                ->merge($agreement->kfsAccounts ?? collect())
                ->unique('id')
                ->sortBy('number', SORT_STRING | SORT_FLAG_CASE)
                ->values();
        }

        $organizations = $organizations->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values();
        $users = User::query()->active()->with(['programs.projects'])->get()->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values();
        $contactFamilies = ContactFamily::query()
            ->where('active', true)
            ->with(['programs.projects'])
            ->get()
            ->sortBy(fn ($item) => [$item->sort_order, mb_strtolower($item->name)])
            ->values();
        $activityTypes = ActivityType::query()
            ->where('active', true)
            ->with(['contactFamily', 'programs.projects', 'subActivities.programs:id'])
            ->get()
            ->sortBy(fn ($item) => [$item->sort_order, mb_strtolower($item->name)])
            ->values();
        $subActivities = SubActivity::query()
            ->where(fn ($query) => $query->where('active', true)
                ->orWhereIn('id', $agreement?->deliverables()->pluck('sub_activity_id')->filter() ?? []))
            ->with('programs:id')
            ->orderBy('sort_order')->orderBy(TextSort::lower('name'))->get();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor(), $agreement)->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values();
        $agreementLoggingFields = LoggingField::active()
            ->ordered()
            ->where('available_in_agreements', true)
            ->with(['programs.projects'])
            ->get();
        $allCertificationProgramIds = array_values(Program::query()->where('active', true)->pluck('id')->map(fn ($id) => (int) $id)->all());
        $eligibleCertificates = $this->certificationAssignmentSync->eligibleCertificates($this->actor(), ProgramScopeMode::All, []);
        $eligibleCoaches = $this->certificationAssignmentSync->eligibleCoaches($allCertificationProgramIds, $this->actor());
        $certificationCandidateOptions = $this->certificationAssignmentSync->reachableCandidates($this->actor());

        if ($agreement) {
            $agreement->load([
                'users.programs',
                'teams.users',
                'teams.programs.projects',
                'deliverables.activityType.contactFamily',
                'deliverables.subActivity',
                'deliverables.program',
                'deliverables.users.programs',
                'deliverables.teams.programs',
                'agreementActivityHistories',
                'organizations.programs.projects',
                'states',
                'attachments',
                'agreementLoggingFields.programs.projects',
                'programs.projects',
                'certificationCandidates.candidate.enrollments.certificate.programs',
                'certificationCandidates.candidate.enrollments.supervisingCoach',
                'certificationCandidates.candidate.enrollments.sponsoringAgreement.programs',
                'certificationCandidates.candidate.rosterLinks.agreement.programs',
                'certificationCandidates.program',
                'principalInvestigators.programs',
                'kfsAccounts',
                'organizationKfsAccounts',
            ]);
        }

        $certificationRosterDisplay = $agreement ? $this->certificationRosterDisplay($agreement) : collect();
        foreach ($certificationRosterDisplay as $entry) {
            foreach ($entry['enrollments'] as $enrollment) {
                $enrollment->setRelation('candidate', $entry['roster']->candidate);
                $enrollment->setAttribute('can_manage_assignment', $this->certificationAssignmentSync->canManageEnrollment($this->actor(), $enrollment));
            }
        }
        $certificationCandidateOptions = $certificationCandidateOptions
            ->merge($agreement?->certificationCandidates->pluck('candidate')->filter() ?? collect())
            ->unique('id')->sortBy('name', SORT_STRING | SORT_FLAG_CASE)->values();
        $visibleCertificateIds = Certificate::query()->visibleTo($this->actor())->pluck('id')->all();
        foreach ($certificationCandidateOptions as $candidate) {
            $candidate->setAttribute('can_edit_identity', $this->certificationAssignmentSync->canEditCandidate($this->actor(), $candidate));
            $candidate->setAttribute('assignment_options', $candidate->enrollments
                ->filter(fn (CertificateEnrollment $enrollment) => in_array($enrollment->certificate_id, $visibleCertificateIds, true))
                ->map(function (CertificateEnrollment $enrollment) use ($candidate): array {
                    $enrollment->setRelation('candidate', $candidate);
                    $lockedReason = $this->certificationAssignmentSync->manageBlocker($this->actor(), $enrollment);
                    $canManage = $lockedReason === null;

                    return [
                        'enrollment_id' => $enrollment->id, 'certificate_id' => $enrollment->certificate_id,
                        'enrolled_at' => $enrollment->enrolled_at?->toDateString(),
                        'certificate_name' => $enrollment->certificate?->name,
                        'certificate_scope' => $enrollment->certificate?->program_scope_mode->value,
                        'certificate_program_ids' => $enrollment->certificate?->programs->modelKeys() ?? [],
                        'coach_user_id' => $enrollment->supervising_coach_user_id,
                        'original_coach_user_id' => $enrollment->supervising_coach_user_id,
                        'coach_name' => $enrollment->supervisingCoach?->name,
                        'can_manage' => $canManage,
                        'can_remove' => $canManage && $enrollment->isUnstarted(),
                        'locked_reason' => $lockedReason,
                    ];
                })->values()->all());
        }

        $teams = Team::query()
            ->where('active', true)
            ->with([
                'users' => fn ($query) => $query->select('users.id', 'users.name', 'users.access_profile'),
                'programs.projects',
            ])
            ->get();

        if ($agreement) {
            $teams = $teams
                ->merge($agreement->teams ?? collect())
                ->unique('id')
                ->sortBy('name', SORT_STRING | SORT_FLAG_CASE)
                ->values();
        }

        return compact(
            'agreement',
            'states',
            'organizations',
            'users',
            'teams',
            'contactFamilies',
            'activityTypes',
            'subActivities',
            'projects',
            'agreementLoggingFields',
            'eligibleCertificates',
            'eligibleCoaches',
            'certificationCandidateOptions',
            'certificationRosterDisplay',
            'allCertificationProgramIds',
            'kfsAccounts'
        );
    }

    public function destroy(Agreement $agreement): RedirectResponse
    {
        // Admin-only authorization
        $this->authorize('delete', $agreement);

        Agreement::destroy($agreement->id);

        return redirect()
            ->route('agreements.index')
            ->with('success', 'Agreement deleted');
    }

    /**
     * Download an agreement attachment.
     */
    public function downloadAttachment(Agreement $agreement, AgreementAttachment $attachment): Response
    {
        $this->authorize('view', $agreement);

        return $this->privateFiles->serve(
            $attachment->file_path,
            $attachment->filename,
            $attachment->mime_type
        );
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function deliverableWindow(Request $request, Agreement $agreement): array
    {
        $filterSubmitted = $request->query->has('from') || $request->query->has('to');

        if ($filterSubmitted) {
            return [
                $this->parseQueryDate($request->query('from')),
                $this->parseQueryDate($request->query('to')),
            ];
        }

        $end = CarbonDate::parse($agreement->extension_end_date ?? $agreement->end_date);

        return [
            CarbonDate::parse($agreement->start_date)?->copy()->startOfDay(),
            $end?->copy()->startOfDay(),
        ];
    }

    private function parseQueryDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || ! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
