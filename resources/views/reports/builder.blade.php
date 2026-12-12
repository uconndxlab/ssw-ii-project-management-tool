@extends('layouts.app')

@section('title', $report->title)

@section('content')
    <x-page-breadcrumbs :items="app(\App\Support\RouteBreadcrumbs::class)->items(request(), $report->title)" />

    @php
        $presentTypes = collect($blocks)->pluck('type');
    @endphp

    <div
        class="report-builder-shell"
        data-report-builder
        data-settings-url="{{ route('agreements.report-builder.update', [$agreement, $report]) }}"
        data-starter-url="{{ route('agreements.report-builder.starter', [$agreement, $report]) }}"
        data-blocks-url="{{ route('agreements.report-builder.blocks.store', [$agreement, $report]) }}"
        data-reorder-url="{{ route('agreements.report-builder.blocks.reorder', [$agreement, $report]) }}"
        data-editor-url-template="{{ route('agreements.report-builder.blocks.edit', [$agreement, $report, '__BLOCK__']) }}"
        data-block-url-template="{{ route('agreements.report-builder.blocks.update', [$agreement, $report, '__BLOCK__']) }}"
    >
        <div class="report-builder-bar">
            <div class="report-builder-bar-title">
                <a class="report-builder-back" href="{{ route('agreements.show', $agreement) }}#reporting">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i>
                    {{ $agreement->name }}
                </a>
                <h1 class="h5 mb-0" data-builder-title>{{ $report->title }}</h1>
                <p class="report-builder-period mb-0" data-builder-period>{{ $periodLabel }}</p>
                <div class="report-builder-status">
                    <span class="badge app-tag">Draft</span>
                    <span class="small text-muted" data-builder-status>Up to date</span>
                </div>
            </div>
            <div class="report-builder-bar-actions">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-open-settings>Report settings</button>
                <form method="POST" action="{{ route('agreements.report-builder.duplicate', [$agreement, $report]) }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary btn-sm">Duplicate</button>
                </form>
                <form method="POST" action="{{ route('agreements.report-builder.export', [$agreement, $report]) }}">
                    @csrf
                    <button type="submit" class="btn btn-primary btn-sm" data-export-button @disabled(count($blocks) === 0)>Export PDF</button>
                </form>
            </div>
        </div>

        @include('reports.partials.canvas-styles')

        <div class="report-builder-workspace">
            <aside class="report-builder-rail" aria-label="Report outline">
                <div class="dropdown">
                    <button type="button" class="btn btn-outline-primary btn-sm dropdown-toggle w-100" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' data-bs-auto-close="true" data-add-section-toggle aria-expanded="false">
                        Add section
                    </button>
                    <div class="dropdown-menu report-add-menu">
                        @foreach ($modules as $module)
                            @php
                                $alreadyAdded = ! $module->allowsMultiple() && $presentTypes->contains($module->key());
                            @endphp
                            <button
                                type="button"
                                class="dropdown-item report-add-option"
                                data-add-block-type="{{ $module->key() }}"
                                data-allows-multiple="{{ $module->allowsMultiple() ? '1' : '0' }}"
                                @disabled($alreadyAdded)
                            >
                                <i class="bi {{ $module->icon() }}" aria-hidden="true"></i>
                                <span class="report-add-option-copy">
                                    <span class="report-add-option-label">{{ $module->label() }}</span>
                                    <span class="report-add-option-description">{{ $module->description() }}</span>
                                </span>
                                <span class="report-add-option-added" data-added-badge @if (! $alreadyAdded) hidden @endif>Added</span>
                            </button>
                        @endforeach
                    </div>
                </div>
                <div data-report-outline>
                    @include('reports.partials.outline', ['blocks' => $blocks])
                </div>
            </aside>

            <div class="report-builder-canvas" data-report-canvas>
                @include('reports.partials.canvas', ['report' => $report, 'blocks' => $blocks])
            </div>
        </div>

        <x-form-drawer id="report-block-drawer" title="Section" title-id="report-block-drawer-title">
            <x-slot:description>
                <span data-drawer-subtitle></span>
            </x-slot:description>
            <x-slot:summary>
                <div class="report-drawer-nav">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-prev>Previous section</button>
                    <select class="form-select form-select-sm" data-drawer-block-select aria-label="Jump to section"></select>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-next>Next section</button>
                </div>
            </x-slot:summary>

            <form id="report-block-editor-form" data-block-editor-form></form>

            <x-slot:footer>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary" form="report-block-editor-form">Save section</button>
                    <button type="button" class="btn btn-outline-primary" data-save-next>Save &amp; Next</button>
                    <button type="button" class="btn btn-outline-secondary" data-form-drawer-close>Close</button>
                </div>
            </x-slot:footer>
        </x-form-drawer>

        <x-form-drawer id="report-settings-drawer" title="Report settings">
            <form id="report-settings-form" data-settings-form>
                @csrf
                <x-form-field label="Title" for="report-settings-title" name="title" required>
                    <input id="report-settings-title" class="form-control" type="text" name="title" value="{{ $report->title }}" maxlength="255" required>
                </x-form-field>
                <x-form-field label="Period start" for="report-settings-period-start" name="period_start">
                    <input id="report-settings-period-start" class="form-control" type="date" name="period_start" value="{{ $report->period_start?->toDateString() }}">
                </x-form-field>
                <x-form-field label="Period end" for="report-settings-period-end" name="period_end">
                    <input id="report-settings-period-end" class="form-control" type="date" name="period_end" value="{{ $report->period_end?->toDateString() }}">
                </x-form-field>
                <x-form-options>
                    <x-form-switch name="settings[exclude_internal_only]" label="Exclude internal-only activities" :checked="$settings['exclude_internal_only']" />
                    <x-form-switch name="settings[exclude_cancelled]" label="Exclude cancelled activities" :checked="$settings['exclude_cancelled']" />
                    <x-form-switch name="settings[exclude_not_yet_complete]" label="Exclude activities that are not yet complete" :checked="$settings['exclude_not_yet_complete']" help="These filters apply to every section that counts activities." />
                </x-form-options>
            </form>
            <x-slot:footer>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary" form="report-settings-form">Save settings</button>
                    <button type="button" class="btn btn-outline-secondary" data-form-drawer-close>Close</button>
                </div>
            </x-slot:footer>
        </x-form-drawer>
    </div>
@endsection

@push('scripts')
    @vite('resources/js/report-builder.js')
@endpush
