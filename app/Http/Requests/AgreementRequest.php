<?php

namespace App\Http\Requests;

use App\Enums\AgreementTimeTrackingRequirement;
use App\Enums\ProgramScopeMode;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementDeliverable;
use App\Models\ContactFamily;
use App\Models\Organization;
use App\Models\Program;
use App\Models\SubActivity;
use App\Models\Team;
use App\Models\User;
use App\Services\CertificationAssignmentSyncService;
use App\Support\ActivityTypeDuration;
use App\Support\Authorization\ScopeSync;
use App\Support\DeliverableHistoryScope;
use App\Support\ProjectProgramScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\Validator;

class AgreementRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        $agreement = $this->route('agreement');

        if ($agreement instanceof Agreement) {
            return $user->can('update', $agreement);
        }

        return $user->can('create', Agreement::class);
    }

    public function messages(): array
    {
        return [
            'kfs_numbers.*.regex' => 'Each KFS number must be 1-7 alphanumeric characters.',
            'kfs_numbers.*.max' => 'Each KFS number must be 1-7 alphanumeric characters.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
            'organization_ids' => ['nullable', 'array'],
            'organization_ids.*' => ['exists:organizations,id'],
            'organization_payor_source_ids' => ['nullable', 'array'],
            'organization_payor_source_ids.*' => ['distinct', 'exists:organizations,id'],
            'organization_recipient_ids' => ['nullable', 'array'],
            'organization_recipient_ids.*' => ['distinct', 'exists:organizations,id'],
            'kfs_numbers' => ['nullable', 'array'],
            'kfs_numbers.*' => ['nullable', 'string', 'max:7', 'regex:/^[A-Za-z0-9]+$/'],
            'organization_kfs_numbers' => ['nullable', 'array'],
            'state_ids' => ['nullable', 'array'],
            'state_ids.*' => ['exists:states,id'],
            'program_scope_mode' => ['required', Rule::in([ProgramScopeMode::All->value, ProgramScopeMode::Specific->value])],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
            'abstract' => ['nullable', 'string', 'max:2000'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'extension_start_date' => ['nullable', 'date'],
            'extension_end_date' => ['nullable', 'date', 'after_or_equal:extension_start_date'],
            'time_tracking_mode' => ['required', Rule::in(array_merge(['none'], AgreementTimeTrackingRequirement::values()))],
            'require_payor' => ['nullable', 'boolean'],
            'require_payee' => ['nullable', 'boolean'],
            'coi_required' => ['sometimes', 'boolean'],
            'coi_approved' => ['sometimes', 'boolean'],
            'certification_candidates' => ['nullable', 'array'],
            'certification_candidates.*' => ['array'],
            'certification_candidates.*.id' => ['nullable', 'integer'],
            'certification_candidates.*._delete' => ['nullable', 'boolean'],
            'certification_candidates.*.certification_candidate_id' => ['nullable', 'integer'],
            'certification_candidates.*.name' => ['nullable', 'string', 'max:255'],
            'certification_candidates.*.email' => ['nullable', 'string', 'max:255'],
            'certification_candidates.*.start_date' => ['nullable', 'date'],
            'certification_candidates.*.notes' => ['nullable', 'string', 'max:2000'],
            'certification_candidates.*.assignments' => ['nullable', 'array'],
            'certification_candidates.*.assignments.*' => ['array'],
            'certification_candidates.*.assignments.*.enrollment_id' => ['nullable', 'integer'],
            'certification_candidates.*.assignments.*.certificate_id' => ['nullable', 'integer'],
            'certification_candidates.*.assignments.*.enrolled_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'certification_candidates.*.assignments.*.coach_user_id' => ['nullable', 'integer'],
            'certification_candidates.*.assignments.*._delete' => ['nullable', 'boolean'],
            'deleted_attachment_ids' => ['nullable', 'array'],
            'deleted_attachment_ids.*' => ['integer', 'exists:agreement_attachments,id'],

            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['distinct', 'exists:users,id'],
            'team_ids' => ['nullable', 'array'],
            'team_ids.*' => ['distinct', 'exists:teams,id'],
            'principal_investigator_ids' => ['nullable', 'array'],
            'principal_investigator_ids.*' => ['distinct', 'exists:users,id'],

            'agreement_logging_field_ids' => ['nullable', 'array'],
            'agreement_logging_field_ids.*' => ['exists:logging_fields,id'],
            'required_agreement_logging_field_ids' => ['nullable', 'array'],
            'required_agreement_logging_field_ids.*' => ['exists:logging_fields,id'],

            'deliverables' => ['nullable', 'array'],
            'deliverables.*.id' => ['nullable', 'integer'],
            'deliverables.*.activity_type_id' => ['nullable', 'exists:activity_types,id'],
            'deliverables.*.sub_activity_id' => ['nullable', 'exists:sub_activities,id'],
            'deliverables.*.contact_family_id' => ['nullable', 'exists:contact_families,id'],
            'deliverables.*.program_id' => ['nullable', 'exists:programs,id'],
            'deliverables.*.metric_type' => ['nullable', Rule::in(['time', 'completion'])],
            'deliverables.*.time_basis' => ['nullable', Rule::in(['observed', 'allotted'])],
            'deliverables.*.allotted_time_unit' => ['nullable', Rule::in(['days', 'hours'])],
            'deliverables.*.contribution_basis' => ['nullable', Rule::in(['contact', 'user'])],
            'deliverables.*.user_grouping_mode' => ['nullable', Rule::in(['joint', 'individual'])],
            'deliverables.*.include_additional_time' => ['nullable', 'boolean'],
            'deliverables.*.target_quantity' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'deliverables.*.suggested_due_date' => ['nullable', 'date'],
            'deliverables.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'deliverables.*.notes' => ['nullable', 'string', 'max:5000'],
            'deliverables.*.user_ids' => ['nullable', 'array'],
            'deliverables.*.user_ids.*' => ['exists:users,id'],
            'deliverables.*.user_assigned_at' => ['nullable', 'array'],
            'deliverables.*.user_assigned_at.*' => ['nullable', 'date'],
            'deliverables.*.team_ids' => ['nullable', 'array'],
            'deliverables.*.team_ids.*' => ['exists:teams,id'],
            'deliverables.*.team_assigned_at' => ['nullable', 'array'],
            'deliverables.*.team_assigned_at.*' => ['nullable', 'date'],
            'deliverables.*.user_targets' => ['nullable', 'array'],
            'deliverables.*.user_targets.*' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'deliverables.*.team_targets' => ['nullable', 'array'],
            'deliverables.*.team_targets.*' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'deliverables.*._delete' => ['nullable', 'boolean'],

            'attachments' => ['nullable', 'array'],
            'attachments.*' => [
                File::types((array) config('uploads.agreement_types'))
                    ->max(config('uploads.max_file_kb')),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            /** @var list<mixed> $projectIdsInput */
            $projectIdsInput = $this->input('project_ids', []);
            $projectIds = collect($projectIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            /** @var list<mixed> $programIdsInput */
            $programIdsInput = $this->input('program_ids', []);
            $programIds = collect($programIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();
            $programScopeMode = ProjectProgramScope::normalizeMode(
                $this->input('program_scope_mode', ProgramScopeMode::Specific->value),
                Agreement::class
            );

            /** @var list<mixed> $stateIdsInput */
            $stateIdsInput = $this->input('state_ids', []);
            $stateIds = collect($stateIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            ProjectProgramScope::validateModeSelection(
                $validator,
                $programScopeMode,
                Agreement::class,
                $projectIds->all(),
                $programIds->all()
            );

            $agreement = $this->route('agreement');
            $existingMode = $agreement instanceof Agreement ? $agreement->program_scope_mode : ProgramScopeMode::None;
            $existingProgramIds = $agreement instanceof Agreement
                ? $agreement->programs()->pluck('programs.id')->all()
                : [];
            $actor = $this->user();
            assert($actor instanceof User);

            ScopeSync::validateSubmittedMode(
                $validator,
                $actor,
                $existingMode,
                $programScopeMode,
            );
            ScopeSync::validateSubmittedProgramsAreInAdminScope(
                $validator,
                $actor,
                $programIds->all(),
                $existingProgramIds,
            );

            if ($stateIds->isEmpty()) {
                $validator->errors()->add('state_ids', 'Select at least one state.');
            }

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $selectedProgramIdSet = $programScopeMode === ProgramScopeMode::All
                ? Program::query()->where('active', true)->pluck('id')->map(fn ($id) => (int) $id)->values()
                : $programIds->map(fn ($id) => (int) $id)->values();
            $selectedStateIdSet = $stateIds->map(fn ($id) => (int) $id)->values();

            $matchesSelectedScope = function (Collection $scopedIds, bool $allowGlobal, Collection $selectedIdSet): bool {
                if ($scopedIds->isEmpty()) {
                    return $allowGlobal;
                }

                if ($selectedIdSet->isEmpty()) {
                    return false;
                }

                return $scopedIds->intersect($selectedIdSet)->isNotEmpty();
            };

            $matchesSelectedPrograms = function (
                Collection $scopedProgramIds,
                ProgramScopeMode|string|null $entityMode,
                string $entityModelClass,
            ) use ($programScopeMode, $selectedProgramIdSet): bool {
                if ($programScopeMode === ProgramScopeMode::All) {
                    return ProjectProgramScope::modeAllowsAnyPrograms($entityMode, $entityModelClass);
                }

                $normalizedEntityMode = ProjectProgramScope::normalizeMode($entityMode, $entityModelClass);

                if ($normalizedEntityMode === ProgramScopeMode::All) {
                    return true;
                }

                if ($normalizedEntityMode === ProgramScopeMode::None) {
                    return false;
                }

                if ($selectedProgramIdSet->isEmpty()) {
                    return false;
                }

                return $scopedProgramIds
                    ->map(fn ($id) => (int) $id)
                    ->intersect($selectedProgramIdSet)
                    ->isNotEmpty();
            };

            $matchesSelectedStates = function (Collection $scopedStateIds, bool $allowGlobal) use ($matchesSelectedScope, $selectedStateIdSet): bool {
                return $matchesSelectedScope($scopedStateIds, $allowGlobal, $selectedStateIdSet);
            };

            /** @var list<mixed> $organizationIdsInput */
            $organizationIdsInput = $this->input('organization_ids', []);
            $organizationIds = collect($organizationIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($organizationIds->isNotEmpty()) {
                $previouslySelectedOrganizationIds = collect();
                if ($this->route('agreement') instanceof Agreement) {
                    $previouslySelectedOrganizationIds = $this->route('agreement')
                        ->organizations()
                        ->pluck('organizations.id')
                        ->map(fn ($id) => (int) $id);
                }

                $organizations = Organization::query()
                    ->whereKey($organizationIds)
                    ->with(['programs:id', 'states:id'])
                    ->get();

                $inactiveOrganizationIds = $organizations
                    ->filter(fn (Organization $organization) => ! $organization->active
                        && ! $previouslySelectedOrganizationIds->contains((int) $organization->id))
                    ->pluck('id');

                if ($inactiveOrganizationIds->isNotEmpty()) {
                    $validator->errors()->add('organization_ids', 'Inactive organizations cannot be newly added to an agreement.');
                }

                $invalidOrganizationIds = $organizations
                    ->filter(function (Organization $organization) use ($matchesSelectedPrograms, $matchesSelectedStates) {
                        $organizationProgramIds = $organization->programs->pluck('id')->map(fn ($id) => (int) $id)->values();
                        $organizationStateIds = $organization->states->pluck('id')->map(fn ($id) => (int) $id)->values();

                        return ! $matchesSelectedPrograms($organizationProgramIds, $organization->program_scope_mode, Organization::class)
                            || ! $matchesSelectedStates($organizationStateIds, false);
                    })
                    ->pluck('id');

                if ($invalidOrganizationIds->isNotEmpty()) {
                    $validator->errors()->add('organization_ids', 'Selected organizations must match at least one selected program and one selected state.');
                }
            }

            $selectedOrganizationIdSet = $organizationIds->all();

            /** @var list<mixed> $payorSourceIdsInput */
            $payorSourceIdsInput = $this->input('organization_payor_source_ids', []);
            $orphanPayorSourceIds = collect($payorSourceIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->reject(fn ($id) => in_array($id, $selectedOrganizationIdSet, true));

            if ($orphanPayorSourceIds->isNotEmpty()) {
                $validator->errors()->add('organization_payor_source_ids', 'Payor source organizations must be selected on the agreement.');
            }

            /** @var list<mixed> $recipientIdsInput */
            $recipientIdsInput = $this->input('organization_recipient_ids', []);
            $orphanRecipientIds = collect($recipientIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->reject(fn ($id) => in_array($id, $selectedOrganizationIdSet, true));

            if ($orphanRecipientIds->isNotEmpty()) {
                $validator->errors()->add('organization_recipient_ids', 'Recipient organizations must be selected on the agreement.');
            }

            $normalizeKfsNumbers = function ($values): Collection {
                /** @var array<int, mixed> $items */
                $items = $values ?? [];

                return collect($items)
                    ->filter(fn ($value) => is_string($value) || is_numeric($value))
                    ->map(fn ($value) => strtoupper(trim((string) $value)))
                    ->filter()
                    ->unique()
                    ->values();
            };

            $selectedKfsNumbers = $normalizeKfsNumbers($this->input('kfs_numbers', []));

            foreach (($this->input('organization_kfs_numbers', []) ?? []) as $organizationId => $numbers) {
                if (! is_array($numbers)) {
                    continue;
                }

                $normalizedOrganizationId = (int) $organizationId;

                if (! in_array($normalizedOrganizationId, $selectedOrganizationIdSet, true)) {
                    if ($normalizeKfsNumbers($numbers)->isNotEmpty()) {
                        $validator->errors()->add('organization_kfs_numbers', 'Organizations with KFS assignments must be selected on the agreement.');
                    }

                    continue;
                }

                $unknownNumbers = $normalizeKfsNumbers($numbers)
                    ->reject(fn (string $number) => $selectedKfsNumbers->contains($number));

                if ($unknownNumbers->isNotEmpty()) {
                    $validator->errors()->add(
                        'organization_kfs_numbers.'.$organizationId,
                        'Organization KFS assignments must use KFS numbers attached to this agreement.'
                    );
                }
            }

            /** @var list<mixed> $directUserIdsInput */
            $directUserIdsInput = $this->input('user_ids', []);
            $directUserIds = collect($directUserIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($directUserIds->isNotEmpty()) {
                $hasInactiveDirectUsers = User::query()
                    ->whereKey($directUserIds)
                    ->where('active', false)
                    ->exists();

                if ($hasInactiveDirectUsers) {
                    $validator->errors()->add('user_ids', 'Inactive users cannot be assigned to agreements.');
                }
            }

            /** @var list<mixed> $teamIdsInput */
            $teamIdsInput = $this->input('team_ids', []);
            $teamIds = collect($teamIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($teamIds->isNotEmpty()) {
                $invalidTeamIds = Team::query()
                    ->whereKey($teamIds)
                    ->with('programs:id')
                    ->get()
                    ->filter(fn (Team $team) => ! $matchesSelectedPrograms(
                        $team->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                        $team->program_scope_mode,
                        Team::class
                    ))
                    ->pluck('id');

                if ($invalidTeamIds->isNotEmpty()) {
                    $validator->errors()->add('team_ids', 'Selected teams must match one of the selected programs.');
                }
            }

            if ($directUserIds->isNotEmpty()) {
                $invalidDirectUserIds = User::query()
                    ->whereKey($directUserIds)
                    ->with('programs:id')
                    ->get()
                    ->filter(fn (User $user) => ! $matchesSelectedPrograms(
                        $user->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                        $user->program_scope_mode,
                        User::class
                    ))
                    ->pluck('id');

                if ($invalidDirectUserIds->isNotEmpty()) {
                    $validator->errors()->add('user_ids', 'Selected users must match one of the selected programs.');
                }
            }

            $teamUserIds = Team::query()
                ->whereKey($teamIds)
                ->with(['users:id'])
                ->get()
                ->flatMap(fn (Team $team) => $team->users->pluck('id'))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $effectiveUserIds = $directUserIds
                ->merge($teamUserIds)
                ->unique()
                ->values();

            if ($effectiveUserIds->isEmpty()) {
                $validator->errors()->add('membership', 'Add at least one user or team to the agreement.');
            }

            /** @var list<mixed> $principalInvestigatorIdsInput */
            $principalInvestigatorIdsInput = $this->input('principal_investigator_ids', []);
            $principalInvestigatorIds = collect($principalInvestigatorIdsInput)
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($principalInvestigatorIds->isNotEmpty()) {
                $hasInactivePrincipalInvestigators = User::query()
                    ->whereKey($principalInvestigatorIds)
                    ->where('active', false)
                    ->exists();

                if ($hasInactivePrincipalInvestigators) {
                    $validator->errors()->add('principal_investigator_ids', 'Inactive users cannot be principal investigators.');
                }
            }

            if ($principalInvestigatorIds->isEmpty()) {
                $validator->errors()->add('principal_investigator_ids', 'Select at least one principal investigator. Use the PI toggle on a selected user.');

                return;
            }

            if ($principalInvestigatorIds->diff($effectiveUserIds)->isNotEmpty()) {
                $validator->errors()->add('principal_investigator_ids', 'Principal investigators must be selected from the users assigned to this agreement.');
            }

            /** @var list<mixed> $agreementLoggingFieldIdsInput */
            $agreementLoggingFieldIdsInput = $this->input('agreement_logging_field_ids', []);
            ProjectProgramScope::validateLoggingFieldsFitScope(
                $validator,
                $actor,
                $agreement instanceof Agreement ? $agreement : new Agreement,
                $programScopeMode,
                array_values($programIds->all()),
                ProjectProgramScope::normalizeIds($agreementLoggingFieldIdsInput),
                'agreement_logging_field_ids',
            );

            /** @var list<mixed> $deliverablesInput */
            $deliverablesInput = $this->input('deliverables', []);
            $deliverables = collect($deliverablesInput)
                ->filter(fn ($row) => is_array($row) && empty($row['_delete']))
                ->values();

            $existingAgreement = $this->route('agreement');
            if ($existingAgreement instanceof Agreement) {
                $existingAgreement->loadMissing([
                    'deliverables',
                    'agreementActivityHistories',
                ]);
            }

            $deliverableContactFamilyIds = $deliverables
                ->pluck('contact_family_id')
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($deliverableContactFamilyIds->isNotEmpty()) {
                $invalidContactFamilyIds = ContactFamily::query()
                    ->whereKey($deliverableContactFamilyIds)
                    ->with('programs:id')
                    ->get()
                    ->filter(fn (ContactFamily $family) => ! $matchesSelectedPrograms(
                        $family->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                        $family->program_scope_mode,
                        ContactFamily::class
                    ))
                    ->pluck('id');

                if ($invalidContactFamilyIds->isNotEmpty()) {
                    $validator->errors()->add('deliverables', 'Deliverable activity families must be global or match one of the selected programs.');
                }
            }

            $deliverableActivityTypeIds = $deliverables
                ->pluck('activity_type_id')
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($deliverableActivityTypeIds->isNotEmpty()) {
                $invalidActivityTypeIds = ActivityType::query()
                    ->whereKey($deliverableActivityTypeIds)
                    ->with('programs:id')
                    ->get()
                    ->filter(fn (ActivityType $type) => ! $matchesSelectedPrograms(
                        $type->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                        $type->program_scope_mode,
                        ActivityType::class
                    ))
                    ->pluck('id');

                if ($invalidActivityTypeIds->isNotEmpty()) {
                    $validator->errors()->add('deliverables', 'Deliverable activity types must be global or match one of the selected programs.');
                }
            }

            $deliverableProgramIds = $deliverables
                ->pluck('program_id')
                ->filter(fn ($id) => $id !== null && $id !== '')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($programScopeMode !== ProgramScopeMode::All && $deliverableProgramIds->isNotEmpty()) {
                $invalidDeliverableProgramIds = $deliverableProgramIds
                    ->diff($selectedProgramIdSet)
                    ->values();

                if ($invalidDeliverableProgramIds->isNotEmpty()) {
                    $validator->errors()->add('deliverables', 'Deliverable program filters must belong to the selected agreement programs.');
                }
            }

            $agreementMemberUserIdsViaTeam = collect();
            if ($teamIds->isNotEmpty()) {
                $agreementMemberUserIdsViaTeam = Team::query()
                    ->whereKey($teamIds)
                    ->with(['programs:id', 'users:id'])
                    ->get()
                    ->filter(fn (Team $team) => $matchesSelectedPrograms(
                        $team->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                        $team->program_scope_mode,
                        Team::class
                    ))
                    ->flatMap(fn (Team $team) => $team->users->pluck('id'))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();
            }

            $scopedActivityTypes = ActivityType::query()
                ->with(['programs:id', 'subActivities.programs:id'])
                ->get();

            foreach ($this->input('deliverables', []) as $deliverableKey => $row) {
                if (! is_array($row) || ! empty($row['_delete'])) {
                    continue;
                }

                $existingDeliverable = null;
                if ($existingAgreement instanceof Agreement && ! empty($row['id'])) {
                    $existingDeliverable = $existingAgreement->deliverables->firstWhere('id', (int) $row['id']);
                }

                if (empty($row['contact_family_id'])) {
                    $validator->errors()->add("deliverables.{$deliverableKey}.contact_family_id", 'Deliverables must select an activity family.');
                }

                $contactFamily = null;
                if (! empty($row['contact_family_id'])) {
                    $contactFamily = ContactFamily::query()->find((int) $row['contact_family_id']);
                }

                if (! empty($row['activity_type_id']) && $contactFamily) {
                    $activityType = ActivityType::query()->find((int) $row['activity_type_id']);

                    if ($activityType && (int) $activityType->contact_family_id !== (int) $contactFamily->id) {
                        $validator->errors()->add("deliverables.{$deliverableKey}.activity_type_id", 'Deliverable activity types must belong to the selected activity family.');
                    }
                }

                if (! empty($row['sub_activity_id'])) {
                    $subActivity = SubActivity::query()->with('programs:id')->find((int) $row['sub_activity_id']);
                    if (empty($row['activity_type_id']) || ($subActivity && (int) $subActivity->activity_type_id !== (int) $row['activity_type_id'])) {
                        $validator->errors()->add("deliverables.{$deliverableKey}.sub_activity_id", 'Deliverable sub-activities must belong to the selected activity type.');
                    }
                    if ($subActivity && ! $matchesSelectedPrograms(
                        $subActivity->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                        $subActivity->program_scope_mode,
                        SubActivity::class
                    )) {
                        $validator->errors()->add('deliverables', 'Deliverable sub-activities must be global or match one of the selected programs.');
                    }
                }

                $deliverableClassificationChanged = $existingDeliverable
                    && $this->deliverableClassificationChanged($existingDeliverable, $row);
                $existingHistories = $existingAgreement instanceof Agreement
                    ? $existingAgreement->agreementActivityHistories
                    : collect();
                $deliverableScopeHasHistory = $existingDeliverable
                    && $this->deliverableScopeHasHistory($existingHistories, $existingDeliverable);

                $metricType = $row['metric_type'] ?? null;
                $timeBasis = $row['time_basis'] ?? null;
                $contributionBasis = $row['contribution_basis'] ?? null;
                $groupingMode = $row['user_grouping_mode'] ?? null;
                /** @var list<mixed> $deliverableUserIdsInput */
                $deliverableUserIdsInput = $row['user_ids'] ?? [];
                $deliverableUserIds = collect($deliverableUserIdsInput)
                    ->filter(fn ($id) => $id !== null && $id !== '')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();
                /** @var list<mixed> $deliverableTeamIdsInput */
                $deliverableTeamIdsInput = $row['team_ids'] ?? [];
                $deliverableTeamIds = collect($deliverableTeamIdsInput)
                    ->filter(fn ($id) => $id !== null && $id !== '')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                if (! $metricType) {
                    $validator->errors()->add("deliverables.{$deliverableKey}.metric_type", 'Deliverable metric type is required.');
                }

                if ($metricType === 'time') {
                    $timeBasis = $timeBasis ?: 'observed';

                    if (! in_array($timeBasis, ['observed', 'allotted'], true)) {
                        $validator->errors()->add("deliverables.{$deliverableKey}.time_basis", 'Deliverable time basis must be observed or allotted.');
                    }

                    $contactFamilyId = ! empty($row['contact_family_id']) ? (int) $row['contact_family_id'] : null;
                    $activityTypeId = ! empty($row['activity_type_id']) ? (int) $row['activity_type_id'] : null;
                    $activityTypesInScope = ActivityTypeDuration::filterActivityTypesInScope(
                        $scopedActivityTypes,
                        $contactFamilyId,
                        $activityTypeId,
                        $selectedProgramIdSet->all()
                    );

                    if ($timeBasis === 'allotted') {
                        if (! ActivityTypeDuration::selectionSupportsAllottedTime(
                            $contactFamilyId,
                            $activityTypeId,
                            $activityTypesInScope,
                            ! empty($row['sub_activity_id']) ? (int) $row['sub_activity_id'] : null
                        )) {
                            $validator->errors()->add(
                                "deliverables.{$deliverableKey}.time_basis",
                                'The selected classification has no allotted time.'
                            );
                        } else {
                            $requestedUnit = $row['allotted_time_unit'] ?? null;
                            $normalizedUnit = ActivityTypeDuration::normalizeAllottedTimeUnit(
                                $contactFamilyId,
                                $activityTypeId,
                                $activityTypesInScope,
                                $requestedUnit,
                                ! empty($row['sub_activity_id']) ? (int) $row['sub_activity_id'] : null
                            );

                            if (! $normalizedUnit) {
                                $units = ActivityTypeDuration::resolveAllottedUnitsForSelection(
                                    $contactFamilyId,
                                    $activityTypeId,
                                    $activityTypesInScope,
                                    ! empty($row['sub_activity_id']) ? (int) $row['sub_activity_id'] : null
                                );

                                if ($units['is_mixed'] && ! $requestedUnit) {
                                    $validator->errors()->add(
                                        "deliverables.{$deliverableKey}.allotted_time_unit",
                                        'Select days or hours for this deliverable target.'
                                    );
                                } else {
                                    $validator->errors()->add(
                                        "deliverables.{$deliverableKey}.allotted_time_unit",
                                        'Target unit must match the selected activity type duration.'
                                    );
                                }
                            }
                        }
                    }
                }

                if (! $contributionBasis) {
                    $validator->errors()->add("deliverables.{$deliverableKey}.contribution_basis", 'Deliverable contribution basis is required.');
                }

                if ($contributionBasis === 'contact' && $groupingMode) {
                    $validator->errors()->add("deliverables.{$deliverableKey}.user_grouping_mode", 'Contact-based deliverables cannot define a user grouping mode.');
                }

                if ($contributionBasis === 'user' && ! $groupingMode) {
                    $validator->errors()->add("deliverables.{$deliverableKey}.user_grouping_mode", 'User-based deliverables must choose joint or individual grouping.');
                }

                if ($groupingMode === 'individual' && $deliverableTeamIds->isNotEmpty()) {
                    $validator->errors()->add("deliverables.{$deliverableKey}.team_ids", 'Individual deliverables cannot link teams directly. Assign users instead.');
                }

                if (($row['include_additional_time'] ?? false) && $metricType !== 'time') {
                    $validator->errors()->add("deliverables.{$deliverableKey}.include_additional_time", 'Only time deliverables can include prep and follow up time.');
                }

                if (($row['include_additional_time'] ?? false) && ($timeBasis ?? 'observed') === 'allotted') {
                    $validator->errors()->add("deliverables.{$deliverableKey}.include_additional_time", 'Allotted time deliverables cannot include prep and follow up time.');
                }

                if (($row['include_additional_time'] ?? false) && $contactFamily && ! $contactFamily->track_additional_time) {
                    $validator->errors()->add("deliverables.{$deliverableKey}.include_additional_time", 'The selected activity family does not track prep and follow up time.');
                }

                if ($deliverableUserIds->isNotEmpty()) {
                    if (User::query()->whereKey($deliverableUserIds)->where('active', false)->exists()) {
                        $validator->errors()->add("deliverables.{$deliverableKey}.user_ids", 'Inactive users cannot be assigned to deliverables.');
                    }

                    $invalidDeliverableUserIds = User::query()
                        ->whereKey($deliverableUserIds)
                        ->with('programs:id')
                        ->get()
                        ->filter(function (User $user) use ($matchesSelectedPrograms, $agreementMemberUserIdsViaTeam) {
                            if ($agreementMemberUserIdsViaTeam->contains((int) $user->id)) {
                                return false;
                            }

                            return ! $matchesSelectedPrograms(
                                $user->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                                $user->program_scope_mode,
                                User::class
                            );
                        })
                        ->pluck('id');

                    if ($invalidDeliverableUserIds->isNotEmpty()) {
                        $validator->errors()->add("deliverables.{$deliverableKey}.user_ids", 'Deliverable users must match one of the selected programs.');
                    }
                }

                if ($deliverableTeamIds->isNotEmpty()) {
                    $invalidDeliverableTeamIds = Team::query()
                        ->whereKey($deliverableTeamIds)
                        ->with('programs:id')
                        ->get()
                        ->filter(fn (Team $team) => ! $matchesSelectedPrograms(
                            $team->programs->pluck('id')->map(fn ($id) => (int) $id)->values(),
                            $team->program_scope_mode,
                            Team::class
                        ))
                        ->pluck('id');

                    if ($invalidDeliverableTeamIds->isNotEmpty()) {
                        $validator->errors()->add("deliverables.{$deliverableKey}.team_ids", 'Deliverable teams must match one of the selected programs.');
                    }
                }

                if ($existingDeliverable && $deliverableScopeHasHistory) {
                    if ($deliverableClassificationChanged) {
                        $validator->errors()->add(
                            "deliverables.{$deliverableKey}",
                            'Deliverable classification cannot change in place after activity history exists. Create a new deliverable instead.'
                        );
                    }

                    if ($this->deliverableSemanticFieldsChanged($existingDeliverable, $row)) {
                        $validator->errors()->add(
                            "deliverables.{$deliverableKey}",
                            'Deliverable counting rules cannot change in place after activity history exists. Create a new deliverable instead.'
                        );
                    }
                }
            }

            if (! $validator->errors()->has('certification_candidates') && ! $validator->errors()->has('certification_candidates.*')) {
                app(CertificationAssignmentSyncService::class)->validateRows(
                    $validator,
                    $actor,
                    $existingAgreement instanceof Agreement ? $existingAgreement : null,
                    is_array($this->input('certification_candidates')) ? $this->input('certification_candidates') : [],
                    $programScopeMode,
                    array_values($selectedProgramIdSet->all()),
                    array_values($effectiveUserIds->all()),
                );
            }
        });
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function deliverableClassificationChanged(AgreementDeliverable $deliverable, array $row): bool
    {
        return (int) ($deliverable->contact_family_id ?? 0) !== (int) ($row['contact_family_id'] ?? 0)
            || (int) ($deliverable->activity_type_id ?? 0) !== (int) ($row['activity_type_id'] ?? 0)
            || (int) ($deliverable->sub_activity_id ?? 0) !== (int) ($row['sub_activity_id'] ?? 0)
            || (int) ($deliverable->program_id ?? 0) !== (int) ($row['program_id'] ?? 0);
    }

    /**
     * @param  Collection<int, AgreementActivityHistory>  $histories
     */
    private function deliverableScopeHasHistory(Collection $histories, AgreementDeliverable $deliverable): bool
    {
        return DeliverableHistoryScope::hasMatchingHistory($histories, $deliverable);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function deliverableSemanticFieldsChanged(AgreementDeliverable $deliverable, array $row): bool
    {
        $existingMetric = $this->nullableString($deliverable->metric_type);
        $rowMetric = $this->nullableString($row['metric_type'] ?? null);
        $existingTimeBasis = $existingMetric === 'time' ? ($this->nullableString($deliverable->time_basis) ?? 'observed') : null;
        $rowTimeBasis = $rowMetric === 'time' ? ($this->nullableString($row['time_basis'] ?? null) ?? 'observed') : null;
        $existingUnit = $existingTimeBasis === 'allotted' ? $this->nullableString($deliverable->allotted_time_unit) : null;
        $rowUnit = $rowTimeBasis === 'allotted' ? $this->nullableString($row['allotted_time_unit'] ?? null) : null;
        $existingBasis = $this->nullableString($deliverable->contribution_basis);
        $rowBasis = $this->nullableString($row['contribution_basis'] ?? null);
        $existingGrouping = $existingBasis === 'user' ? $this->nullableString($deliverable->user_grouping_mode) : null;
        $rowGrouping = $rowBasis === 'user' ? $this->nullableString($row['user_grouping_mode'] ?? null) : null;

        return $existingMetric !== $rowMetric
            || $existingTimeBasis !== $rowTimeBasis
            || $existingUnit !== $rowUnit
            || $existingBasis !== $rowBasis
            || $existingGrouping !== $rowGrouping
            || (bool) $deliverable->include_additional_time !== filter_var($row['include_additional_time'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
