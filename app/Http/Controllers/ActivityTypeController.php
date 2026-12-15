<?php

namespace App\Http\Controllers;

use App\Enums\ProgramScopeMode;
use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\AgreementDeliverable;
use App\Models\CertificateRequirement;
use App\Models\ContactFamily;
use App\Models\LoggingField;
use App\Models\Program;
use App\Models\Project;
use App\Support\Authorization\ScopeSync;
use App\Support\ProjectProgramScope;
use App\Support\TablePagination;
use App\Support\TextSort;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

class ActivityTypeController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', ActivityType::class);
        $query = ActivityType::query()
            ->visibleTo($this->actor())
            ->with(['contactFamily', 'programs.projects']);

        // Search
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereLike('activity_types.name', "%{$search}%")
                    ->orWhereHas('contactFamily', function ($familyQuery) use ($search) {
                        $familyQuery->whereLike('name', "%{$search}%");
                    });
            });
        }

        // Filters
        if ($request->filled('contact_family_id')) {
            $query->where('activity_types.contact_family_id', $request->integer('contact_family_id'));
        }

        if ($request->filled('active')) {
            $query->where('activity_types.active', $request->input('active') === '1');
        }

        if ($request->filled('project_id')) {
            $projectId = (int) $request->input('project_id');
            $query->where(function ($q) use ($projectId) {
                $q->whereHas('programs.projects', fn ($relation) => $relation->where('projects.id', $projectId))
                    ->orWhere('activity_types.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        if ($request->filled('program_id')) {
            $programId = (int) $request->input('program_id');
            $query->where(function ($q) use ($programId) {
                $q->whereHas('programs', fn ($relation) => $relation->where('programs.id', $programId))
                    ->orWhere('activity_types.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        // Sorting
        $sort = $request->input('sort', 'name');
        $direction = $request->input('direction', 'asc') === 'desc' ? 'desc' : 'asc';

        $this->applyActivityTypeIndexSort($query, $sort, $direction);

        $activityTypes = $query->paginate(TablePagination::perPage($request))->withQueryString();

        if ($request->header('HX-Request') === 'true' && $request->input('partial') !== 'filters') {
            return view('admin.activity-types.partials.table', compact('activityTypes', 'sort', 'direction'));
        }

        $contactFamilies = ContactFamily::query()->orderBy('sort_order', 'asc')
            ->orderBy(TextSort::lower('name'), 'asc')
            ->get(['id', 'name']);
        $filterProjects = Project::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);
        $filterPrograms = Program::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);

        if ($request->header('HX-Request') === 'true' && $request->input('partial') === 'filters') {
            return view('admin.activity-types.partials.filters', compact(
                'contactFamilies',
                'sort',
                'direction',
                'filterProjects',
                'filterPrograms',
            ));
        }

        return view('admin.activity-types.index', compact(
            'activityTypes',
            'contactFamilies',
            'sort',
            'direction',
            'filterProjects',
            'filterPrograms',
        ));
    }

    /**
     * @param  Builder<ActivityType>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applyActivityTypeIndexSort(Builder $query, string $sort, string $direction): void
    {
        switch ($sort) {
            case 'contact_family':
                $query->join('contact_families', 'activity_types.contact_family_id', '=', 'contact_families.id')
                    ->select('activity_types.*')
                    ->orderBy(TextSort::lower('contact_families.name'), $direction)
                    ->orderBy('contact_families.sort_order', $direction)
                    ->orderBy(TextSort::lower('activity_types.name'), $direction);
                break;

            case 'duration_days':
                $query->orderBy('activity_types.duration_days', $direction)
                    ->orderBy(TextSort::lower('activity_types.name'));
                break;

            case 'duration_hours':
                $query->orderBy('activity_types.duration_hours', $direction)
                    ->orderBy(TextSort::lower('activity_types.name'));
                break;

            case 'active':
                $query->orderBy('activity_types.active', $direction)
                    ->orderBy(TextSort::lower('activity_types.name'));
                break;

            case 'projects':
                $query->orderByRaw($this->minActivityTypeProjectNameSql().($direction === 'desc' ? ' DESC' : ' ASC'))
                    ->orderBy(TextSort::lower('activity_types.name'));
                break;

            case 'programs':
                $query->orderByRaw($this->minActivityTypeProgramNameSql().($direction === 'desc' ? ' DESC' : ' ASC'))
                    ->orderBy(TextSort::lower('activity_types.name'));
                break;

            case 'name':
            default:
                $query->orderBy(TextSort::lower('activity_types.name'), $direction);
                break;
        }
    }

    /**
     * @return literal-string
     */
    private function minActivityTypeProjectNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM projects p
            INNER JOIN program_project pp ON pp.project_id = p.id
            INNER JOIN activity_type_program atp ON atp.program_id = pp.program_id AND atp.activity_type_id = activity_types.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minActivityTypeProgramNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM programs p
            INNER JOIN activity_type_program atp ON atp.program_id = p.id AND atp.activity_type_id = activity_types.id
        ), '')";
    }

    public function create(): View
    {
        $this->authorize('create', ActivityType::class);
        $contactFamilies = ContactFamily::query()->orderBy('sort_order', 'asc')->orderBy(TextSort::lower('name'), 'asc')->get();
        $activityTypeLoggingFields = LoggingField::active()
            ->ordered()
            ->where('available_in_activities', true)
            ->with('programs')
            ->get();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor());

        return view('admin.activity-types.create', compact('contactFamilies', 'activityTypeLoggingFields', 'projects'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ActivityType::class);
        $validator = Validator::make($request->all(), $this->activityTypeValidationRules());

        $this->addActivityTypeValidatorAfter($validator, $request);

        $validated = $validator->validate();

        $exists = ActivityType::query()->where('contact_family_id', $validated['contact_family_id'])
            ->where('name', $validated['name'])
            ->exists();

        if ($exists) {
            return back()
                ->withInput()
                ->withErrors([
                    'name' => 'An activity type with this name already exists in the selected activity family.',
                ]);
        }

        $validated['active'] = $request->boolean('active');
        $validated['sort_order'] = $validated['sort_order'] ?? 0;
        $validated = $this->normalizeValidatedDuration($validated);
        $validated['program_scope_mode'] = ProjectProgramScope::normalizeMode($validated['program_scope_mode'] ?? null, ActivityType::class)->value;

        $activityType = ActivityType::create($validated);
        ScopeSync::applyTo(
            $this->actor(),
            $activityType,
            ProgramScopeMode::from($validated['program_scope_mode']),
            $validated['program_ids'] ?? [],
        );

        $syncData = [];
        foreach (array_values(array_unique($validated['activity_type_logging_field_ids'] ?? [])) as $index => $fieldId) {
            $syncData[$fieldId] = [
                'is_required' => in_array($fieldId, $validated['required_activity_type_logging_field_ids'] ?? []),
                'sort_order' => $index + 1,
            ];
        }
        $activityType->activityTypeLoggingFields()->sync($syncData);

        return redirect()
            ->route('activity-types.index')
            ->with('success', 'Activity type created');
    }

    public function edit(ActivityType $activityType): View
    {
        $this->authorize('update', $activityType);
        $contactFamilies = ContactFamily::query()->orderBy('sort_order', 'asc')->orderBy(TextSort::lower('name'), 'asc')->get();
        $activityTypeLoggingFields = LoggingField::active()
            ->ordered()
            ->where('available_in_activities', true)
            ->with('programs')
            ->get();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor(), $activityType);
        $activityType->load(['activityTypeLoggingFields', 'programs.projects']);

        return view('admin.activity-types.edit', compact('activityType', 'contactFamilies', 'activityTypeLoggingFields', 'projects'));
    }

    public function update(Request $request, ActivityType $activityType): RedirectResponse
    {
        $this->authorize('update', $activityType);
        $validator = Validator::make($request->all(), $this->activityTypeValidationRules());

        $this->addActivityTypeValidatorAfter($validator, $request);

        $validated = $validator->validate();

        $exists = ActivityType::query()->where('contact_family_id', $validated['contact_family_id'])
            ->where('name', $validated['name'])
            ->where('id', '!=', $activityType->id)
            ->exists();

        if ($exists) {
            return back()
                ->withInput()
                ->withErrors([
                    'name' => 'An activity type with this name already exists in the selected activity family.',
                ]);
        }

        $validated['active'] = $request->boolean('active');
        $validated['sort_order'] = $validated['sort_order'] ?? 0;
        $validated = $this->normalizeValidatedDuration($validated);
        $validated['program_scope_mode'] = ProjectProgramScope::normalizeMode($validated['program_scope_mode'] ?? null, ActivityType::class)->value;

        unset($validated['program_scope_mode'], $validated['project_ids'], $validated['program_ids']);
        $activityType->update($validated);
        ScopeSync::applyTo(
            $this->actor(),
            $activityType,
            ProgramScopeMode::from(ProjectProgramScope::normalizeMode($request->input('program_scope_mode'), ActivityType::class)->value),
            $request->input('program_ids', []),
        );

        $syncData = [];
        foreach (array_values(array_unique($validated['activity_type_logging_field_ids'] ?? [])) as $index => $fieldId) {
            $syncData[$fieldId] = [
                'is_required' => in_array($fieldId, $validated['required_activity_type_logging_field_ids'] ?? []),
                'sort_order' => $index + 1,
            ];
        }
        $activityType->activityTypeLoggingFields()->sync($syncData);

        return $this->redirectAfterSave($activityType, 'Activity type updated');
    }

    public function destroy(ActivityType $activityType): RedirectResponse
    {
        $this->authorize('delete', $activityType);
        $isUsedInActivities = Activity::query()
            ->where('activity_type_id', $activityType->getKey())
            ->exists();

        if ($isUsedInActivities || AgreementDeliverable::query()->where('activity_type_id', $activityType->id)->exists() || CertificateRequirement::query()->where('activity_type_id', $activityType->id)->exists() || $activityType->subActivities()->exists()) {
            return redirect()
                ->route('activity-types.index')
                ->with('error', 'Cannot delete activity type that is used in activities, agreement deliverables or certificate requirements, or has sub-activities.');
        }

        ActivityType::query()->whereKey($activityType->getKey())->delete();

        return redirect()
            ->route('activity-types.index')
            ->with('success', 'Activity type deleted');
    }

    public function getByFamily(Request $request): Response
    {
        $this->authorize('create', Activity::class);
        $contactFamilyId = $request->input('contact_family_id');
        $selectedActivityTypeId = (int) $request->input('activity_type_id');
        /** @var list<mixed> $agreementIdsInput */
        $agreementIdsInput = $request->input('agreement_ids', []);
        $agreementIds = collect($agreementIdsInput)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if (! $contactFamilyId) {
            return response('<option value="">Select activity type…</option>');
        }

        $query = ActivityType::query()->where('contact_family_id', $contactFamilyId)
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy(TextSort::lower('name'));

        if ($agreementIds->isNotEmpty()) {
            $deliverables = AgreementDeliverable::query()
                ->with('activityType:id,contact_family_id')
                ->whereIn('agreement_id', $agreementIds)
                ->where(function ($query) use ($contactFamilyId) {
                    $query
                        ->where('contact_family_id', $contactFamilyId)
                        ->orWhereHas('activityType', function ($activityTypeQuery) use ($contactFamilyId) {
                            $activityTypeQuery->where('contact_family_id', $contactFamilyId);
                        });
                })
                ->get();

            $hasFamilyLevelDeliverable = $deliverables->contains(function ($deliverable) use ($contactFamilyId) {
                return (int) $deliverable->contact_family_id === (int) $contactFamilyId
                    && ! $deliverable->activity_type_id;
            });

            if (! $hasFamilyLevelDeliverable) {
                $allowedActivityTypeIds = $deliverables
                    ->pluck('activity_type_id')
                    ->filter()
                    ->unique()
                    ->values();

                $query->whereIn('id', $allowedActivityTypeIds->all());
            }
        }

        $activityTypes = $query->get();

        $html = '<option value="">Select activity type…</option>';
        foreach ($activityTypes as $type) {
            $selected = $selectedActivityTypeId === (int) $type->id ? ' selected' : '';
            $durationHours = (float) $type->duration_hours > 0 ? $type->duration_hours : '';
            $durationDays = (float) $type->duration_days > 0 ? $type->duration_days : '';
            $html .= '<option value="'.$type->id.'"'
                .' data-duration-hours="'.e((string) $durationHours).'"'
                .' data-duration-days="'.e((string) $durationDays).'"'
                .' data-helper-text="'.e((string) ($type->helper_text ?? '')).'"'
                .$selected.'>'.e($type->name).'</option>';
        }

        return response($html);
    }

    /**
     * @return array<string, mixed>
     */
    private function activityTypeValidationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'helper_text' => ['nullable', 'string', 'max:1000'],
            'contact_family_id' => ['required', 'exists:contact_families,id'],
            'active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'duration_unit' => ['required', 'in:none,days,hours'],
            'duration_value' => ['nullable', 'numeric', 'min:0', 'multiple_of:0.5', 'required_if:duration_unit,days,hours'],
            'activity_type_logging_field_ids' => ['nullable', 'array'],
            'activity_type_logging_field_ids.*' => ['exists:logging_fields,id'],
            'required_activity_type_logging_field_ids' => ['nullable', 'array'],
            'required_activity_type_logging_field_ids.*' => ['exists:logging_fields,id'],
            'program_scope_mode' => ['required', 'in:all,specific,none'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
        ];
    }

    private function addActivityTypeValidatorAfter(\Illuminate\Validation\Validator $validator, Request $request): void
    {
        $validator->after(function ($validator) use ($request) {
            $mode = $request->input('program_scope_mode', ProgramScopeMode::All->value);
            $projectIds = ProjectProgramScope::normalizeIds($request->input('project_ids', []));
            $programIds = ProjectProgramScope::normalizeIds($request->input('program_ids', []));

            ProjectProgramScope::validateModeSelection($validator, $mode, ActivityType::class, $projectIds, $programIds);
            $submittedMode = ProgramScopeMode::tryFrom((string) $mode) ?? ProgramScopeMode::Specific;
            $existing = $request->route('activity_type');
            ScopeSync::validateSubmittedMode(
                $validator,
                $this->actor(),
                $existing instanceof ActivityType ? $existing->program_scope_mode : ProgramScopeMode::None,
                $submittedMode,
            );
            ScopeSync::validateSubmittedProgramsAreInAdminScope(
                $validator,
                $this->actor(),
                $programIds,
                $existing instanceof ActivityType ? $existing->programs()->pluck('programs.id')->all() : [],
            );

            ProjectProgramScope::validateLoggingFieldsFitScope(
                $validator,
                $this->actor(),
                $existing instanceof ActivityType ? $existing : new ActivityType,
                $mode,
                $programIds,
                ProjectProgramScope::normalizeIds($request->input('activity_type_logging_field_ids', [])),
                'activity_type_logging_field_ids',
            );

            if ($request->input('duration_unit') === 'none' && (float) $request->input('duration_value', 0) > 0) {
                $validator->errors()->add('duration_value', 'Clear the duration value when None is selected.');
            }
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalizeValidatedDuration(array $validated): array
    {
        $unit = $validated['duration_unit'] ?? 'none';
        $value = round((float) ($validated['duration_value'] ?? 0), 1);

        $validated['duration_days'] = $unit === 'days' ? $value : 0;
        $validated['duration_hours'] = $unit === 'hours' ? $value : 0;

        unset($validated['duration_unit'], $validated['duration_value']);

        return $validated;
    }
}
