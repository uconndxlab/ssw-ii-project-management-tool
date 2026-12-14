<?php

namespace App\Http\Controllers;

use App\Enums\ProgramScopeMode;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LoggingFieldController extends Controller
{
    private const OPTION_FIELD_TYPES = [
        LoggingField::FIELD_TYPE_SELECT,
        LoggingField::FIELD_TYPE_MULTISELECT,
    ];

    /**
     * Display a listing of logging fields.
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', LoggingField::class);

        $query = LoggingField::query()
            ->visibleTo($this->actor())
            ->with([
                'programs.projects:id,name',
                'agreements.programs.projects',
                'contactFamilies.programs.projects',
                'activityTypes.programs.projects',
                'subActivities.programs.projects',
            ]);

        // Search filter
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                    ->orWhereLike('slug', "%{$search}%")
                    ->orWhereLike('help_text', "%{$search}%");
            });
        }

        // Active/inactive filter
        if ($request->filled('status')) {
            if ($request->status === 'active') {
                $query->where('is_active', true);
            } elseif ($request->status === 'inactive') {
                $query->where('is_active', false);
            }
        }

        // Field type filter
        if ($request->filled('field_type')) {
            $query->where('field_type', $request->field_type);
        }

        // Availability filter
        if ($request->filled('availability') && array_key_exists($request->availability, LoggingField::availabilityOptions())) {
            $query->where($request->availability, true);
        }

        if ($request->filled('project_id')) {
            $projectId = (int) $request->input('project_id');
            $query->where(function ($q) use ($projectId) {
                $q->whereHas('programs.projects', fn ($relation) => $relation->where('projects.id', $projectId))
                    ->orWhere('logging_fields.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        if ($request->filled('program_id')) {
            $programId = (int) $request->input('program_id');
            $query->where(function ($q) use ($programId) {
                $q->whereHas('programs', fn ($relation) => $relation->where('programs.id', $programId))
                    ->orWhere('logging_fields.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        if ($request->filled('contact_family_id')) {
            $query->whereHas('contactFamilies', fn ($relation) => $relation->where('contact_families.id', $request->integer('contact_family_id')));
        }

        $sort = $request->input('sort', 'sort_order');
        $direction = $request->input('direction', 'asc') === 'desc' ? 'desc' : 'asc';

        $this->applyLoggingFieldIndexSort($query, $sort, $direction);

        $loggingFields = $query->paginate(TablePagination::perPage($request))->withQueryString();

        $filterProjects = Project::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);
        $filterPrograms = Program::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);
        $filterContactFamilies = ContactFamily::query()->orderBy('sort_order')->orderBy(TextSort::lower('name'))->get(['id', 'name']);

        if ($request->header('HX-Request')) {
            return view('logging-fields.partials.table', compact('loggingFields', 'sort', 'direction'));
        }

        return view('logging-fields.index', compact(
            'loggingFields',
            'sort',
            'direction',
            'filterProjects',
            'filterPrograms',
            'filterContactFamilies',
        ));
    }

    /**
     * Names that differ only in case or punctuation ("Reason for delay:" vs "Reason for delay") share a slug,
     * which is unique in the database, so check it here instead of letting the insert fail.
     */
    private function validateSlugIsFree(\Illuminate\Validation\Validator $validator, mixed $name, ?int $ignoreId = null): void
    {
        if ($validator->errors()->has('name') || ! is_string($name)) {
            return;
        }

        $existingName = LoggingField::query()
            ->where('slug', Str::slug($name))
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->value('name');

        if ($existingName !== null) {
            $validator->errors()->add('name', "This name is too close to the existing logging field “{$existingName}”. Use a different name.");
        }
    }

    /**
     * @param  Builder<LoggingField>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applyLoggingFieldIndexSort(Builder $query, string $sort, string $direction): void
    {
        match ($sort) {
            'name' => $query->orderBy(TextSort::lower('logging_fields.name'), $direction),
            'field_type' => $query->orderBy('logging_fields.field_type', $direction)->orderBy(TextSort::lower('logging_fields.name')),
            'availability' => $query->orderBy('logging_fields.available_in_agreements', $direction)
                ->orderBy('logging_fields.available_in_contact_families', $direction)
                ->orderBy('logging_fields.available_in_activities', $direction)
                ->orderBy('logging_fields.available_in_sub_activities', $direction)
                ->orderBy(TextSort::lower('logging_fields.name')),
            'is_active' => $query->orderBy('logging_fields.is_active', $direction)->orderBy(TextSort::lower('logging_fields.name')),
            'sort_order' => $query->orderBy('logging_fields.sort_order', $direction)->orderBy(TextSort::lower('logging_fields.name')),
            'projects' => $query->orderByRaw($this->minLoggingFieldProjectNameSql().($direction === 'desc' ? ' DESC' : ' ASC'))->orderBy(TextSort::lower('logging_fields.name')),
            'programs' => $query->orderByRaw($this->minLoggingFieldProgramNameSql().($direction === 'desc' ? ' DESC' : ' ASC'))->orderBy(TextSort::lower('logging_fields.name')),
            default => $query->orderBy('logging_fields.sort_order', $direction)->orderBy(TextSort::lower('logging_fields.name')),
        };
    }

    /**
     * @return literal-string
     */
    private function minLoggingFieldProjectNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM projects p
            INNER JOIN program_project pp ON pp.project_id = p.id
            INNER JOIN logging_field_program lfp ON lfp.program_id = pp.program_id AND lfp.logging_field_id = logging_fields.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minLoggingFieldProgramNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM programs p
            INNER JOIN logging_field_program lfp ON lfp.program_id = p.id AND lfp.logging_field_id = logging_fields.id
        ), '')";
    }

    /**
     * Show the form for creating a new logging field.
     */
    public function create(): View
    {
        $this->authorize('create', LoggingField::class);
        $fieldTypes = LoggingField::fieldTypes();
        $availabilityOptions = LoggingField::availabilityOptions();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor());

        return view('logging-fields.create', compact('fieldTypes', 'availabilityOptions', 'projects'));
    }

    /**
     * Store a newly created logging field.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', LoggingField::class);
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:logging_fields,name',
            'field_type' => ['required', Rule::in(array_keys(LoggingField::fieldTypes()))],
            'help_text' => 'nullable|string|max:1000',
            'options_json' => 'nullable|string',
            'option_rows' => 'nullable|array',
            'option_rows.*.id' => 'nullable|string|max:100',
            'option_rows.*.label' => 'nullable|string|max:255',
            'option_rows.*._delete' => 'nullable|boolean',
            'is_active' => 'boolean',
            'sort_order' => 'nullable|integer|min:0',
            'is_full_width' => 'boolean',
            'available_in_agreements' => 'boolean',
            'available_in_contact_families' => 'boolean',
            'available_in_activities' => 'boolean',
            'available_in_sub_activities' => 'boolean',
            'program_scope_mode' => ['required', 'in:all,specific,none'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
        ]);

        $validator->after(function ($validator) use ($request) {
            $this->validateSlugIsFree($validator, $request->input('name'));
            ProjectProgramScope::validateModeSelection(
                $validator,
                $request->input('program_scope_mode', ProgramScopeMode::All->value),
                LoggingField::class,
                ProjectProgramScope::normalizeIds($request->input('project_ids', [])),
                ProjectProgramScope::normalizeIds($request->input('program_ids', []))
            );
            $submittedMode = ProgramScopeMode::tryFrom((string) $request->input('program_scope_mode', ProgramScopeMode::All->value))
                ?? ProgramScopeMode::Specific;
            $existing = $request->route('logging_field');
            ScopeSync::validateSubmittedMode(
                $validator,
                $this->actor(),
                $existing instanceof LoggingField ? $existing->program_scope_mode : ProgramScopeMode::None,
                $submittedMode,
            );
            ScopeSync::validateSubmittedProgramsAreInAdminScope(
                $validator,
                $this->actor(),
                ProjectProgramScope::normalizeIds($request->input('program_ids', [])),
                $existing instanceof LoggingField ? $existing->programs()->pluck('programs.id')->all() : [],
            );

            $fieldType = (string) $request->input('field_type');

            if (! in_array($fieldType, self::OPTION_FIELD_TYPES, true)) {
                return;
            }

            $options = $this->normalizedOptionsFromRequest($request->input('option_rows', []), $request->input('options_json'));

            if ($options === null) {
                $validator->errors()->add('option_rows', 'Options could not be parsed.');

                return;
            }

            if ($options === []) {
                $validator->errors()->add('option_rows', 'Add at least one option.');

                return;
            }

            $labels = collect($options)->pluck('label');

            if ($labels->count() !== $labels->unique(fn ($label) => Str::lower($label))->count()) {
                $validator->errors()->add('option_rows', 'Option labels must be unique.');
            }
        });

        $validated = $validator->validate();

        $validated['options_json'] = $this->optionPayloadForFieldType(
            $validated['field_type'],
            $request->input('option_rows', []),
            $request->input('options_json')
        );

        $validated['is_active'] = $request->boolean('is_active', true);
        $validated['is_full_width'] = $request->boolean('is_full_width');
        $validated['available_in_agreements'] = $request->boolean('available_in_agreements');
        $validated['available_in_contact_families'] = $request->boolean('available_in_contact_families');
        $validated['available_in_activities'] = $request->boolean('available_in_activities');
        $validated['available_in_sub_activities'] = $request->boolean('available_in_sub_activities');
        $validated['program_scope_mode'] = ProjectProgramScope::normalizeMode($validated['program_scope_mode'] ?? null, LoggingField::class)->value;

        $loggingField = LoggingField::create($validated);
        ScopeSync::applyTo(
            $this->actor(),
            $loggingField,
            ProgramScopeMode::from($validated['program_scope_mode']),
            $validated['program_ids'] ?? [],
        );

        return redirect()->route('logging-fields.index')
            ->with('success', 'Logging field created');
    }

    /**
     * Display the specified logging field.
     */
    public function show(LoggingField $loggingField): View
    {
        $this->authorize('view', $loggingField);
        $attachmentGroups = $this->attachmentGroups($loggingField);

        return view('logging-fields.show', compact('loggingField', 'attachmentGroups'));
    }

    /**
     * Show the form for editing the specified logging field.
     */
    public function edit(LoggingField $loggingField): View
    {
        $this->authorize('update', $loggingField);
        $fieldTypes = LoggingField::fieldTypes();
        $availabilityOptions = LoggingField::availabilityOptions();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor(), $loggingField);
        $loggingField->load(['programs.projects']);

        $attachmentGroups = $this->attachmentGroups($loggingField);

        return view('logging-fields.edit', compact('loggingField', 'fieldTypes', 'availabilityOptions', 'projects', 'attachmentGroups'));
    }

    /**
     * Update the specified logging field.
     */
    public function update(Request $request, LoggingField $loggingField): RedirectResponse
    {
        $this->authorize('update', $loggingField);
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255|unique:logging_fields,name,'.$loggingField->id,
            'field_type' => ['required', Rule::in(array_keys(LoggingField::fieldTypes()))],
            'help_text' => 'nullable|string|max:1000',
            'options_json' => 'nullable|string',
            'option_rows' => 'nullable|array',
            'option_rows.*.id' => 'nullable|string|max:100',
            'option_rows.*.label' => 'nullable|string|max:255',
            'option_rows.*._delete' => 'nullable|boolean',
            'is_active' => 'boolean',
            'sort_order' => 'nullable|integer|min:0',
            'is_full_width' => 'boolean',
            'available_in_agreements' => 'boolean',
            'available_in_contact_families' => 'boolean',
            'available_in_activities' => 'boolean',
            'available_in_sub_activities' => 'boolean',
            'program_scope_mode' => ['required', 'in:all,specific,none'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
        ]);

        $validator->after(function ($validator) use ($request, $loggingField) {
            $this->validateSlugIsFree($validator, $request->input('name'), $loggingField->id);
            ProjectProgramScope::validateModeSelection(
                $validator,
                $request->input('program_scope_mode', ProgramScopeMode::All->value),
                LoggingField::class,
                ProjectProgramScope::normalizeIds($request->input('project_ids', [])),
                ProjectProgramScope::normalizeIds($request->input('program_ids', []))
            );
            $submittedMode = ProgramScopeMode::tryFrom((string) $request->input('program_scope_mode', ProgramScopeMode::All->value))
                ?? ProgramScopeMode::Specific;
            $existing = $request->route('logging_field');
            ScopeSync::validateSubmittedMode(
                $validator,
                $this->actor(),
                $existing instanceof LoggingField ? $existing->program_scope_mode : ProgramScopeMode::None,
                $submittedMode,
            );
            ScopeSync::validateSubmittedProgramsAreInAdminScope(
                $validator,
                $this->actor(),
                ProjectProgramScope::normalizeIds($request->input('program_ids', [])),
                $existing instanceof LoggingField ? $existing->programs()->pluck('programs.id')->all() : [],
            );

            $fieldType = (string) $request->input('field_type');

            if (! in_array($fieldType, self::OPTION_FIELD_TYPES, true)) {
                return;
            }

            $options = $this->normalizedOptionsFromRequest($request->input('option_rows', []), $request->input('options_json'));

            if ($options === null) {
                $validator->errors()->add('option_rows', 'Options could not be parsed.');

                return;
            }

            if ($options === []) {
                $validator->errors()->add('option_rows', 'Add at least one option.');

                return;
            }

            $labels = collect($options)->pluck('label');

            if ($labels->count() !== $labels->unique(fn ($label) => Str::lower($label))->count()) {
                $validator->errors()->add('option_rows', 'Option labels must be unique.');
            }
        });

        $validated = $validator->validate();

        $validated['options_json'] = $this->optionPayloadForFieldType(
            $validated['field_type'],
            $request->input('option_rows', []),
            $request->input('options_json')
        );

        $validated['is_active'] = $request->boolean('is_active');
        $validated['is_full_width'] = $request->boolean('is_full_width');
        $validated['available_in_agreements'] = $request->boolean('available_in_agreements');
        $validated['available_in_contact_families'] = $request->boolean('available_in_contact_families');
        $validated['available_in_activities'] = $request->boolean('available_in_activities');
        $validated['available_in_sub_activities'] = $request->boolean('available_in_sub_activities');
        $validated['program_scope_mode'] = ProjectProgramScope::normalizeMode($validated['program_scope_mode'] ?? null, LoggingField::class)->value;

        // Regenerate slug if name changed
        if ($validated['name'] !== $loggingField->name) {
            $validated['slug'] = Str::slug($validated['name']);
        }

        unset($validated['program_scope_mode'], $validated['project_ids'], $validated['program_ids']);
        DB::transaction(function () use ($loggingField, $validated, $request) {
            $relations = [
                'available_in_agreements' => 'agreements',
                'available_in_contact_families' => 'contactFamilies',
                'available_in_activities' => 'activityTypes',
                'available_in_sub_activities' => 'subActivities',
            ];
            // Only records the scope change itself excludes are removed; records that already didn't fit are left alone.
            $loggingField->load(['programs', 'agreements.programs', 'contactFamilies.programs', 'activityTypes.programs', 'subActivities.programs']);
            $fittedBefore = array_map(
                fn (string $relation) => $loggingField->{$relation}
                    ->filter(fn ($record) => ProjectProgramScope::loggingFieldFitsRecord($loggingField, $record)),
                $relations,
            );

            $loggingField->update($validated);
            ScopeSync::applyTo(
                $this->actor(),
                $loggingField,
                ProgramScopeMode::from(ProjectProgramScope::normalizeMode($request->input('program_scope_mode'), LoggingField::class)->value),
                $request->input('program_ids', []),
            );

            $loggingField->load('programs');
            foreach ($relations as $availability => $relation) {
                if (! $loggingField->is_active || ! $loggingField->{$availability}) {
                    $loggingField->{$relation}()->detach();
                } else {
                    $loggingField->{$relation}()->detach($fittedBefore[$availability]
                        ->reject(fn ($record) => ProjectProgramScope::loggingFieldFitsRecord($loggingField, $record))
                        ->modelKeys());
                }
            }
        });

        return $this->redirectAfterSave($loggingField, 'Logging field updated');
    }

    /** @return array<string, array{label: string, count: int, hidden: int, scope_records: list<array{id: int, scope_mode: string, program_ids: list<int>}>, records: list<array{id: int, scope_mode: string, program_ids: list<int>, name: string, url: string, required: bool}>}> */
    private function attachmentGroups(LoggingField $loggingField): array
    {
        $loggingField->loadMissing(['agreements.programs.projects', 'contactFamilies.programs.projects', 'activityTypes.programs.projects', 'subActivities.programs.projects']);
        $groups = [];

        foreach ([
            'available_in_agreements' => [$loggingField->agreements, 'agreement', 'agreements.show'],
            'available_in_contact_families' => [$loggingField->contactFamilies, 'activity family', 'contact-families.index'],
            'available_in_activities' => [$loggingField->activityTypes, 'activity type', 'activity-types.index'],
            'available_in_sub_activities' => [$loggingField->subActivities, 'sub-activity', 'sub-activities.index'],
        ] as $key => [$records, $label, $route]) {
            $visible = [];
            $scopeRecords = [];
            foreach ($records->sortBy('name', SORT_STRING | SORT_FLAG_CASE) as $record) {
                $scope = [
                    'id' => $record->id,
                    'scope_mode' => ProjectProgramScope::normalizeMode($record->program_scope_mode, $record::class)->value,
                    'program_ids' => ProjectProgramScope::normalizeIds($record->programs->modelKeys()),
                ];
                $scopeRecords[] = $scope;
                if ($this->actor()->can('view', $record)) {
                    $visible[] = [
                        ...$scope,
                        'name' => $record->name,
                        'required' => (bool) $record->getRelation('pivot')->getAttribute('is_required'),
                        'url' => route($route, $key === 'available_in_agreements' ? $record : ['search' => $record->name]),
                    ];
                }
            }
            $groups[$key] = ['label' => $label, 'count' => $records->count(), 'hidden' => $records->count() - count($visible), 'scope_records' => $scopeRecords, 'records' => $visible];
        }

        return $groups;
    }

    /**
     * @return array<int, array{id: string, label: string}>|null
     */
    private function optionPayloadForFieldType(string $fieldType, mixed $optionRows, ?string $fallbackJson): ?array
    {
        if (! in_array($fieldType, self::OPTION_FIELD_TYPES, true)) {
            return null;
        }

        return $this->normalizedOptionsFromRequest($optionRows, $fallbackJson) ?? [];
    }

    /**
     * @return array<int, array{id: string, label: string}>|null
     */
    private function normalizedOptionsFromRequest(mixed $optionRows, ?string $fallbackJson): ?array
    {
        if (is_array($optionRows) && $optionRows !== []) {
            return collect($optionRows)
                ->map(function ($row) {
                    if (! is_array($row) || ! empty($row['_delete'])) {
                        return null;
                    }

                    $label = trim((string) ($row['label'] ?? $row['value'] ?? ''));

                    if ($label === '') {
                        return null;
                    }

                    return [
                        'id' => (string) ($row['id'] ?? Str::uuid()),
                        'label' => $label,
                    ];
                })
                ->filter()
                ->values()
                ->all();
        }

        if (blank($fallbackJson)) {
            return [];
        }

        $decoded = json_decode($fallbackJson, true);

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return null;
        }

        return collect($decoded)
            ->map(function ($option) {
                if (is_string($option)) {
                    $label = trim($option);

                    if ($label === '') {
                        return null;
                    }

                    return [
                        'id' => $label,
                        'label' => $label,
                    ];
                }

                if (! is_array($option)) {
                    return null;
                }

                $label = trim((string) ($option['label'] ?? $option['value'] ?? ''));

                if ($label === '') {
                    return null;
                }

                return [
                    'id' => (string) ($option['id'] ?? Str::uuid()),
                    'label' => $label,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Remove the specified logging field.
     */
    public function destroy(LoggingField $loggingField): RedirectResponse
    {
        $this->authorize('delete', $loggingField);
        // Check if field is in use
        $agreementCount = $loggingField->agreements()->count();
        $contactFamilyCount = $loggingField->contactFamilies()->count();
        $activityTypeCount = $loggingField->activityTypes()->count();
        $subActivityCount = $loggingField->subActivities()->count();

        if ($agreementCount > 0 || $contactFamilyCount > 0 || $activityTypeCount > 0 || $subActivityCount > 0) {
            return back()->with('error', "Cannot delete this field. It is currently used by {$agreementCount} ".($agreementCount === 1 ? 'agreement' : 'agreements')." and {$contactFamilyCount} activity ".($contactFamilyCount === 1 ? 'family' : 'families').", {$activityTypeCount} activity types and {$subActivityCount} sub-activities.");
        }

        LoggingField::destroy($loggingField->id);

        return redirect()->route('logging-fields.index')
            ->with('success', 'Logging field deleted');
    }
}
