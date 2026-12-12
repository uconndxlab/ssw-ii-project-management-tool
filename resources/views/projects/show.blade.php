@extends('layouts.app')

@section('title', $project->name)

@section('content')
<x-page-header
    context="show"
    :title="$project->name"
    entity-type="Project"
    :active="$project->active"
    :action-url="auth()->user()->can('update', $project) ? route('projects.edit', $project) : null"
/>

<x-entity-show>
    {{-- ── Summary ─────────────────────────────────────────────────────── --}}
    <x-slot:summary>
        <dl class="app-record-metrics">
            <div><dt>Programs</dt><dd>{{ $project->programs->count() }}</dd></div>
            <div><dt>Organizations</dt><dd>{{ $project->organizations->count() }}</dd></div>
            <div><dt>Agreements</dt><dd>{{ $agreements->count() }}</dd></div>
        </dl>

        <x-relationship-scroll-panel
            title="States"
            kind="state"
            :count="$states->count()"
            height="220px"
            collapsible
            :collapsed="true"
            class="mt-3">
            @forelse($states->sortBy('name', SORT_STRING | SORT_FLAG_CASE) as $state)
                <x-relationship-ledger-row
                    :title="$state->name"
                    :href="route('states.show', $state)"
                    kind="state"
                    title-as-badge
                    wrap-title
                />
            @empty
                <p class="text-muted small mb-0 py-1">No states linked.</p>
            @endforelse
        </x-relationship-scroll-panel>

        @if($project->description)
            <hr>
            <h6 class="text-muted fw-normal small mb-1">Description</h6>
            <p class="mb-0 small">{{ $project->description }}</p>
        @endif
    </x-slot:summary>

    {{-- ── Relationships ───────────────────────────────────────────────── --}}
    <x-slot:relationships>
        <div class="row g-4">

            <div class="col-12">
                <x-relationship-scroll-panel
                    title="Programs"
                    kind="program"
                    :count="$project->programs->count()"
                    collapsible
                >
                    <x-slot:headerActions>
                        @can('create', App\Models\Program::class)
                        <a href="{{ route('programs.create') }}" class="btn app-ledger-action" aria-label="Add program" data-tip="Add program"><i class="bi bi-plus-lg" aria-hidden="true"></i></a>
                        @endcan
                    </x-slot:headerActions>

                    @forelse($project->programs->sortBy('name', SORT_STRING | SORT_FLAG_CASE) as $program)
                        <x-relationship-ledger-row
                            :title="$program->name"
                            :href="route('programs.show', $program)"
                            kind="program"
                            title-as-badge
                            wrap-title
                            :meta-lines="[number_format($program->activities->count()) . ' activities']">
                            <x-slot:actions>
                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                    <x-status-badge :active="$program->active" />
                                    @can('update', $program)
                                    <a href="{{ route('programs.edit', $program) }}"
                                       class="btn btn-sm btn-outline-secondary"
                                       data-bs-toggle="tooltip"
                                       data-bs-placement="top"
                                       data-bs-title="Edit program"
                                       aria-label="Edit {{ $program->name }}">
                                        <i class="bi bi-pencil-square"></i>
                                    </a>
                                    @endcan
                                </div>
                            </x-slot:actions>
                        </x-relationship-ledger-row>
                    @empty
                        <p class="text-muted small mb-0 py-2">No programs in this project yet.</p>
                    @endforelse
                </x-relationship-scroll-panel>
            </div>

            <div class="col-12">
                <div class="row g-4 align-items-stretch">
                    <div class="col-md-6 d-flex">
                        <x-relationship-scroll-panel
                            title="Organizations"
                            kind="organization"
                            :count="$project->organizations->count()"
                            collapsible
                            class="w-100"
                        >
                            @forelse($project->organizations->sortBy('name', SORT_STRING | SORT_FLAG_CASE) as $org)
                                <x-relationship-list-item
                                    :href="route('organizations.show', $org)"
                                    :title="$org->name"
                                    kind="organization"
                                    title-as-badge
                                />
                            @empty
                                <p class="text-muted small mb-0 py-2">No organizations linked.</p>
                            @endforelse
                        </x-relationship-scroll-panel>
                    </div>

                    <div class="col-md-6 d-flex">
                        <x-relationship-scroll-panel
                            title="Agreements"
                            kind="agreement"
                            :count="$agreements->count()"
                            collapsible
                            class="w-100"
                        >
                            @forelse($agreements as $agreement)
                                <x-relationship-list-item
                                    :href="$agreement->isLinkable() ? route('agreements.show', $agreement) : null"
                                    :title="$agreement->name"
                                    :subtitle="$agreement->abstract ? \Illuminate\Support\Str::limit($agreement->abstract, 150) : null"
                                    kind="agreement"
                                    title-as-badge
                                    wrap-title
                                />
                            @empty
                                <p class="text-muted small mb-0 py-2">No agreements linked via programs.</p>
                            @endforelse
                        </x-relationship-scroll-panel>
                    </div>
                </div>
            </div>

        </div>
    </x-slot:relationships>

    {{-- ── Recent Activity ─────────────────────────────────────────────── --}}
    <x-slot:activity>
        <x-recent-activity-table :activities="$recentActivities" :view-all-url="route('activities.index')" empty-message="No activities logged for this project yet." />
    </x-slot:activity>
</x-entity-show>
@endsection
