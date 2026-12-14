<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Project;
use App\Support\ProjectProgramScope;
use App\Support\TablePagination;
use App\Support\TextSort;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ProjectController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Project::class);

        $query = Project::query()->visibleTo($this->actor())->with('programs')->withCount('programs');

        if ($request->filled('active')) {
            $query->where('active', $request->input('active') === '1');
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%")
                    ->orWhereLike('description', "%{$search}%");
            });
        }

        $sort = $request->input('sort', 'name');
        $direction = $request->input('direction', 'asc') === 'desc' ? 'desc' : 'asc';

        switch ($sort) {
            case 'status':
                $query->orderBy('active', $direction)->orderBy(TextSort::lower('name'), 'asc');
                break;

            case 'programs':
                $query->orderBy('programs_count', $direction)->orderBy(TextSort::lower('name'), 'asc');
                break;

            case 'name':
            default:
                $query->orderBy(TextSort::lower('name'), $direction);
                break;
        }

        $projects = $query->paginate(TablePagination::perPage($request))->withQueryString();

        if ($request->header('HX-Request')) {
            return view('projects.partials.table', compact('projects', 'sort', 'direction'));
        }

        return view('projects.index', compact('projects', 'sort', 'direction'));
    }

    public function create(): View
    {
        $this->authorize('create', Project::class);

        return view('projects.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Project::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'active' => ['required', 'boolean'],
        ]);

        $project = Project::create($validated);

        return redirect()
            ->route('projects.index')
            ->with('success', 'Project created');
    }

    public function show(Project $project): View
    {
        $this->authorize('view', $project);
        $project->load([
            'programs.activities',
            'programs.organizations.states',
        ]);

        /** @var Collection<int, Program> $programs */
        $programs = $project->programs;

        $recentActivities = Activity::query()
            ->visibleTo($this->actor())
            ->whereHas('programs', fn ($query) => $query->whereIn('programs.id', $programs->pluck('id')))
            ->with(['subActivity', 'activityType.contactFamily', 'user', 'programs', 'agreements'])
            ->orderByRecentDisplay()
            ->limit(10)
            ->get();

        /** @var Collection<int, Agreement> $agreements */
        $agreements = $programs
            ->flatMap(fn ($program) => $program->agreementsForDisplay())
            ->unique('id')
            ->sortBy('name', SORT_STRING | SORT_FLAG_CASE)
            ->values();

        /** @var Collection<int, Organization> $organizations */
        $organizations = $project->organizations;
        $states = $organizations
            ->flatMap(fn ($o) => $o->states)
            ->merge($agreements->flatMap(fn ($a) => $a->states))
            ->unique('id')
            ->sortBy('name', SORT_STRING | SORT_FLAG_CASE);

        return view('projects.show', compact('project', 'recentActivities', 'agreements', 'states'));
    }

    public function edit(Project $project): View
    {
        $this->authorize('update', $project);

        return view('projects.edit', compact('project'));
    }

    public function update(Request $request, Project $project): RedirectResponse
    {
        $this->authorize('update', $project);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'active' => ['required', 'boolean'],
        ]);

        $project->update($validated);

        return $this->redirectAfterSave($project, 'Project updated');
    }

    public function destroy(Project $project): RedirectResponse
    {
        $this->authorize('delete', $project);

        $orphanedPrograms = ProjectProgramScope::programsOrphanedByDeletingProject($project);

        if ($orphanedPrograms->isNotEmpty()) {
            $names = $orphanedPrograms->pluck('name')->join(', ');

            return redirect()
                ->route('projects.index')
                ->with('error', 'Cannot delete this project because it is the only project for: '.$names.'. Assign those programs to another project first.');
        }

        $project->delete();

        return redirect()
            ->route('projects.index')
            ->with('success', 'Project deleted');
    }
}
