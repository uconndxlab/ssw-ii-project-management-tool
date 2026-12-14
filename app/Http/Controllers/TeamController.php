<?php

namespace App\Http\Controllers;

use App\Enums\ProgramScopeMode;
use App\Models\Program;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Support\Authorization\ScopeSync;
use App\Support\ProjectProgramScope;
use App\Support\TablePagination;
use App\Support\TextSort;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TeamController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Team::class);

        $query = Team::query()
            ->visibleTo($this->actor())
            ->withCount('users')
            ->with([
                'programs.projects:id,name',
            ]);

        // Filter by active status
        if ($request->filled('active')) {
            $query->where('active', $request->input('active') === '1');
        }

        if ($request->filled('project_id')) {
            $projectId = (int) $request->input('project_id');
            $query->where(function ($q) use ($projectId) {
                $q->whereHas('programs.projects', fn ($relation) => $relation->where('projects.id', $projectId))
                    ->orWhere('teams.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        if ($request->filled('program_id')) {
            $programId = (int) $request->input('program_id');
            $query->where(function ($q) use ($programId) {
                $q->whereHas('programs', fn ($relation) => $relation->where('programs.id', $programId))
                    ->orWhere('teams.program_scope_mode', ProgramScopeMode::All->value);
            });
        }

        // Search
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->whereLike('name', "%{$search}%");
        }

        $sort = $request->input('sort', 'name');
        $direction = $request->input('direction', 'asc') === 'desc' ? 'desc' : 'asc';

        $this->applyTeamIndexSort($query, $sort, $direction);

        $teams = $query->paginate(TablePagination::perPage($request))->withQueryString();

        $filterProjects = Project::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);
        $filterPrograms = Program::query()->where('active', true)->orderBy(TextSort::lower('name'))->get(['id', 'name']);

        if ($request->header('HX-Request')) {
            return view('teams.partials.table', compact('teams', 'sort', 'direction'));
        }

        return view('teams.index', compact('teams', 'sort', 'direction', 'filterProjects', 'filterPrograms'));
    }

    /**
     * @param  Builder<Team>  $query
     * @param  'asc'|'desc'  $direction
     */
    private function applyTeamIndexSort(Builder $query, string $sort, string $direction): void
    {
        match ($sort) {
            'members' => $query->orderBy('users_count', $direction),
            'active' => $query->orderBy('teams.active', $direction)->orderBy(TextSort::lower('teams.name'), 'asc'),
            'projects' => $query->orderByRaw($this->minTeamProjectNameSql().($direction === 'desc' ? ' DESC' : ' ASC')),
            'programs' => $query->orderByRaw($this->minTeamProgramNameSql().($direction === 'desc' ? ' DESC' : ' ASC')),
            default => $query->orderBy(TextSort::lower('teams.name'), $direction),
        };
    }

    /**
     * @return literal-string
     */
    private function minTeamProjectNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM projects p
            INNER JOIN program_project pp ON pp.project_id = p.id
            INNER JOIN team_program tp ON tp.program_id = pp.program_id AND tp.team_id = teams.id
        ), '')";
    }

    /**
     * @return literal-string
     */
    private function minTeamProgramNameSql(): string
    {
        return "COALESCE((
            SELECT MIN(LOWER(p.name))
            FROM programs p
            INNER JOIN team_program tp ON tp.program_id = p.id AND tp.team_id = teams.id
        ), '')";
    }

    public function create(): View
    {
        // Admin-only authorization
        $this->authorize('create', Team::class);

        $users = User::query()->active()->orderBy(TextSort::lower('name'), 'asc')->get();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor());

        return view('teams.create', compact('users', 'projects'));
    }

    public function store(Request $request): RedirectResponse
    {
        // Admin-only authorization
        $this->authorize('create', Team::class);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['exists:users,id'],
            'program_scope_mode' => ['required', 'in:all,specific,none'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
        ]);

        $validator->after(function ($validator) use ($request) {
            ProjectProgramScope::validateModeSelection(
                $validator,
                $request->input('program_scope_mode', ProgramScopeMode::Specific->value),
                Team::class,
                ProjectProgramScope::normalizeIds($request->input('project_ids', [])),
                ProjectProgramScope::normalizeIds($request->input('program_ids', []))
            );
            ScopeSync::validateSubmittedMode(
                $validator,
                $this->actor(),
                ProgramScopeMode::None,
                ProgramScopeMode::from($request->input('program_scope_mode', ProgramScopeMode::Specific->value)),
            );
            ScopeSync::validateSubmittedProgramsAreInAdminScope(
                $validator,
                $this->actor(),
                ProjectProgramScope::normalizeIds($request->input('program_ids', [])),
            );
        });

        $validated = $validator->validate();
        $validated['program_scope_mode'] = ProjectProgramScope::normalizeMode($validated['program_scope_mode'] ?? null, Team::class)->value;

        $team = Team::create([
            'name' => $validated['name'],
            'active' => $validated['active'],
            'program_scope_mode' => ProgramScopeMode::Specific,
        ]);

        $team->users()->sync($validated['user_ids'] ?? []);
        ScopeSync::applyTo(
            $this->actor(),
            $team,
            ProgramScopeMode::from($validated['program_scope_mode']),
            $validated['program_ids'] ?? [],
        );

        return redirect()
            ->route('teams.index')
            ->with('success', 'Team created');
    }

    public function show(Team $team): View
    {
        // Admin-only authorization
        $this->authorize('view', $team);

        $team->load([
            'users',
            'agreements.deliverables.activityType',
            'agreements.deliverables.subActivity',
            'agreements.deliverables.contactFamily',
            'agreements.deliverables.users',
            'agreements.deliverables.teams',
        ]);

        $team->setRelation(
            'agreements',
            $team->agreements->where('active', true)->values()
        );

        // Build per-member deliverable map from already-loaded data (no extra queries)
        $memberDeliverables = [];
        foreach ($team->users as $user) {
            $memberDeliverables[$user->id] = [];
            foreach ($team->agreements as $agreement) {
                foreach ($agreement->deliverables as $deliverable) {
                    if ($deliverable->retired_at) {
                        continue;
                    }

                    $assignedUser = $deliverable->users->first(
                        fn ($assignedUser) => (int) $assignedUser->id === (int) $user->id && ! $assignedUser->pivot?->unassigned_at
                    );

                    if ($assignedUser) {
                        $memberDeliverables[$user->id][] = [
                            'deliverable' => $deliverable,
                            'agreement' => $agreement,
                            'personal_target' => $assignedUser->pivot?->target_quantity,
                        ];
                    }
                }
            }
        }

        return view('teams.show', compact('team', 'memberDeliverables'));
    }

    public function edit(Team $team): View
    {
        // Admin-only authorization
        $this->authorize('update', $team);

        $users = User::query()->active()->orderBy(TextSort::lower('name'), 'asc')->get();
        $projects = ProjectProgramScope::assignableProjectsWithProgramsFor($this->actor(), $team);
        $team->load(['users', 'programs.projects']);

        return view('teams.edit', compact('team', 'users', 'projects'));
    }

    public function update(Request $request, Team $team): RedirectResponse
    {
        // Admin-only authorization
        $this->authorize('update', $team);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'active' => ['required', 'boolean'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['exists:users,id'],
            'program_scope_mode' => ['required', 'in:all,specific,none'],
            'project_ids' => ['nullable', 'array'],
            'project_ids.*' => ['distinct', 'exists:projects,id'],
            'program_ids' => ['nullable', 'array'],
            'program_ids.*' => ['distinct', 'exists:programs,id'],
        ]);

        $validator->after(function ($validator) use ($request, $team) {
            ProjectProgramScope::validateModeSelection(
                $validator,
                $request->input('program_scope_mode', ProgramScopeMode::Specific->value),
                Team::class,
                ProjectProgramScope::normalizeIds($request->input('project_ids', [])),
                ProjectProgramScope::normalizeIds($request->input('program_ids', []))
            );
            ScopeSync::validateSubmittedMode(
                $validator,
                $this->actor(),
                $team->program_scope_mode,
                ProgramScopeMode::from($request->input('program_scope_mode', ProgramScopeMode::Specific->value)),
            );
            ScopeSync::validateSubmittedProgramsAreInAdminScope(
                $validator,
                $this->actor(),
                ProjectProgramScope::normalizeIds($request->input('program_ids', [])),
                $team->programs()->pluck('programs.id')->all(),
            );
        });

        $validated = $validator->validate();
        $validated['program_scope_mode'] = ProjectProgramScope::normalizeMode($validated['program_scope_mode'] ?? null, Team::class)->value;

        $team->update([
            'name' => $validated['name'],
            'active' => $validated['active'],
        ]);

        $team->users()->sync($validated['user_ids'] ?? []);
        ScopeSync::applyTo(
            $this->actor(),
            $team,
            ProgramScopeMode::from($validated['program_scope_mode']),
            $validated['program_ids'] ?? [],
        );

        return $this->redirectAfterSave($team, 'Team updated');
    }

    public function destroy(Team $team): RedirectResponse
    {
        // Admin-only authorization
        $this->authorize('delete', $team);

        Team::destroy($team->id);

        return redirect()
            ->route('teams.index')
            ->with('success', 'Team deleted');
    }
}
