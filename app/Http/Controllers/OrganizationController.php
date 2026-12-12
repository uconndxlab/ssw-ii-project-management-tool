<?php

namespace App\Http\Controllers;

use App\Enums\ProgramScopeMode;
use App\Models\Activity;
use App\Models\ContactFamily;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Program;
use App\Models\Project;
use App\Models\State;
use App\Models\User;
use App\Support\Authorization\ScopeSync;
use App\Support\CarbonDate;
use App\Support\ProjectProgramScope;
use App\Support\TablePagination;
use App\Support\TextSort;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class OrganizationController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Organization::class);

        $query = Organization::query()
            ->visibleTo($this->actor())
            ->with([
                'states:id,name',
                'programs.projects:id,name',
            ])
            ->withCount('agreements');

        // Search
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                    ->orWhereLike('po_number', "%{$search}%")
                    ->orWhereHas('states', function ($stateQuery) use ($search) {
                        $stateQuery->whereLike('name', "%{$search}%");
                    });
            });
        }

        // Filter
        if ($request->filled('state_id')) {
            $query->whereHas('states', fn ($q) => $q->where('states.id', $request->integer('state_id')));
        }

        $status = $request->input('status');
        if ($status === 'active') {
            $query->where('active', true);
        } elseif ($status === 'inactive') {
            $query->where('active', false);
        }

        if ($request->filled('project_id')) {
            $projectId = (int) $request->input('project_id');
            $query->where(function ($q) use ($projectId) {
                $q->whereHas('programs.projects', fn ($relation) => $relation->where('projects.id', $projectId))
                    ->orWhere('organizations.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        if ($request->filled('program_id')) {
            $programId = (int) $request->input('program_id');
            $query->where(function ($q) use ($programId) {
                $q->whereHas('programs', fn ($relation) => $relation->where('programs.id', $programId))
                    ->orWhere('organizations.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        $sort = $request->input('sort', 'name');
        $direction = $request->input('direction', 'asc') === 'desc' ? 'desc' : 'asc';

        $this->applyOrganizationIndexSort($query, $sort, $direction);

        $organizations = $query->paginate(TablePagination::perPage($request))->withQueryString();

        if ($request->header('HX-Request') === 'true' && $request->input('partial') !== 'filters') {
            return view('organizations.partials.table', compact('organizations', 'sort', 'direction'));
        }

        $states = State::orderBy(TextSort::lower('name'), 'asc')->get(['id', 'name']);
        $filterProjects = Project::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);
        $filterPrograms = Program::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);

        // HTMX: filters only
        if ($request->header('HX-Request') === 'true' && $request->input('partial') === 'filters') {
            return view('organizations.partials.filters', compact('states', 'filterProjects', 'filterPrograms', 'sort', 'direction'));
        }

        return view('organizations.index', compact(
            'organizations',
            'states',
            'filterProjects',
            'filterPrograms',
            'sort',
            'direction',
        ));
    }

    public function show(Organization $organization): View
    {
        $this->authorize('view', $organization);
        $organization->load(['states', 'programs.projects', 'users', 'contacts']);

        // Load agreements with relationships
        $agreements = $organization->agreements()->active()->with(['states', 'users'])->get();

        // Get all activities for this organization's agreements
        $allActivities = Activity::whereHas('agreements', function ($query) use ($agreements) {
            $query->whereIn('agreements.id', $agreements->pluck('id'));
        })
            ->with(['subActivity', 'activityType.contactFamily', 'user', 'agreements'])
            ->orderByRecentDisplay()
            ->get();

        $recentActivities = Activity::query()
            ->visibleTo($this->actor())
            ->whereHas('agreements', fn ($query) => $query->whereIn('agreements.id', $agreements->modelKeys()))
            ->with(['subActivity', 'activityType.contactFamily', 'user', 'agreements'])
            ->orderByRecentDisplay()
            ->limit(5)
            ->get();

        // Deduplicate staff across all agreements, collecting agreement names per user
        $teamMembersMap = [];
        foreach ($agreements as $agreement) {
            foreach ($agreement->users as $user) {
                if (! isset($teamMembersMap[$user->id])) {
                    $teamMembersMap[$user->id] = clone $user;
                    $teamMembersMap[$user->id]->via_agreements = collect();
                }
                if ($teamMembersMap[$user->id]->via_agreements === null) {
                    $teamMembersMap[$user->id]->via_agreements = collect();
                }
                $teamMembersMap[$user->id]->via_agreements->push($agreement->name);
            }
        }
        $teamMembers = collect($teamMembersMap)->sortBy('name', SORT_STRING | SORT_FLAG_CASE);

        // YTD activities
        $ytdActivities = $allActivities->filter(fn ($e) => CarbonDate::parse($e->engagement_date)?->year === now()->year);

        // YTD totals
        $ytdTotals = [
            'activities' => $ytdActivities->count(),
            'hours' => 0,
            'participants' => 0,
        ];

        // Breakdown by contact family
        $contactFamilyBreakdown = $ytdActivities
            ->groupBy(function ($e) {
                $contactFamily = $e->activityType?->contactFamily;

                return $contactFamily instanceof ContactFamily ? $contactFamily->name : 'Unknown';
            })
            ->map(fn ($group) => $group->count())
            ->sortDesc();

        return view('organizations.show', compact(
            'organization',
            'agreements',
            'recentActivities',
            'teamMembers',
            'ytdTotals',
            'contactFamilyBreakdown'
        ));
    }

    public function create(): View
    {
        $this->authorize('create', Organization::class);
        $states = State::orderBy(TextSort::lower('name'), 'asc')->get();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor());
        $users = User::query()->active()->orderBy(TextSort::lower('name'), 'asc')->get();

        return view('organizations.create', compact('states', 'projects', 'users'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Organization::class);

        $validated = $this->validateOrganization($request);

        $organization = Organization::create([
            'name' => $validated['name'],
            'po_number' => $validated['po_number'] ?? null,
            'active' => $request->boolean('active'),
            'program_scope_mode' => ProgramScopeMode::Specific,
        ]);
        $organization->states()->sync($validated['state_ids']);
        ScopeSync::applyTo(
            $this->actor(),
            $organization,
            ProgramScopeMode::from($validated['program_scope_mode']),
            $validated['program_ids'] ?? [],
        );
        $organization->users()->sync($validated['user_ids'] ?? []);
        $this->syncOrganizationContacts($organization, $validated['contacts'] ?? []);

        return redirect()
            ->route('organizations.index')
            ->with('success', 'Organization created');
    }

    public function edit(Organization $organization): View
    {
        $this->authorize('update', $organization);
        $organization->load(['states', 'programs.projects', 'users', 'contacts'])->loadCount('agreements');
        $states = State::orderBy(TextSort::lower('name'), 'asc')->get();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor(), $organization);
        $users = User::query()->active()->orderBy(TextSort::lower('name'), 'asc')->get();

        return view('organizations.edit', compact('organization', 'states', 'projects', 'users'));
    }

    public function update(Request $request, Organization $organization): RedirectResponse
    {
        $this->authorize('update', $organization);

        $validated = $this->validateOrganization($request, $organization);

        $organization->update([
            'name' => $validated['name'],
            'po_number' => $validated['po_number'] ?? null,
            'active' => $request->boolean('active'),
        ]);
        $organization->states()->sync($validated['state_ids']);
        ScopeSync::applyTo(
            $this->actor(),
            $organization,
            ProgramScopeMode::from($validated['program_scope_mode']),
            $validated['program_ids'] ?? [],
        );
        $organization->users()->sync($validated['user_ids'] ?? []);
        $this->syncOrganizationContacts($organization, $validated['contacts'] ?? []);

        return $this->redirectAfterSave($organization, 'Organization updated');
    }

    public function destroy(Organization $organization): RedirectResponse
    {
        $this->authorize('delete', $organization);
        Organization::destroy($organization->id);

        return redirect()
            ->route('organizations.index')
            ->with('success', 'Organization deleted');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateOrganization(Request $request, ?Organization $organization = null): array
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'po_number' => [
                'nullable',
                'string',
                'size:6',
                'regex:/^[0-9]{6}$/',
                Rule::unique('organizations', 'po_number')->ignore($organization?->id),
            ],
            'active' => ['nullable', 'boolean'],
            'state_ids' => ['required', 'array', 'min:1'],
            'state_ids.*' => ['exists:states,id'],
            'program_scope_mode' => ['required', Rule::in(ProgramScopeMode::values())],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['exists:users,id'],
            'contacts' => ['nullable', 'array', 'max:10'],
            'contacts.*.id' => ['nullable', 'integer'],
            'contacts.*._delete' => ['nullable', 'boolean'],
            'contacts.*.name' => ['nullable', 'string', 'max:255'],
            'contacts.*.title' => ['nullable', 'string', 'max:255'],
            'contacts.*.email' => ['nullable', 'string', 'email', 'max:255'],
            'contacts.*.phone' => ['nullable', 'string', 'max:30'],
            'contacts.*.is_primary' => ['nullable', 'boolean'],
        ], [
            'po_number.regex' => 'The PO number must be exactly 6 digits.',
            'po_number.size' => 'The PO number must be exactly 6 digits.',
            'po_number.unique' => 'This PO number is already assigned to another organization.',
            'contacts.max' => 'Organizations may have at most 10 contacts.',
        ]);

        $validator->after(function ($validator) use ($request, $organization) {
            ProjectProgramScope::validateModeSelection(
                $validator,
                $request->input('program_scope_mode', ProgramScopeMode::Specific->value),
                Organization::class,
                ProjectProgramScope::normalizeIds($request->input('project_ids', [])),
                ProjectProgramScope::normalizeIds($request->input('program_ids', []))
            );
            $submittedMode = ProgramScopeMode::tryFrom((string) $request->input('program_scope_mode', ProgramScopeMode::Specific->value))
                ?? ProgramScopeMode::Specific;
            ScopeSync::validateSubmittedMode(
                $validator,
                $this->actor(),
                $organization !== null ? $organization->program_scope_mode : ProgramScopeMode::None,
                $submittedMode,
            );
            ScopeSync::validateSubmittedProgramsAreInAdminScope(
                $validator,
                $this->actor(),
                ProjectProgramScope::normalizeIds($request->input('program_ids', [])),
                $organization?->programs()->pluck('programs.id')->all() ?? [],
            );
            $this->validateUniqueNameAndStates($validator, $request, $organization);
            $this->validateContacts($validator, $request);
        });

        $validated = $validator->validate();
        $validated['program_scope_mode'] = ProjectProgramScope::normalizeMode($validated['program_scope_mode'] ?? null, Organization::class)->value;

        return $validated;
    }

    /**
     * Same name may exist in different states, but not in an overlapping state.
     */
    private function validateUniqueNameAndStates(\Illuminate\Validation\Validator $validator, Request $request, ?Organization $organization): void
    {
        $name = trim((string) $request->input('name', ''));
        /** @var list<mixed> $stateIdsInput */
        $stateIdsInput = $request->input('state_ids', []);
        $stateIds = collect($stateIdsInput)
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($name === '' || $stateIds === []) {
            return;
        }

        $overlappingStates = State::query()
            ->whereIn('id', $stateIds)
            ->whereHas('organizations', function ($query) use ($name, $organization) {
                $query->whereRaw('LOWER(organizations.name) = LOWER(?)', [$name]);

                if ($organization !== null) {
                    $query->where('organizations.id', '!=', $organization->id);
                }
            })
            ->orderBy(TextSort::lower('name'))
            ->get(['id', 'name']);

        if ($overlappingStates->isEmpty()) {
            return;
        }

        $message = $this->overlappingOrganizationStateMessage($name, $overlappingStates);

        $validator->errors()->add('name', $message);
        $validator->errors()->add('state_ids', $message);
    }

    /**
     * @param  Collection<int, State>  $overlappingStates
     */
    private function overlappingOrganizationStateMessage(string $name, Collection $overlappingStates): string
    {
        return sprintf(
            'An organization named %s already exists in %s.',
            $name,
            $overlappingStates->pluck('name')->join(', ')
        );
    }

    private function validateContacts(\Illuminate\Validation\Validator $validator, Request $request): void
    {
        $rows = $request->input('contacts', []);

        if (! is_array($rows)) {
            return;
        }

        $primaryCount = 0;

        foreach ($rows as $key => $row) {
            if (! is_array($row) || filter_var($row['_delete'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            $email = trim((string) ($row['email'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            $phone = trim((string) ($row['phone'] ?? ''));

            if ($name === '' && $email === '' && $title === '' && $phone === '') {
                continue;
            }

            if ($name === '' && $email === '') {
                $validator->errors()->add("contacts.{$key}.name", 'Provide a name or an email for each contact.');
            }

            if (filter_var($row['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $primaryCount++;
            }
        }

        if ($primaryCount > 1) {
            $validator->errors()->add('contacts', 'Only one contact can be marked as primary.');
        }
    }

    /**
     * @param  Builder<Organization>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applyOrganizationIndexSort(Builder $query, string $sort, string $direction): void
    {
        match ($sort) {
            'po' => $query->orderByRaw("COALESCE(organizations.po_number, '')".($direction === 'desc' ? ' DESC' : ' ASC'))->orderBy(TextSort::lower('organizations.name'), 'asc'),
            'states' => $query->orderByRaw($this->minOrganizationStateNameSql().($direction === 'desc' ? ' DESC' : ' ASC'))->orderBy(TextSort::lower('organizations.name'), 'asc'),
            'projects' => $query->orderByRaw($this->minOrganizationProjectNameSql().($direction === 'desc' ? ' DESC' : ' ASC'))->orderBy(TextSort::lower('organizations.name'), 'asc'),
            'programs' => $query->orderByRaw($this->minOrganizationProgramNameSql().($direction === 'desc' ? ' DESC' : ' ASC'))->orderBy(TextSort::lower('organizations.name'), 'asc'),
            'status', 'active' => $query->orderBy('organizations.active', $direction)->orderBy(TextSort::lower('organizations.name'), 'asc'),
            'agreements' => $query->orderBy('agreements_count', $direction)->orderBy(TextSort::lower('organizations.name'), 'asc'),
            'created' => $query->orderBy('organizations.created_at', $direction)->orderBy(TextSort::lower('organizations.name'), 'asc'),
            default => $query->orderBy(TextSort::lower('organizations.name'), $direction),
        };
    }

    /**
     * @return literal-string
     */
    private function minOrganizationStateNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(s.name))
            FROM states s
            INNER JOIN organization_state os ON os.state_id = s.id AND os.organization_id = organizations.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minOrganizationProjectNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM projects p
            INNER JOIN program_project pp ON pp.project_id = p.id
            INNER JOIN organization_program op ON op.program_id = pp.program_id AND op.organization_id = organizations.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minOrganizationProgramNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM programs p
            INNER JOIN organization_program op ON op.program_id = p.id AND op.organization_id = organizations.id
        ), '')";
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncOrganizationContacts(Organization $organization, array $rows): void
    {
        $existingContacts = $organization->contacts()->get()->keyBy('id');
        $sortOrder = 0;

        // Primary contact is synced first so it lands at sort_order 1 and sorts to the top.
        $orderedRows = collect($rows)
            ->sortByDesc(fn ($row) => filter_var($row['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN));

        foreach ($orderedRows as $row) {
            $rowId = isset($row['id']) && $row['id'] !== '' ? (int) $row['id'] : null;
            $markedForDeletion = filter_var($row['_delete'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($markedForDeletion) {
                if ($rowId && $existingContacts->has($rowId)) {
                    $contact = $existingContacts->get($rowId);
                    if ($contact instanceof OrganizationContact) {
                        $contact->delete();
                    }
                }

                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            $email = trim((string) ($row['email'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            $phone = trim((string) ($row['phone'] ?? ''));

            if ($name === '' && $email === '' && $title === '' && $phone === '') {
                continue;
            }

            $attributes = [
                'name' => $name !== '' ? $name : null,
                'email' => $email !== '' ? $email : null,
                'title' => $title !== '' ? $title : null,
                'phone' => $phone !== '' ? $phone : null,
                'is_primary' => filter_var($row['is_primary'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'sort_order' => ++$sortOrder,
            ];

            if ($rowId && $existingContacts->has($rowId)) {
                $contact = $existingContacts->get($rowId);
                if ($contact instanceof OrganizationContact) {
                    $contact->update($attributes);
                }
            } else {
                $organization->contacts()->create($attributes);
            }
        }
    }
}
