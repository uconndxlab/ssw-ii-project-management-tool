<?php

namespace App\Http\Controllers;

use App\Enums\ActivityAction;
use App\Models\Activity;
use App\Models\ActivityAgreementFundingSource;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\CertificationCandidate;
use App\Models\ContactFamily;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Project;
use App\Models\State;
use App\Models\SubActivity;
use App\Models\User;
use App\Services\ActivityActionLogService;
use App\Services\ActivityDuplicationService;
use App\Services\CertificationEvidenceService;
use App\Services\DeliverableContributionService;
use App\Services\PrivateFileService;
use App\Support\ActivityFundingSourceTokens;
use App\Support\ActivityTypeDuration;
use App\Support\Authorization\AccessReasons;
use App\Support\ProgramParticipantDirectory;
use App\Support\ProjectProgramScope;
use App\Support\SubActivityOptions;
use App\Support\TablePagination;
use App\Support\TextSort;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ActivityController extends Controller
{
    public function __construct(
        private DeliverableContributionService $deliverableContributionService,
        private ActivityDuplicationService $activityDuplicationService,
        private ActivityActionLogService $activityActionLogService,
        private PrivateFileService $privateFiles,
        private CertificationEvidenceService $certificationEvidence,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Activity::class);

        $embedded = $request->boolean('embedded');
        // Embedded lists live on an agreement's or a candidate's show page.
        $embeddedCandidateId = $embedded && $request->filled('certification_candidate_id') ? $request->integer('certification_candidate_id') : null;
        if ($embeddedCandidateId) {
            $this->authorize('view', CertificationCandidate::query()->findOrFail($embeddedCandidateId));
        } elseif ($embedded) {
            $this->authorize('view', Agreement::query()->findOrFail($request->integer('agreement_id')));
        }

        // Lists include every activity on an agreement you can view; rows link only where you can open the activity.
        $query = Activity::query()
            ->tap(fn ($builder) => $this->actor()->access()->applyActivityListVisibility($builder))
            ->with(['agreements.organizations', 'agreements.states', 'user', 'participants:id', 'subActivity', 'activityType', 'organizations', 'states', 'programs.projects']);

        // Search
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('agreements', function ($agreementQuery) use ($search) {
                    $agreementQuery->whereLike('name', "%{$search}%")
                        ->orWhereHas('organizations', function ($orgQuery) use ($search) {
                            $orgQuery->whereLike('name', "%{$search}%");
                        })
                        ->orWhereHas('states', function ($stateQuery) use ($search) {
                            $stateQuery->whereLike('name', "%{$search}%");
                        });
                })
                    ->orWhereHas('organizations', function ($orgQuery) use ($search) {
                        $orgQuery->whereLike('name', "%{$search}%");
                    })
                    ->orWhereHas('states', function ($stateQuery) use ($search) {
                        $stateQuery->whereLike('name', "%{$search}%");
                    })
                    ->orWhereHas('activityType', function ($typeQuery) use ($search) {
                        $typeQuery->whereLike('name', "%{$search}%");
                    })
                    ->orWhereHas('subActivity', fn ($subQuery) => $subQuery->whereLike('name', "%{$search}%"))
                    ->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery->whereLike('name', "%{$search}%");
                    });
            });
        }

        if ($request->boolean('needs_certification_review')) {
            $query->whereNotNull('certification_review_requested_at');
        }

        // Filters
        $stateId = $request->filled('state_id') ? $request->integer('state_id') : null;
        $organizationId = $request->filled('organization_id') ? $request->integer('organization_id') : null;
        $agreementId = $request->filled('agreement_id') ? $request->integer('agreement_id') : null;
        $activityTypeId = $request->filled('activity_type_id') ? $request->integer('activity_type_id') : null;

        if ($stateId) {
            $query->whereHas('states', function ($q) use ($stateId) {
                $q->where('states.id', $stateId);
            });
        }

        if ($organizationId) {
            $query->whereHas('organizations', function ($q) use ($organizationId) {
                $q->where('organizations.id', $organizationId);
            });
        }

        if ($agreementId) {
            $query->whereHas('agreements', function ($q) use ($agreementId) {
                $q->where('agreements.id', $agreementId);
            });
        }

        if ($activityTypeId) {
            $query->where('activity_type_id', $activityTypeId);
        }

        if ($request->filled('sub_activity_id')) {
            $query->where('sub_activity_id', $request->integer('sub_activity_id'));
        }

        if ($request->filled('project_id')) {
            $query->whereHas('programs.projects', fn ($relation) => $relation->where('projects.id', $request->integer('project_id')));
        }

        if ($request->filled('program_id')) {
            $query->whereHas('programs', fn ($relation) => $relation->where('programs.id', $request->integer('program_id')));
        }

        if ($embeddedCandidateId) {
            $query->whereHas('certificationCandidates', fn ($relation) => $relation->where('certification_candidate_id', $embeddedCandidateId));
        }

        // Sorting
        $sort = $request->input('sort', 'date');
        $direction = $request->input('direction', 'desc') === 'asc' ? 'asc' : 'desc';

        switch ($sort) {
            case 'organization':
                $query->orderByRaw("COALESCE((SELECT MIN(LOWER(organizations.name)) FROM organizations
                    INNER JOIN activity_organization ON activity_organization.organization_id = organizations.id
                    WHERE activity_organization.activity_id = activities.id), '') {$direction}");
                break;

            case 'program':
                $query->orderByRaw("COALESCE((SELECT MIN(LOWER(programs.name)) FROM programs
                    INNER JOIN activity_program ON activity_program.program_id = programs.id
                    WHERE activity_program.activity_id = activities.id), '') {$direction}");
                break;

            case 'project':
                $query->orderByRaw("COALESCE((SELECT MIN(LOWER(projects.name)) FROM projects
                    INNER JOIN program_project ON program_project.project_id = projects.id
                    INNER JOIN activity_program ON activity_program.program_id = program_project.program_id
                    WHERE activity_program.activity_id = activities.id), '') {$direction}");
                break;

            case 'agreement':
                $query->orderByRaw($this->minActivityAgreementNameSql().($direction === 'desc' ? ' DESC' : ' ASC'));
                break;

            case 'activity_type':
                $query->join('activity_types', 'activities.activity_type_id', '=', 'activity_types.id')
                    ->select('activities.*')
                    ->orderBy(TextSort::lower('activity_types.name'), $direction);
                break;

            case 'logged_by':
                $query->join('users', 'activities.user_id', '=', 'users.id')
                    ->select('activities.*')
                    ->orderBy(TextSort::lower('users.name'), $direction);
                break;

            case 'date':
            default:
                $query->orderBy('engagement_date', $direction);
                break;
        }

        $query->orderBy('activities.id', $direction);

        $activities = $query->withCount('certificationCandidates')->paginate(TablePagination::perPage($request))->withQueryString();
        $roleReasons = AccessReasons::forPage($activities->getCollection(), $this->actor());

        // HTMX: table only
        if ($request->header('HX-Request') === 'true' && $request->input('partial') !== 'filters' && ! $embedded) {
            return view('activities.partials.table', compact(
                'activities', 'roleReasons',
                'sort',
                'direction'
            ));
        }

        $visibleAgreements = $this->getVisibleAgreements()->load(['organizations', 'states']);
        $visibleAgreementIds = $visibleAgreements->pluck('id');

        $filterProjects = Project::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);
        $filterPrograms = Program::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);

        // Filter option lists for cascading filters
        $visibleStateIds = $visibleAgreements
            ->flatMap(fn ($agreement) => $agreement->states->pluck('id'))
            ->unique()
            ->values();

        $visibleOrganizationIds = $visibleAgreements
            ->flatMap(fn ($agreement) => $agreement->organizations->pluck('id'))
            ->unique()
            ->values();

        $states = State::query()
            ->whereIn('id', $visibleStateIds)
            ->orderBy(TextSort::lower('name'))
            ->get(['id', 'name']);

        $organizationsQuery = Organization::query()
            ->whereIn('id', $visibleOrganizationIds);

        if ($stateId) {
            $organizationsQuery->whereHas('agreements', function ($q) use ($stateId, $visibleAgreementIds) {
                $q->whereHas('states', function ($stateQuery) use ($stateId) {
                    $stateQuery->where('states.id', $stateId);
                })
                    ->whereIn('agreements.id', $visibleAgreementIds);
            });
        }

        $organizations = $organizationsQuery
            ->orderBy(TextSort::lower('name'))
            ->get(['id', 'name']);

        $agreementsQuery = Agreement::query()
            ->with(['organizations', 'states'])
            ->whereIn('id', $visibleAgreementIds);

        if ($stateId) {
            $agreementsQuery->whereHas('states', function ($q) use ($stateId) {
                $q->where('states.id', $stateId);
            });
        }

        if ($organizationId) {
            $agreementsQuery->whereHas('organizations', function ($q) use ($organizationId) {
                $q->where('organizations.id', $organizationId);
            });
        }

        $agreements = $agreementsQuery
            ->orderBy(TextSort::lower('name'))
            ->get();

        $activityTypes = ActivityType::query()
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy(TextSort::lower('name'))
            ->get();

        $subActivities = SubActivity::with('activityType')->orderBy(TextSort::lower('name'))->get()->groupBy('activity_type_id');

        if ($embedded) {
            return view('agreements.partials.activity-tab', compact(
                'activities', 'roleReasons', 'states', 'organizations', 'agreements', 'activityTypes', 'subActivities',
                'filterProjects', 'filterPrograms', 'sort', 'direction', 'embedded',
            ));
        }

        // HTMX: refresh cascading filters and table together
        if ($request->header('HX-Request') === 'true' && $request->input('partial') === 'filters') {
            return view('activities.partials.filters-response', compact(
                'activities', 'roleReasons',
                'states',
                'organizations',
                'agreements',
                'activityTypes', 'subActivities',
                'filterProjects',
                'filterPrograms',
                'sort',
                'direction'
            ));
        }

        return view('activities.index', compact(
            'activities', 'roleReasons',
            'states',
            'organizations',
            'agreements',
            'activityTypes', 'subActivities',
            'filterProjects',
            'filterPrograms',
            'sort',
            'direction'
        ));
    }

    public function create(Request $request): View
    {
        $this->authorize('create', Activity::class);

        if ($request->filled('duplicate_of')) {
            $source = Activity::findOrFail($request->integer('duplicate_of'));
            $this->authorize('duplicate', $source);

            return $this->activityFormView($source, asCopy: true);
        }

        $agreements = $this->getPickerAgreements()->load('agreementLoggingFields.programs:id');
        $states = State::orderBy(TextSort::lower('name'))->get();
        $organizations = Organization::active()->orderBy(TextSort::lower('name'))->get();
        $organizations->load(['states:id', 'programs.projects:id']);
        $contactFamilies = ContactFamily::where('active', true)
            ->with(['contactFamilyLoggingFields.programs:id', 'activityTypes' => function ($query) {
                $query->where('active', true)
                    ->with(['activityTypeLoggingFields.programs:id', 'subActivities.subActivityLoggingFields.programs:id'])
                    ->orderBy('sort_order')
                    ->orderBy(TextSort::lower('name'));
            }])
            ->orderBy('sort_order')
            ->orderBy(TextSort::lower('name'))
            ->get();

        // Pre-load agreement-scoped selections used to constrain the activity form.
        $agreements->load([
            'organizations',
            'organizationKfsAccounts',
            'kfsAccounts',
            'states',
            'deliverables.activityType', 'deliverables.subActivity',
            'users',
            'teams.users',
            'programs.projects',
            'programs.users:id,name,email,access_profile,active',
        ]);

        // Get pre-selected agreement if provided
        $preselectedAgreementId = $request->query('agreement_id');
        $currentContactFamilyId = old('contact_family_id', null);

        $certificationForm = $this->certificationEvidence->formData($this->actor(), $agreements);

        return view('activities.create', compact(
            'certificationForm',
            'agreements',
            'states',
            'organizations',
            'contactFamilies',
            'preselectedAgreementId',
            'currentContactFamilyId'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Activity::class);
        $validator = Validator::make($request->all(), [
            'agreement_ids' => ['required', 'array', 'min:1'],
            'agreement_ids.*' => ['exists:agreements,id'],
            'state_ids' => ['required', 'array', 'min:1'],
            'state_ids.*' => ['exists:states,id'],
            'organization_ids' => ['required', 'array', 'min:1'],
            'organization_ids.*' => ['exists:organizations,id'],
            'project_ids' => ['required', 'array', 'min:1'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['required', 'array', 'min:1'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
            'participant_user_ids' => ['nullable', 'array'],
            'participant_user_ids.*' => ['distinct', 'exists:users,id'],
            'engagement_date' => ['required', 'date'],
            'contact_family_id' => ['required', 'exists:contact_families,id'],
            'activity_type_id' => ['required', 'exists:activity_types,id'],
            'sub_activity_id' => ['nullable', 'integer'],
            'sub_activity_logging_values' => ['nullable', 'array'],
            'internal_only' => ['nullable', 'boolean'],
            'cancelled' => ['nullable', 'boolean'],
            'not_yet_complete' => ['nullable', 'boolean'],
            'agreement_logging_values' => ['nullable', 'array'],
            'funding_sources' => ['nullable', 'array'],
            'contact_family_logging_values' => ['nullable', 'array'],
            'activity_logging_values' => ['nullable', 'array'],
            'contact_time' => ['nullable', 'array'],
            'contact_time.activity_hours' => ['nullable', 'numeric', 'min:0'],
            'contact_time.prep_hours' => ['nullable', 'numeric', 'min:0'],
            'contact_time.follow_up_hours' => ['nullable', 'numeric', 'min:0'],
            'participant_times' => ['nullable', 'array'],
            'participant_times.*' => ['nullable', 'array'],
            'participant_times.*.user_id' => ['nullable', 'integer', 'exists:users,id'],
            'participant_times.*.hours' => ['nullable', 'numeric', 'min:0'],
            'participant_times.*.prep_hours' => ['nullable', 'numeric', 'min:0'],
            'participant_times.*.follow_up_hours' => ['nullable', 'numeric', 'min:0'],
            'completion_count' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        $validator->after(function ($validator) use ($request) {
            ProjectProgramScope::validateSelection(
                $validator,
                ProjectProgramScope::normalizeIds($request->input('project_ids', [])),
                ProjectProgramScope::normalizeIds($request->input('program_ids', []))
            );
        });

        $baseValidated = $validator->validate();
        $engagementDate = $baseValidated['engagement_date'];
        $activityTypeId = $baseValidated['activity_type_id'];
        $completionCount = (int) $baseValidated['completion_count'];
        $baseValidated['project_ids'] = ProjectProgramScope::normalizeIds($baseValidated['project_ids'] ?? []);
        $baseValidated['program_ids'] = ProjectProgramScope::normalizeIds($baseValidated['program_ids'] ?? []);
        /** @var list<mixed> $participantUserIds */
        $participantUserIds = $baseValidated['participant_user_ids'] ?? [];
        $baseValidated['participant_user_ids'] = collect($participantUserIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $this->assertAgreementIdsAreActive($baseValidated['agreement_ids'] ?? []);

        $agreements = $this->resolveSelectedAgreements($baseValidated['agreement_ids'] ?? []);
        $this->validateAgreementProjectProgramSelections($baseValidated, $agreements);
        $baseValidated['program_ids'] = $this->effectiveActivityProgramIds($baseValidated, $agreements);
        $contactFamily = ContactFamily::with('contactFamilyLoggingFields.programs:id')
            ->findOrFail($baseValidated['contact_family_id']);
        $activityType = ActivityType::with('activityTypeLoggingFields.programs:id')->findOrFail($activityTypeId);
        assert($contactFamily instanceof ContactFamily);
        assert($activityType instanceof ActivityType);
        $subActivity = $this->validateSubActivitySelection($baseValidated, $activityType);

        $this->validateAgreementCoverageSelections($baseValidated, $agreements);
        $this->validateAgreementClassificationSelections($baseValidated, $agreements);
        $this->validateParticipantSelections($baseValidated);

        $this->validateAgreementFundingSources($baseValidated, $agreements);

        $baseValidated['time_tracking'] = $this->normalizeTimeTrackingPayload($baseValidated, $agreements, $contactFamily);
        $validated = array_merge(
            $baseValidated,
            $request->validate(
                $this->dynamicLoggingFieldValidationRules($agreements, $contactFamily, $activityType, $baseValidated['program_ids'], null, $subActivity),
                [],
                $this->dynamicLoggingFieldValidationAttributes($agreements, $contactFamily, $activityType, $baseValidated['program_ids'], $subActivity)
            )
        );
        $validated['certification'] = $request->only(['certification_candidates', 'needs_certification_review', 'review_coach_user_ids']);
        $activity = null;

        DB::transaction(function () use (&$activity, $validated, $agreements, $contactFamily, $activityType, $subActivity, $engagementDate, $activityTypeId, $completionCount) {
            $activity = Activity::create([
                'user_id' => Auth::id(),
                'engagement_date' => $engagementDate,
                'activity_type_id' => $activityTypeId,
                'sub_activity_id' => $validated['sub_activity_id'] ?? null,
                'completion_count' => $completionCount,
                'internal_only' => $validated['internal_only'] ?? false,
                'cancelled' => $validated['cancelled'] ?? false,
                'not_yet_complete' => $validated['not_yet_complete'] ?? false,
            ]);

            $this->syncActivityDurationSnapshot($activity, $activityType, true, $subActivity);

            $activity->agreements()->sync($validated['agreement_ids'] ?? []);
            $activity->states()->sync($validated['state_ids'] ?? []);
            $activity->organizations()->sync($validated['organization_ids'] ?? []);
            $activity->programs()->sync($validated['program_ids'] ?? []);
            $activity->participants()->sync($validated['participant_user_ids'] ?? []);

            $this->certificationEvidence->save($activity, $this->actor(), $validated['certification']);

            $this->syncLoggingFieldAnswers($activity, $validated, $agreements, $contactFamily, $activityType, $subActivity);

            $this->syncAgreementFundingSources($activity, $validated, $agreements);
            $this->syncActivityTimeTracking($activity, $validated['time_tracking']);
            $this->deliverableContributionService->syncForActivity($activity);
            $this->activityActionLogService->record($activity, ActivityAction::Create);
        });

        if ($request->boolean('save_and_duplicate')) {
            return $this->redirectToPrefilledCopy($request, 'Activity logged');
        }

        return redirect()
            ->route('activities.index')
            ->with('success', 'Activity logged');
    }

    public function show(Activity $activity): View
    {
        $this->authorize('view', $activity);

        $activity->load([
            'agreements.organizations',
            'agreements.states',
            'agreements.agreementLoggingFields.programs:id',
            'organizations',
            'states',
            'user',
            'programs.projects',
            'participants',
            'participantTimes.user',
            'contactTime',
            'activityType.contactFamily',
            'activityType.contactFamily.contactFamilyLoggingFields.programs:id',
            'activityType.activityTypeLoggingFields.programs:id', 'subActivity.subActivityLoggingFields.programs:id',
            'loggingFieldAnswers.loggingField',
            'agreementFundingSources',
        ]);

        $activityType = $activity->activityType;
        if (! $activityType instanceof ActivityType) {
            $scopedLoggingFields = [];
        } else {
            $contactFamily = $activityType->contactFamily;
            $this->includeLegacyLoggingFields($activity, $activity->agreements, $contactFamily, $activityType, $activity->subActivity);
            $scopedLoggingFields = $contactFamily instanceof ContactFamily
                ? $this->scopedLoggingFields(
                    $activity->agreements,
                    $contactFamily,
                    $activityType,
                    $activity->programs->pluck('id')->all(),
                    $activity->subActivity
                )
                : [];
        }

        $activity->loadMissing(['certificationReviewRequestedBy', 'reviewRequests.coach']);
        $certificationForm = $this->certificationEvidence->formData($this->actor(), $activity->agreements, $activity);

        return view('activities.show', compact('activity', 'scopedLoggingFields', 'certificationForm'));
    }

    public function edit(Activity $activity): View
    {
        $this->authorize('update', $activity);

        return $this->activityFormView($activity, asCopy: false);
    }

    /**
     * The edit form, or with $asCopy an unsaved create form prefilled from $activity. A copy keeps the
     * certification rows the user can edit, as new rows; uploaded documents are not carried over.
     */
    private function activityFormView(Activity $activity, bool $asCopy): View
    {
        $agreements = $this->getPickerAgreements()->load('agreementLoggingFields.programs:id');
        $states = State::orderBy(TextSort::lower('name'))->get();
        $activity->loadMissing('organizations');
        $organizations = Organization::active()
            ->orderBy(TextSort::lower('name'))
            ->get()
            ->merge($activity->organizations)
            ->unique('id')
            ->sortBy('name', SORT_STRING | SORT_FLAG_CASE)
            ->values();
        $organizations->load(['states:id', 'programs.projects:id']);
        $contactFamilies = ContactFamily::where('active', true)
            ->with(['contactFamilyLoggingFields.programs:id', 'activityTypes' => function ($query) {
                $query->where('active', true)
                    ->with(['activityTypeLoggingFields.programs:id', 'subActivities.subActivityLoggingFields.programs:id'])
                    ->orderBy('sort_order')
                    ->orderBy(TextSort::lower('name'));
            }])
            ->orderBy('sort_order')
            ->orderBy(TextSort::lower('name'))
            ->get();
        $activity->load(['subActivity', 'activityType.contactFamily', 'activityType.activityTypeLoggingFields', 'subActivity.subActivityLoggingFields.programs:id', 'agreements', 'states', 'organizations', 'programs.projects', 'participants', 'participantTimes.user', 'contactTime', 'loggingFieldAnswers', 'agreementFundingSources']);
        $agreements = $agreements
            ->merge($activity->agreements)
            ->unique('id')
            ->sortBy('name', SORT_STRING | SORT_FLAG_CASE)
            ->values();
        $agreements->load([
            'organizations',
            'organizationKfsAccounts',
            'kfsAccounts',
            'states',
            'deliverables.activityType', 'deliverables.subActivity',
            'users',
            'teams.users',
            'programs.projects',
            'programs.users:id,name,email,access_profile,active',
            'agreementLoggingFields.programs:id',
        ]);
        $formContactFamily = $contactFamilies->firstWhere('id', $activity->activityType?->contact_family_id);
        $this->includeLegacyLoggingFields(
            $activity,
            $agreements,
            $formContactFamily,
            $formContactFamily?->activityTypes->firstWhere('id', $activity->activity_type_id),
            $formContactFamily?->activityTypes->firstWhere('id', $activity->activity_type_id)?->subActivities->firstWhere('id', $activity->sub_activity_id),
        );
        $contactFamilyId = $activity->activityType?->contactFamily?->id;
        $currentContactFamilyId = old('contact_family_id', $contactFamilyId !== null ? (string) $contactFamilyId : '');

        $certificationForm = $this->certificationEvidence->formData($this->actor(), $agreements, $activity);
        if ($asCopy) {
            $certificationForm['saved'] = $this->certificationRowsForCopy($certificationForm['saved']);
        }

        return view('activities.edit', compact(
            'certificationForm',
            'activity',
            'agreements',
            'states',
            'organizations',
            'contactFamilies',
            'currentContactFamilyId',
            'asCopy'
        ));
    }

    /**
     * @param  array<int, array{submissions: array<int, array<string, mixed>>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function certificationRowsForCopy(array $rows): array
    {
        return collect($rows)->map(fn (array $row) => array_merge(Arr::except($row, ['id']), [
            'submission_count' => 0,
            'submissions' => collect($row['submissions'])
                ->filter(fn (array $submission) => $submission['editable'])
                ->map(fn (array $submission) => Arr::except($submission, ['id']))
                ->values()
                ->all(),
        ]))->all();
    }

    public function update(Request $request, Activity $activity): RedirectResponse
    {
        $this->authorize('update', $activity);

        $validator = Validator::make($request->all(), [
            'agreement_ids' => ['required', 'array', 'min:1'],
            'agreement_ids.*' => ['exists:agreements,id'],
            'state_ids' => ['required', 'array', 'min:1'],
            'state_ids.*' => ['exists:states,id'],
            'organization_ids' => ['required', 'array', 'min:1'],
            'organization_ids.*' => ['exists:organizations,id'],
            'project_ids' => ['required', 'array', 'min:1'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['required', 'array', 'min:1'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
            'participant_user_ids' => ['nullable', 'array'],
            'participant_user_ids.*' => ['distinct', 'exists:users,id'],
            'engagement_date' => ['required', 'date'],
            'contact_family_id' => ['required', 'exists:contact_families,id'],
            'activity_type_id' => ['required', 'exists:activity_types,id'],
            'sub_activity_id' => ['nullable', 'integer'],
            'sub_activity_logging_values' => ['nullable', 'array'],
            'internal_only' => ['nullable', 'boolean'],
            'cancelled' => ['nullable', 'boolean'],
            'not_yet_complete' => ['nullable', 'boolean'],
            'agreement_logging_values' => ['nullable', 'array'],
            'funding_sources' => ['nullable', 'array'],
            'contact_family_logging_values' => ['nullable', 'array'],
            'activity_logging_values' => ['nullable', 'array'],
            'contact_time' => ['nullable', 'array'],
            'contact_time.activity_hours' => ['nullable', 'numeric', 'min:0'],
            'contact_time.prep_hours' => ['nullable', 'numeric', 'min:0'],
            'contact_time.follow_up_hours' => ['nullable', 'numeric', 'min:0'],
            'participant_times' => ['nullable', 'array'],
            'participant_times.*' => ['nullable', 'array'],
            'participant_times.*.user_id' => ['nullable', 'integer', 'exists:users,id'],
            'participant_times.*.hours' => ['nullable', 'numeric', 'min:0'],
            'participant_times.*.prep_hours' => ['nullable', 'numeric', 'min:0'],
            'participant_times.*.follow_up_hours' => ['nullable', 'numeric', 'min:0'],
            'completion_count' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        $validator->after(function ($validator) use ($request) {
            ProjectProgramScope::validateSelection(
                $validator,
                ProjectProgramScope::normalizeIds($request->input('project_ids', [])),
                ProjectProgramScope::normalizeIds($request->input('program_ids', []))
            );
        });

        $baseValidated = $validator->validate();
        $engagementDate = $baseValidated['engagement_date'];
        $activityTypeId = $baseValidated['activity_type_id'];
        $completionCount = (int) $baseValidated['completion_count'];
        $baseValidated['project_ids'] = ProjectProgramScope::normalizeIds($baseValidated['project_ids'] ?? []);
        $baseValidated['program_ids'] = ProjectProgramScope::normalizeIds($baseValidated['program_ids'] ?? []);
        /** @var list<mixed> $participantUserIds */
        $participantUserIds = $baseValidated['participant_user_ids'] ?? [];
        $baseValidated['participant_user_ids'] = collect($participantUserIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $this->assertAgreementIdsAreActive(
            $this->newlySelectedAgreementIds(
                $baseValidated['agreement_ids'] ?? [],
                $activity->agreements->pluck('id')->all(),
            ),
        );

        $agreements = $this->resolveSelectedAgreements($baseValidated['agreement_ids'] ?? []);
        $this->validateAgreementProjectProgramSelections($baseValidated, $agreements);
        $baseValidated['program_ids'] = $this->effectiveActivityProgramIds($baseValidated, $agreements);
        $contactFamily = ContactFamily::with('contactFamilyLoggingFields.programs:id')
            ->findOrFail($baseValidated['contact_family_id']);
        $activityType = ActivityType::with('activityTypeLoggingFields.programs:id')->findOrFail($activityTypeId);
        assert($contactFamily instanceof ContactFamily);
        assert($activityType instanceof ActivityType);
        $subActivity = $this->validateSubActivitySelection($baseValidated, $activityType, $activity);
        $this->includeLegacyLoggingFields($activity, $agreements, $contactFamily, $activityType, $subActivity);

        $this->validateAgreementCoverageSelections($baseValidated, $agreements, $activity);
        $this->validateAgreementClassificationSelections($baseValidated, $agreements);
        $this->validateParticipantSelections($baseValidated, $activity);
        $this->validateAgreementFundingSources($baseValidated, $agreements);
        $baseValidated['time_tracking'] = $this->normalizeTimeTrackingPayload($baseValidated, $agreements, $contactFamily);
        $validated = array_merge(
            $baseValidated,
            $request->validate(
                $this->dynamicLoggingFieldValidationRules($agreements, $contactFamily, $activityType, $baseValidated['program_ids'], $activity, $subActivity),
                [],
                $this->dynamicLoggingFieldValidationAttributes($agreements, $contactFamily, $activityType, $baseValidated['program_ids'], $subActivity)
            )
        );

        $validated['certification'] = $request->only(['certification_candidates', 'needs_certification_review', 'review_coach_user_ids']);

        DB::transaction(function () use ($activity, $validated, $agreements, $contactFamily, $activityType, $subActivity, $engagementDate, $activityTypeId, $completionCount) {
            $activity->refreshForUpdate();
            $activityTypeChanged = (int) $activity->activity_type_id !== (int) $activityTypeId
                || $activity->sub_activity_id != ($validated['sub_activity_id'] ?? null);

            $activity->update([
                'engagement_date' => $engagementDate,
                'activity_type_id' => $activityTypeId,
                'sub_activity_id' => $validated['sub_activity_id'] ?? null,
                'completion_count' => $completionCount,
                'internal_only' => $validated['internal_only'] ?? false,
                'cancelled' => $validated['cancelled'] ?? false,
                'not_yet_complete' => $validated['not_yet_complete'] ?? false,
            ]);

            $this->syncActivityDurationSnapshot($activity, $activityType, $activityTypeChanged, $subActivity);

            $activity->agreements()->sync($validated['agreement_ids'] ?? []);
            $activity->states()->sync($validated['state_ids'] ?? []);
            $activity->organizations()->sync($validated['organization_ids'] ?? []);
            $activity->programs()->sync($validated['program_ids'] ?? []);
            $activity->participants()->sync($validated['participant_user_ids'] ?? []);

            $this->certificationEvidence->save($activity, $this->actor(), $validated['certification']);

            $this->syncLoggingFieldAnswers($activity, $validated, $agreements, $contactFamily, $activityType, $subActivity);

            $this->syncAgreementFundingSources($activity, $validated, $agreements);
            $this->syncActivityTimeTracking($activity, $validated['time_tracking']);
            $this->deliverableContributionService->syncForActivity($activity);
            $this->activityActionLogService->record($activity, ActivityAction::Update);
        });

        if ($request->boolean('save_and_duplicate')) {
            return $this->redirectToPrefilledCopy($request, 'Activity updated');
        }

        return $this->redirectAfterSave($activity, 'Activity updated');
    }

    /**
     * Opens an unsaved create form prefilled with the just-saved input. Certification tag and
     * submission ids belong to the saved activity, so they are dropped and the rows saved as new.
     * Uploaded documents cannot be flashed to the session and are not carried over.
     */
    private function redirectToPrefilledCopy(Request $request, string $message): RedirectResponse
    {
        $withoutSavedIds = fn (array $rows): array => collect($rows)
            ->reject(fn ($row) => ! is_array($row) || ! empty($row['_delete']))
            ->map(fn (array $row) => Arr::except($row, ['id', '_delete']))
            ->values()
            ->all();

        $certificationRows = collect($withoutSavedIds((array) $request->input('certification_candidates', [])))
            ->map(fn (array $row) => array_merge($row, ['submissions' => $withoutSavedIds((array) ($row['submissions'] ?? []))]))
            ->all();

        return redirect()
            ->route('activities.create')
            ->withInput(array_merge(
                $request->except(['_token', '_method', 'save_and_duplicate']),
                ['certification_candidates' => $certificationRows],
            ))
            ->with('success', $message);
    }

    public function duplicate(Activity $activity): RedirectResponse
    {
        $this->authorize('duplicate', $activity);

        if ($activity->sub_activity_id === null
            && SubActivityOptions::availableFor((int) $activity->activity_type_id, $activity->agreements()->pluck('agreements.id')->all())->isNotEmpty()) {
            $hasDocuments = $activity->loggingFieldAnswers()->whereNotNull('file_path')->exists();

            return redirect()
                ->route('activities.create', ['duplicate_of' => $activity->id])
                ->with('warning', ($activity->activityType->name ?? 'This activity type').' now has sub-activities, so choose one before the copy is saved. Nothing is saved until you click Log Activity.'
                    .($hasDocuments ? ' Uploaded documents are not copied.' : ''));
        }

        $copy = $this->activityDuplicationService->duplicate($activity, (int) Auth::id());

        DB::transaction(function () use ($activity, $copy) {
            $this->activityActionLogService->record($activity, ActivityAction::Duplicate, $copy);
            $this->activityActionLogService->record($copy, ActivityAction::Create, $activity);
        });

        return redirect()
            ->route('activities.edit', $copy)
            ->with('success', 'Activity duplicated')
            ->with('success_detail', 'Review the copy and save any changes.');
    }

    public function destroy(Activity $activity): RedirectResponse
    {
        $this->authorize('delete', $activity);

        DB::transaction(function () use ($activity) {
            $this->activityActionLogService->record($activity, ActivityAction::Delete);
            $activity->delete();
        });

        return redirect()
            ->route('activities.index')
            ->with('success', 'Activity deleted');
    }

    public function actionLogs(Request $request, Activity $activity): View
    {
        $this->authorize('viewActionLog', $activity);

        $actionLogs = $activity->actionLogs()
            ->with(['user', 'relatedActivity.activityType.contactFamily', 'relatedActivity.subActivity', 'relatedActivity.user'])
            ->where('action', '!=', ActivityAction::Delete->value)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $activity->loadMissing(['subActivity', 'activityType.contactFamily', 'user']);

        return view('activities.partials.action-log-list', [
            'activity' => $activity,
            'actionLogs' => $actionLogs,
            'linkActivity' => $activity->isLinkable() && ! $request->boolean('current'),
        ]);
    }

    /**
     * @return literal-string
     */
    private function minActivityAgreementNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(agreements.name))
            FROM agreements
            INNER JOIN activity_agreement ON activity_agreement.agreement_id = agreements.id
                AND activity_agreement.activity_id = activities.id
        ), '')";
    }

    /**
     * Agreements shown as activity index filters.
     *
     * @return EloquentCollection<int, Agreement>
     */
    private function getVisibleAgreements(): EloquentCollection
    {
        return Agreement::query()
            ->visibleTo($this->actor())
            ->where('agreements.active', true)
            ->with('organizations')
            ->orderBy(TextSort::lower('name'))
            ->get();
    }

    /**
     * Activity form pickers are global (not membership-scoped).
     *
     * @return EloquentCollection<int, Agreement>
     */
    private function getPickerAgreements(): EloquentCollection
    {
        return Agreement::query()->active()->with('organizations')->orderBy(TextSort::lower('name'))->get();
    }

    /**
     * @param  list<int>  $agreementIds
     * @param  list<int>  $allowedInactiveIds
     */
    private function assertAgreementIdsAreActive(array $agreementIds, array $allowedInactiveIds = []): void
    {
        if ($agreementIds === []) {
            return;
        }

        $query = Agreement::query()
            ->whereIn('id', $agreementIds)
            ->where('active', false);

        if ($allowedInactiveIds !== []) {
            $query->whereNotIn('id', $allowedInactiveIds);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'agreement_ids' => 'One or more selected agreements are inactive.',
            ]);
        }
    }

    /**
     * @param  array<int, int>  $selectedIds
     * @param  array<int, int>  $existingIds
     * @return list<int>
     */
    private function newlySelectedAgreementIds(array $selectedIds, array $existingIds): array
    {
        return array_values(array_diff(
            array_map('intval', $selectedIds),
            array_map('intval', $existingIds),
        ));
    }

    private function verifyAgreementAccess(int $agreementId): void
    {
        // Activity logging pickers are global.
    }

    /**
     * @param  list<int>  $agreementIds
     * @return Collection<int, Agreement>
     */
    private function resolveSelectedAgreements(array $agreementIds): Collection
    {
        $agreements = collect();

        foreach ($agreementIds as $agreementId) {
            $this->verifyAgreementAccess((int) $agreementId);
        }

        if (! empty($agreementIds)) {
            $agreements = Agreement::with([
                'agreementLoggingFields.programs:id',
                'organizations',
                'users',
                'teams.users',
            ])
                ->whereIn('id', $agreementIds)
                ->get()
                ->sortBy(fn ($agreement) => array_search($agreement->id, $agreementIds))
                ->values();
        }

        return $agreements;
    }

    /**
     * Add fields this activity has answers for that are no longer attached to its agreement, family or type,
     * so those answers stay visible and editable as optional "legacy" fields.
     *
     * @param  Collection<int, Agreement>  $agreements
     */
    private function includeLegacyLoggingFields(Activity $activity, Collection $agreements, ?ContactFamily $contactFamily, ?ActivityType $activityType, ?SubActivity $subActivity = null): void
    {
        $activity->loadMissing('loggingFieldAnswers.loggingField.programs:id');

        foreach ($activity->loggingFieldAnswers as $answer) {
            $fields = match ($answer->context_type) {
                'agreement' => $agreements->firstWhere('id', $answer->context_id)?->agreementLoggingFields,
                'contact_family' => $contactFamily !== null && $answer->context_id === (int) $contactFamily->id ? $contactFamily->contactFamilyLoggingFields : null,
                'activity_type' => $activityType !== null && $answer->context_id === (int) $activityType->id ? $activityType->activityTypeLoggingFields : null,
                'sub_activity' => $subActivity !== null && $answer->context_id === (int) $subActivity->id ? $subActivity->subActivityLoggingFields : null,
                default => null,
            };

            if ($fields !== null && $answer->loggingField !== null && ! $fields->contains('id', $answer->logging_field_id)) {
                // Clone: eager loading shares one field instance across answers, and each copy needs its own pivot.
                $fields->push((clone $answer->loggingField)->setRelation('pivot', new Pivot(['is_required' => false, 'is_legacy' => true])));
            }
        }
    }

    /**
     * @param  Collection<int, Agreement>  $agreements
     * @param  array<int, int>  $selectedProgramIds
     * @return array<string, mixed>
     */
    private function scopedLoggingFields(Collection $agreements, ContactFamily $contactFamily, ActivityType $activityType, array $selectedProgramIds, ?SubActivity $subActivity = null): array
    {
        $selectedProgramIds = collect($selectedProgramIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $filterFields = function ($fields) use ($selectedProgramIds) {
            return $fields->filter(function (LoggingField $field) use ($selectedProgramIds) {
                return ProjectProgramScope::matchesSelectedPrograms(
                    $field->programs->pluck('id'),
                    $selectedProgramIds,
                    true
                );
            })->values();
        };

        return [
            'agreements' => $agreements->mapWithKeys(function ($agreement) use ($filterFields) {
                return [(string) $agreement->id => $filterFields($agreement->agreementLoggingFields)];
            }),
            'contact_family' => $filterFields($contactFamily->contactFamilyLoggingFields),
            'activity_type' => $filterFields($activityType->activityTypeLoggingFields),
            'sub_activity' => $filterFields($subActivity === null ? collect() : $subActivity->subActivityLoggingFields),
        ];
    }

    /**
     * @param  Collection<int, Agreement>  $agreements
     * @param  array<int, int>  $selectedProgramIds
     * @return array<string, mixed>
     */
    private function dynamicLoggingFieldValidationRules(Collection $agreements, ContactFamily $contactFamily, ActivityType $activityType, array $selectedProgramIds, ?Activity $activity = null, ?SubActivity $subActivity = null): array
    {
        $rules = [];
        $scopedFields = $this->scopedLoggingFields($agreements, $contactFamily, $activityType, $selectedProgramIds, $subActivity);
        $existingAgreementValues = [];
        $existingContactFamilyValues = [];
        $existingActivityValues = [];
        $existingSubActivityValues = [];
        if ($activity !== null) {
            $activity->loadMissing('loggingFieldAnswers');
            $existingAgreementValues = $activity->agreement_logging_values;
            $existingContactFamilyValues = $activity->contact_family_logging_values;
            $existingActivityValues = $activity->activity_type_logging_values;
            $existingSubActivityValues = $activity->sub_activity_id == $subActivity?->id ? $activity->sub_activity_logging_values : [];
        }

        foreach ($agreements as $agreement) {
            foreach ($scopedFields['agreements'][(string) $agreement->id] ?? collect() as $field) {
                $rules = array_merge(
                    $rules,
                    $this->rulesForField(
                        $field,
                        (bool) $field->pivot->is_required,
                        "agreement_logging_values.{$agreement->id}.{$field->id}",
                        data_get($existingAgreementValues, "{$agreement->id}.{$field->id}")
                    )
                );
            }
        }

        foreach ($scopedFields['contact_family'] as $field) {
            $rules = array_merge(
                $rules,
                $this->rulesForField(
                    $field,
                    (bool) $field->pivot->is_required,
                    "contact_family_logging_values.{$field->id}",
                    data_get($existingContactFamilyValues, (string) $field->id)
                )
            );
        }

        foreach ($scopedFields['activity_type'] as $field) {
            $rules = array_merge(
                $rules,
                $this->rulesForField(
                    $field,
                    (bool) $field->pivot->is_required,
                    "activity_logging_values.{$field->id}",
                    data_get($existingActivityValues, (string) $field->id)
                )
            );
        }

        foreach ($subActivity === null ? [] : $scopedFields['sub_activity'] as $field) {
            $rules = array_merge(
                $rules,
                $this->rulesForField(
                    $field,
                    (bool) $field->pivot->is_required,
                    "sub_activity_logging_values.{$field->id}",
                    data_get($existingSubActivityValues, (string) $field->id)
                )
            );
        }

        return $rules;
    }

    /**
     * @param  Collection<int, Agreement>  $agreements
     * @param  array<int, int>  $selectedProgramIds
     * @return array<string, string>
     */
    private function dynamicLoggingFieldValidationAttributes(Collection $agreements, ContactFamily $contactFamily, ActivityType $activityType, array $selectedProgramIds, ?SubActivity $subActivity = null): array
    {
        $attributes = [];
        $scopedFields = $this->scopedLoggingFields($agreements, $contactFamily, $activityType, $selectedProgramIds, $subActivity);

        foreach ($agreements as $agreement) {
            foreach ($scopedFields['agreements'][(string) $agreement->id] ?? collect() as $field) {
                $attributes["agreement_logging_values.{$agreement->id}.{$field->id}"] = $agreement->name.': '.$field->name;
                $attributes["agreement_logging_values.{$agreement->id}.{$field->id}.*"] = $agreement->name.': '.$field->name;
            }
        }

        foreach ($scopedFields['contact_family'] as $field) {
            $attributes["contact_family_logging_values.{$field->id}"] = $contactFamily->name.': '.$field->name;
            $attributes["contact_family_logging_values.{$field->id}.*"] = $contactFamily->name.': '.$field->name;
        }

        foreach ($scopedFields['activity_type'] as $field) {
            $attributes["activity_logging_values.{$field->id}"] = $activityType->name.': '.$field->name;
            $attributes["activity_logging_values.{$field->id}.*"] = $activityType->name.': '.$field->name;
        }

        if ($subActivity !== null) {
            foreach ($scopedFields['sub_activity'] as $field) {
                $attributes["sub_activity_logging_values.{$field->id}"] = $subActivity->name.': '.$field->name;
                $attributes["sub_activity_logging_values.{$field->id}.*"] = $subActivity->name.': '.$field->name;
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     */
    private function validateAgreementCoverageSelections(array $validated, Collection $agreements, ?Activity $activity = null): void
    {
        /** @var list<mixed> $stateIds */
        $stateIds = $validated['state_ids'] ?? [];
        $selectedStateIds = collect($stateIds)->map(fn ($id) => (int) $id)->unique()->values();
        /** @var list<mixed> $organizationIds */
        $organizationIds = $validated['organization_ids'] ?? [];
        $selectedOrganizationIds = collect($organizationIds)->map(fn ($id) => (int) $id)->unique()->values();

        $selectedOrganizations = Organization::query()
            ->whereKey($selectedOrganizationIds)
            ->with(['states:id'])
            ->get();

        $stateAllowedOrganizationIds = $selectedOrganizations
            ->filter(fn ($organization) => $organization->states->pluck('id')->intersect($selectedStateIds)->isNotEmpty())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();

        if ($selectedOrganizationIds->diff($stateAllowedOrganizationIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'organization_ids' => 'Selected organizations must belong to at least one chosen state.',
            ]);
        }

        $agreements->each(fn (Agreement $agreement) => $agreement->loadMissing(['organizations:id', 'states:id']));

        $allowedOrganizationIds = $agreements
            ->flatMap(fn ($agreement) => $agreement->organizations->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $allowedStateIds = $agreements
            ->flatMap(fn ($agreement) => $agreement->states->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($selectedOrganizationIds->diff($allowedOrganizationIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'organization_ids' => 'Selected organizations must belong to at least one chosen agreement.',
            ]);
        }

        if ($selectedStateIds->diff($allowedStateIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'state_ids' => 'Selected states must belong to at least one chosen agreement.',
            ]);
        }

        if ($selectedOrganizationIds->isNotEmpty()) {
            /** @var list<mixed> $previousOrganizationIds */
            $previousOrganizationIds = $activity?->organizations?->pluck('id') ?? [];
            $previouslySelectedOrganizationIds = collect($previousOrganizationIds)
                ->map(fn ($id) => (int) $id);

            $inactiveOrganizationIds = Organization::query()
                ->whereKey($selectedOrganizationIds)
                ->where('active', false)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->reject(fn ($id) => $previouslySelectedOrganizationIds->contains($id));

            if ($inactiveOrganizationIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'organization_ids' => 'Inactive organizations cannot be newly added to an activity.',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     */
    private function validateAgreementClassificationSelections(array $validated, Collection $agreements): void
    {
        if (empty($validated['agreement_ids'])) {
            return;
        }

        $agreements->each(fn (Agreement $agreement) => $agreement->loadMissing(['deliverables.activityType', 'deliverables.subActivity']));

        $allowedContactFamilyIds = $agreements
            ->flatMap(function ($agreement) {
                return $agreement->deliverables->flatMap(function ($deliverable) {
                    $ids = [];

                    if ($deliverable->contact_family_id) {
                        $ids[] = (int) $deliverable->contact_family_id;
                    }

                    if ($deliverable->activityType?->contact_family_id) {
                        $ids[] = (int) $deliverable->activityType->contact_family_id;
                    }

                    return $ids;
                });
            })
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($allowedContactFamilyIds->isEmpty()) {
            throw ValidationException::withMessages([
                'contact_family_id' => 'Selected agreements do not cover any deliverable activity families.',
            ]);
        }

        $selectedContactFamilyId = (int) $validated['contact_family_id'];
        $selectedActivityTypeId = (int) $validated['activity_type_id'];

        if (! $allowedContactFamilyIds->contains(fn ($id) => (int) $id === (int) $selectedContactFamilyId)) {
            throw ValidationException::withMessages([
                'contact_family_id' => 'Selected family must be covered by at least one chosen agreement deliverable.',
            ]);
        }

        $hasFamilyLevelDeliverable = $agreements
            ->flatMap->deliverables
            ->contains(function ($deliverable) use ($selectedContactFamilyId) {
                return (int) $deliverable->contact_family_id === $selectedContactFamilyId
                    && ! $deliverable->activity_type_id;
            });

        if ($hasFamilyLevelDeliverable) {
            $activityTypeAllowed = ActivityType::query()
                ->whereKey($selectedActivityTypeId)
                ->where('contact_family_id', $selectedContactFamilyId)
                ->where('active', true)
                ->exists();

            if (! $activityTypeAllowed) {
                throw ValidationException::withMessages([
                    'activity_type_id' => 'Selected type must belong to the chosen family.',
                ]);
            }

            return;
        }

        $allowedActivityTypeIds = $agreements
            ->flatMap->deliverables
            ->pluck('activity_type_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $activityTypeAllowed = ActivityType::query()
            ->whereKey($selectedActivityTypeId)
            ->where('contact_family_id', $selectedContactFamilyId)
            ->whereIn('id', $allowedActivityTypeIds)
            ->where('active', true)
            ->exists();

        if (! $activityTypeAllowed) {
            throw ValidationException::withMessages([
                'activity_type_id' => 'Selected activity type must be covered by at least one chosen agreement deliverable.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     */
    private function validateAgreementProjectProgramSelections(array $validated, Collection $agreements): void
    {
        /** @var list<mixed> $projectIds */
        $projectIds = $validated['project_ids'] ?? [];
        $selectedProjectIds = collect($projectIds)->map(fn ($id) => (int) $id);
        /** @var list<mixed> $programIds */
        $programIds = $validated['program_ids'] ?? [];
        $selectedProgramIds = collect($programIds)->map(fn ($id) => (int) $id);

        if ($selectedProjectIds->isEmpty() && $selectedProgramIds->isEmpty()) {
            return;
        }

        if (empty($validated['agreement_ids'])) {
            throw ValidationException::withMessages([
                'project_ids' => 'Select at least one agreement before assigning projects or programs.',
            ]);
        }

        $agreements->each(fn (Agreement $agreement) => $agreement->loadMissing(['programs.projects:id']));

        $allowedProjectIds = $agreements
            ->flatMap(fn ($agreement) => $agreement->projects->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $allowedProgramIds = $agreements
            ->flatMap(fn ($agreement) => $agreement->programs->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($selectedProjectIds->diff($allowedProjectIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'project_ids' => 'Selected projects must belong to at least one chosen agreement.',
            ]);
        }

        if ($selectedProgramIds->diff($allowedProgramIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'program_ids' => 'Selected programs must belong to at least one chosen agreement.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     * @return list<int>
     */
    private function effectiveActivityProgramIds(array $validated, Collection $agreements): array
    {
        $effectiveProgramIds = ProjectProgramScope::effectiveProgramIds(
            $validated['project_ids'] ?? [],
            $validated['program_ids'] ?? []
        );

        if (empty($validated['agreement_ids'])) {
            return array_values($effectiveProgramIds);
        }

        $agreements->each(fn (Agreement $agreement) => $agreement->loadMissing('programs:id'));
        $allowedProgramIds = $agreements
            ->flatMap(fn ($agreement) => $agreement->programs->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique();

        return array_values(collect($effectiveProgramIds)
            ->map(fn ($id) => (int) $id)
            ->intersect($allowedProgramIds)
            ->values()
            ->all());
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function validateParticipantSelections(array $validated, ?Activity $activity = null): void
    {
        /** @var list<mixed> $participantUserIds */
        $participantUserIds = $validated['participant_user_ids'] ?? [];
        $selectedParticipantIds = collect($participantUserIds)->map(fn ($id) => (int) $id);

        if ($selectedParticipantIds->isEmpty()) {
            return;
        }

        /** @var list<mixed> $programIds */
        $programIds = $validated['program_ids'] ?? [];
        $selectedProgramIds = collect($programIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($selectedProgramIds->isEmpty()) {
            throw ValidationException::withMessages([
                'participant_user_ids' => 'Select at least one program before assigning participants.',
            ]);
        }

        $allowedParticipantIds = ProgramParticipantDirectory::allowedUserIdsForProgramIds($selectedProgramIds->all());

        if ($activity) {
            $historicalParticipantIds = $activity->participants()
                ->pluck('users.id')
                ->concat($activity->participantTimes()->whereNotNull('user_id')->pluck('user_id'))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $allowedParticipantIds = array_values(array_unique(array_merge($allowedParticipantIds, $historicalParticipantIds)));
        } else {
            $historicalParticipantIds = [];
        }

        $newParticipantIds = $selectedParticipantIds->diff($historicalParticipantIds);

        if ($newParticipantIds->isNotEmpty()) {
            $hasInactiveNewParticipants = User::query()
                ->whereKey($newParticipantIds)
                ->where('active', false)
                ->exists();

            if ($hasInactiveNewParticipants) {
                throw ValidationException::withMessages([
                    'participant_user_ids' => 'Inactive users cannot be added as activity participants.',
                ]);
            }
        }

        if ($selectedParticipantIds->diff($allowedParticipantIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'participant_user_ids' => 'Selected participants must belong to at least one chosen program.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     * @return array{
     *     requires_contact_time: bool,
     *     requires_participant_time: bool,
     *     tracks_additional_time: bool,
     *     contact_time: array{activity_hours: float, prep_hours: float, follow_up_hours: float}|null,
     *     participant_times: list<array<string, mixed>>
     * }
     */
    private function normalizeTimeTrackingPayload(array $validated, Collection $agreements, ContactFamily $contactFamily): array
    {
        $timeTrackingModes = $agreements
            ->pluck('time_tracking_mode')
            ->filter()
            ->map(fn ($mode) => $mode->value)
            ->values();

        $requiresContactTime = $timeTrackingModes->contains(fn ($mode) => in_array($mode, ['by_contact', 'by_user'], true));
        $requiresParticipantTime = $timeTrackingModes->contains('by_user');
        $tracksAdditionalTime = (bool) $contactFamily->track_additional_time;

        $contactInput = is_array($validated['contact_time'] ?? null) ? $validated['contact_time'] : [];
        $participantInput = is_array($validated['participant_times'] ?? null) ? $validated['participant_times'] : [];
        $normalizedContactTime = null;
        $normalizedParticipantTimes = [];

        if ($requiresContactTime) {
            $activityHours = $contactInput['activity_hours'] ?? null;

            if ($activityHours === null || $activityHours === '') {
                throw ValidationException::withMessages([
                    'contact_time.activity_hours' => 'Activity Time is required when selected agreements require time tracking.',
                ]);
            }

            if (! is_numeric($activityHours) || (float) $activityHours < 0) {
                throw ValidationException::withMessages([
                    'contact_time.activity_hours' => 'Activity Time cannot be negative.',
                ]);
            }

            $normalizedContactTime = [
                'activity_hours' => round((float) $activityHours, 2),
                'prep_hours' => $tracksAdditionalTime ? round((float) ($contactInput['prep_hours'] ?? 0), 2) : 0.0,
                'follow_up_hours' => $tracksAdditionalTime ? round((float) ($contactInput['follow_up_hours'] ?? 0), 2) : 0.0,
            ];

            if ($normalizedContactTime['prep_hours'] < 0 || $normalizedContactTime['follow_up_hours'] < 0) {
                throw ValidationException::withMessages([
                    'contact_time.prep_hours' => 'Prep and Follow Up time cannot be negative.',
                ]);
            }
        }

        if ($requiresParticipantTime) {
            /** @var list<mixed> $participantUserIds */
            $participantUserIds = $validated['participant_user_ids'] ?? [];
            $selectedParticipantIds = collect($participantUserIds)
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($selectedParticipantIds->isEmpty()) {
                throw ValidationException::withMessages([
                    'participant_user_ids' => 'Select at least one Delivered By user when agreements require participant time tracking.',
                ]);
            }

            $users = User::query()->whereIn('id', $selectedParticipantIds)->get()->keyBy('id');

            foreach ($selectedParticipantIds as $participantId) {
                $row = is_array($participantInput[$participantId] ?? null) ? $participantInput[$participantId] : [];
                $hours = $row['hours'] ?? null;
                $prepHours = $tracksAdditionalTime ? ($row['prep_hours'] ?? 0) : 0;
                $followUpHours = $tracksAdditionalTime ? ($row['follow_up_hours'] ?? 0) : 0;

                if ($hours === null || $hours === '') {
                    throw ValidationException::withMessages([
                        "participant_times.{$participantId}.hours" => 'Each selected Delivered By user needs an Activity Time value.',
                    ]);
                }

                if (! is_numeric($hours) || (float) $hours < 0) {
                    throw ValidationException::withMessages([
                        "participant_times.{$participantId}.hours" => 'Participant Activity Time cannot be less than 0.',
                    ]);
                }

                if (! is_numeric($prepHours) || (float) $prepHours < 0) {
                    throw ValidationException::withMessages([
                        "participant_times.{$participantId}.prep_hours" => 'Participant Prep Time cannot be negative.',
                    ]);
                }

                if (! is_numeric($followUpHours) || (float) $followUpHours < 0) {
                    throw ValidationException::withMessages([
                        "participant_times.{$participantId}.follow_up_hours" => 'Participant Follow Up Time cannot be negative.',
                    ]);
                }

                $normalizedParticipantTimes[] = [
                    'user_id' => $participantId,
                    'participant_name' => $users->get($participantId)?->name,
                    'hours' => round((float) $hours, 2),
                    'prep_hours' => round((float) $prepHours, 2),
                    'follow_up_hours' => round((float) $followUpHours, 2),
                    'notes' => null,
                ];
            }
        }

        return [
            'requires_contact_time' => $requiresContactTime,
            'requires_participant_time' => $requiresParticipantTime,
            'tracks_additional_time' => $tracksAdditionalTime,
            'contact_time' => $normalizedContactTime,
            'participant_times' => $normalizedParticipantTimes,
        ];
    }

    /**
     * @param  array<string, mixed>  $timeTracking
     */
    private function syncActivityTimeTracking(Activity $activity, array $timeTracking): void
    {
        if (! ($timeTracking['requires_contact_time'] ?? false) || empty($timeTracking['contact_time'])) {
            $activity->contactTime()->delete();
        } else {
            $activity->contactTime()->updateOrCreate([], $timeTracking['contact_time']);
        }

        $activity->participantTimes()->delete();

        if (($timeTracking['requires_participant_time'] ?? false) && ! empty($timeTracking['participant_times'])) {
            $activity->participantTimes()->createMany($timeTracking['participant_times']);
        }
    }

    /** @param array<string, mixed> $validated */
    private function validateSubActivitySelection(array $validated, ActivityType $activityType, ?Activity $activity = null): ?SubActivity
    {
        $selectedId = isset($validated['sub_activity_id']) ? (int) $validated['sub_activity_id'] : null;
        $agreementIds = array_map('intval', $validated['agreement_ids'] ?? []);
        $keep = $activity !== null && (int) $activity->activity_type_id === (int) $activityType->id
            ? $activity->sub_activity_id : null;
        if ($selectedId !== null) {
            $selected = SubActivityOptions::availableFor((int) $activityType->id, $agreementIds, $keep === null ? null : (int) $keep)->firstWhere('id', $selectedId);
            if ($selected === null) {
                throw ValidationException::withMessages(['sub_activity_id' => 'Selected sub-activity is not available for this activity type.']);
            }
            $selected->load('subActivityLoggingFields.programs:id');

            return $selected;
        }

        if (! ($activity?->canKeepNoSubActivity($activityType) ?? false)
            && SubActivityOptions::availableFor((int) $activityType->id, $agreementIds)->isNotEmpty()) {
            throw ValidationException::withMessages(['sub_activity_id' => 'Select a sub-activity for '.$activityType->name.'.']);
        }

        return null;
    }

    private function syncActivityDurationSnapshot(Activity $activity, ActivityType $activityType, bool $activityTypeChanged, ?SubActivity $subActivity = null): void
    {
        if (! $activityTypeChanged) {
            return;
        }

        $activity->update(ActivityTypeDuration::snapshotForSelection($activityType, $subActivity));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     */
    private function validateAgreementFundingSources(array $validated, Collection $agreements): void
    {
        $eligibleSets = ActivityFundingSourceTokens::buildEligibleTokenSets($agreements);

        $fundingInput = $validated['funding_sources'] ?? [];

        foreach ($agreements as $agreement) {
            $agreementId = (int) $agreement->id;
            $eligible = $eligibleSets[$agreementId] ?? [
                ActivityAgreementFundingSource::ROLE_PAYOR => [],
                ActivityAgreementFundingSource::ROLE_PAYEE => [],
            ];

            $enabledRoles = [
                ActivityAgreementFundingSource::ROLE_PAYOR => (bool) $agreement->require_payor,
                ActivityAgreementFundingSource::ROLE_PAYEE => (bool) $agreement->require_payee,
            ];

            foreach ($enabledRoles as $role => $enabled) {
                if (! $enabled) {
                    continue;
                }

                $eligibleTokens = $eligible[$role] ?? [];
                /** @var list<mixed> $selectedTokenInput */
                $selectedTokenInput = data_get($fundingInput, "{$agreementId}.{$role}", []);
                $selectedTokens = collect($selectedTokenInput)
                    ->filter(fn ($token) => is_string($token) && $token !== '')
                    ->values();

                if ($selectedTokens->isEmpty()) {
                    continue;
                }

                foreach ($selectedTokens as $index => $token) {
                    $parsed = ActivityFundingSourceTokens::parseToken($token);

                    if (! $parsed || ! in_array($token, $eligibleTokens, true)) {
                        throw ValidationException::withMessages([
                            "funding_sources.{$agreementId}.{$role}.{$index}" => 'The selected funding source is not valid for this agreement.',
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     */
    private function syncAgreementFundingSources(Activity $activity, array $validated, Collection $agreements): void
    {
        $activity->agreementFundingSources()->delete();

        $fundingInput = $validated['funding_sources'] ?? [];
        $rows = [];

        foreach ($agreements as $agreement) {
            $agreementId = (int) $agreement->id;

            $roleRequirements = [
                ActivityAgreementFundingSource::ROLE_PAYOR => (bool) $agreement->require_payor,
                ActivityAgreementFundingSource::ROLE_PAYEE => (bool) $agreement->require_payee,
            ];

            foreach ($roleRequirements as $role => $required) {
                if (! $required) {
                    continue;
                }

                /** @var list<mixed> $tokenInput */
                $tokenInput = data_get($fundingInput, "{$agreementId}.{$role}", []);
                $tokens = collect($tokenInput)
                    ->filter(fn ($token) => is_string($token) && $token !== '')
                    ->unique()
                    ->values();

                foreach ($tokens as $token) {
                    $parsed = ActivityFundingSourceTokens::parseToken($token);

                    if (! $parsed) {
                        continue;
                    }

                    $snapshot = ActivityFundingSourceTokens::snapshotForSelection($agreement, $role, $parsed);

                    if (is_array($snapshot['kfs_numbers_snapshot'] ?? null)) {
                        $snapshot['kfs_numbers_snapshot'] = json_encode(array_values($snapshot['kfs_numbers_snapshot']));
                    }

                    $rows[] = [
                        'activity_id' => $activity->id,
                        'agreement_id' => $agreementId,
                        'role' => $role,
                        'source_type' => $parsed['source_type'],
                        'source_id' => $parsed['source_id'],
                        ...$snapshot,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }
        }

        if ($rows !== []) {
            ActivityAgreementFundingSource::insert($rows);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function rulesForField(LoggingField $field, bool $required, string $inputKey, mixed $existingValue = null): array
    {
        $prefix = $required ? ['required'] : ['nullable'];
        $fieldType = $field->field_type;
        $optionValues = $field->optionValues();
        $hasExistingDocument = is_string($existingValue) && $existingValue !== ''
            && ! $this->loggingDocumentWasCleared($inputKey);

        return match ($fieldType) {
            'number' => [$inputKey => array_merge($prefix, ['integer'])],
            'decimal' => [$inputKey => array_merge($prefix, ['numeric'])],
            'date' => [$inputKey => array_merge($prefix, ['date_format:Y-m-d'])],
            LoggingField::FIELD_TYPE_CHECKBOX => [$inputKey => array_merge($prefix, ['boolean'])],
            LoggingField::FIELD_TYPE_SELECT => [$inputKey => array_merge($prefix, [Rule::in($optionValues)])],
            LoggingField::FIELD_TYPE_MULTISELECT => [
                $inputKey => array_merge($prefix, ['array', 'min:1']),
                $inputKey.'.*' => ['string', Rule::in($optionValues)],
            ],
            'document' => [$inputKey => array_merge(
                $required && ! $hasExistingDocument ? ['required'] : ['nullable'],
                [
                    File::types((array) config('uploads.activity_document_types'))
                        ->max(config('uploads.max_file_kb')),
                ]
            )],
            'textarea', 'text' => [$inputKey => array_merge($prefix, ['string', 'max:5000'])],
            default => [$inputKey => array_merge($prefix, ['string', 'max:5000'])],
        };
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  Collection<int, Agreement>  $agreements
     */
    private function syncLoggingFieldAnswers(Activity $activity, array $validated, Collection $agreements, ContactFamily $contactFamily, ActivityType $activityType, ?SubActivity $subActivity = null): void
    {
        $activity->loadMissing('loggingFieldAnswers');
        $scopedFields = $this->scopedLoggingFields($agreements, $contactFamily, $activityType, $validated['program_ids'] ?? [], $subActivity);

        $existingAgreementValues = $activity->agreement_logging_values;
        $existingContactFamilyValues = $activity->contact_family_logging_values;
        $existingActivityValues = $activity->activity_type_logging_values;
        $payload = [];

        foreach ($agreements as $agreement) {
            foreach ($scopedFields['agreements'][(string) $agreement->id] ?? collect() as $field) {
                $existingAnswer = $activity->loggingFieldAnswer('agreement', (int) $field->id, (int) $agreement->id);
                $answer = $this->buildLoggingFieldAnswerPayload(
                    $field,
                    'agreement',
                    (int) $agreement->id,
                    data_get($validated, "agreement_logging_values.{$agreement->id}.{$field->id}"),
                    request()->file("agreement_logging_values.{$agreement->id}.{$field->id}"),
                    ($existingAnswer !== null ? $existingAnswer->file_path : null) ?? data_get($existingAgreementValues, "{$agreement->id}.{$field->id}"),
                    $existingAnswer?->originalFileName(),
                    $this->loggingDocumentWasCleared("agreement_logging_values.{$agreement->id}.{$field->id}")
                );

                if ($answer !== null) {
                    $payload[] = $answer;
                }
            }
        }

        foreach ($scopedFields['contact_family'] as $field) {
            $existingAnswer = $activity->loggingFieldAnswer('contact_family', (int) $field->id, (int) $contactFamily->id);
            $answer = $this->buildLoggingFieldAnswerPayload(
                $field,
                'contact_family',
                (int) $contactFamily->id,
                data_get($validated, "contact_family_logging_values.{$field->id}"),
                request()->file("contact_family_logging_values.{$field->id}"),
                ($existingAnswer !== null ? $existingAnswer->file_path : null) ?? data_get($existingContactFamilyValues, (string) $field->id),
                $existingAnswer?->originalFileName(),
                $this->loggingDocumentWasCleared("contact_family_logging_values.{$field->id}")
            );

            if ($answer !== null) {
                $payload[] = $answer;
            }
        }

        foreach ($scopedFields['activity_type'] as $field) {
            $existingAnswer = $activity->loggingFieldAnswer('activity_type', (int) $field->id, (int) $activityType->id);
            $answer = $this->buildLoggingFieldAnswerPayload(
                $field,
                'activity_type',
                (int) $activityType->id,
                data_get($validated, "activity_logging_values.{$field->id}"),
                request()->file("activity_logging_values.{$field->id}"),
                ($existingAnswer !== null ? $existingAnswer->file_path : null) ?? data_get($existingActivityValues, (string) $field->id),
                $existingAnswer?->originalFileName(),
                $this->loggingDocumentWasCleared("activity_logging_values.{$field->id}")
            );

            if ($answer !== null) {
                $payload[] = $answer;
            }
        }

        if ($subActivity !== null) {
            foreach ($scopedFields['sub_activity'] as $field) {
                $existingAnswer = $activity->loggingFieldAnswer('sub_activity', (int) $field->id, (int) $subActivity->id);
                $answer = $this->buildLoggingFieldAnswerPayload(
                    $field,
                    'sub_activity',
                    (int) $subActivity->id,
                    data_get($validated, "sub_activity_logging_values.{$field->id}"),
                    request()->file("sub_activity_logging_values.{$field->id}"),
                    $existingAnswer?->file_path,
                    $existingAnswer?->originalFileName(),
                    $this->loggingDocumentWasCleared("sub_activity_logging_values.{$field->id}")
                );

                if ($answer !== null) {
                    $payload[] = $answer;
                }
            }
        }

        $activity->loggingFieldAnswers()->delete();

        if (! empty($payload)) {
            $activity->loggingFieldAnswers()->createMany($payload);
        }
    }

    private function loggingDocumentWasCleared(string $inputKey): bool
    {
        return request()->boolean(str_replace('_logging_values', '_logging_cleared', $inputKey));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildLoggingFieldAnswerPayload(LoggingField $field, string $contextType, int $contextId, mixed $rawValue, mixed $uploadedFile = null, mixed $existingValue = null, ?string $existingFileName = null, bool $cleared = false): ?array
    {
        $payload = [
            'logging_field_id' => $field->id,
            'context_type' => $contextType,
            'context_id' => $contextId,
            'value_text' => null,
            'value_json' => null,
            'value_number' => null,
            'value_boolean' => null,
            'file_path' => null,
            'file_name' => null,
        ];

        if ($field->field_type === 'document') {
            if ($uploadedFile) {
                if (! $uploadedFile->isValid()) {
                    throw ValidationException::withMessages([
                        'document' => 'The document failed to upload. Check the file size and try again.',
                    ]);
                }

                $path = $this->privateFiles->store($uploadedFile, 'activity-documents');
                $fileName = basename((string) $uploadedFile->getClientOriginalName());
            } elseif ($cleared) {
                $path = null;
                $fileName = null;
            } else {
                $path = is_string($existingValue) && $existingValue !== '' ? $existingValue : null;
                $fileName = is_string($existingFileName) && $existingFileName !== ''
                    ? $existingFileName
                    : (is_string($path) ? basename($path) : null);
            }

            return $path ? array_merge($payload, [
                'file_path' => $path,
                'file_name' => $fileName !== '' ? $fileName : null,
            ]) : null;
        }

        $value = $this->normalizeLoggingFieldValue($field->field_type, $rawValue);

        return match ($field->field_type) {
            'number', 'decimal' => $value === null ? null : array_merge($payload, ['value_number' => $value]),
            LoggingField::FIELD_TYPE_CHECKBOX => array_merge($payload, ['value_boolean' => $value]),
            LoggingField::FIELD_TYPE_MULTISELECT => $value === null ? null : array_merge($payload, ['value_json' => $value]),
            default => $value === null ? null : array_merge($payload, ['value_text' => (string) $value]),
        };
    }

    private function normalizeLoggingFieldValue(string $fieldType, mixed $value): mixed
    {
        return match ($fieldType) {
            'number' => $value === null || $value === '' ? null : (int) $value,
            'decimal' => $value === null || $value === '' ? null : (float) $value,
            LoggingField::FIELD_TYPE_CHECKBOX => (bool) $value,
            LoggingField::FIELD_TYPE_MULTISELECT => $this->normalizeLoggingFieldSelections($value),
            default => $value === '' ? null : $value,
        };
    }

    /**
     * @return array<int, string>|null
     */
    private function normalizeLoggingFieldSelections(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        /** @var array<int, mixed> $items */
        $items = $value;
        $selections = collect($items)
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $selections === [] ? null : $selections;
    }

    public function downloadLoggingFieldDocument(Activity $activity, string $context, int $fieldId, ?int $agreementId = null): Response
    {
        $this->authorize('view', $activity);

        abort_unless(in_array($context, ['agreement', 'activity_type', 'contact_family', 'sub_activity'], true), 404);

        $contextId = match ($context) {
            'agreement' => $agreementId,
            'activity_type' => $activity->activity_type_id,
            'sub_activity' => $activity->sub_activity_id,
            default => $activity->activityType()->value('contact_family_id'),
        };

        $answer = $activity->loggingFieldAnswer($context, $fieldId, $contextId ? (int) $contextId : null);
        $path = $answer?->file_path;
        $filename = $answer?->originalFileName() ?? (is_string($path) ? basename($path) : 'document');

        return $this->privateFiles->serve((string) $path, $filename);
    }
}
