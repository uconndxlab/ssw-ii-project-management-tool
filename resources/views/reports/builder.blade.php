@extends('layouts.app')

@section('title', $report->title)

@section('hide-rail', '1')

@section('content')
    @php
        $presentTypes = collect($blocks)->pluck('type');
        $presentCounts = $presentTypes->countBy();
        $moduleEntries = collect($modules)->values()->map(function ($module, $index) use ($presentTypes, $presentCounts) {
            return [
                'module' => $module,
                'order' => $index,
                'count' => (int) ($presentCounts[$module->key()] ?? 0),
                'added' => ! $module->allowsMultiple() && $presentTypes->contains($module->key()),
            ];
        });
        $availableModules = $moduleEntries->reject(fn (array $entry): bool => $entry['added']);
        $addedModules = $moduleEntries->filter(fn (array $entry): bool => $entry['added']);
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
        <header class="report-builder-toolbar" data-builder-toolbar>
            <a class="report-builder-back" href="{{ route('agreements.show', $agreement) }}#reporting" aria-label="Back to {{ $agreement->name }}">
                <i class="bi bi-arrow-left" aria-hidden="true"></i>
            </a>
            <h1 class="report-builder-title" data-builder-title>{{ $report->title }}</h1>
            <span class="app-tag">Draft</span>
            <span class="report-save-status" data-builder-status>All changes saved</span>
            <div class="report-builder-toolbar-actions">
                <button type="button" class="btn btn-outline-secondary btn-sm report-builder-icon-btn" data-open-settings data-bs-toggle="tooltip" data-bs-title="Report settings" aria-label="Report settings">
                    <i class="bi bi-sliders" aria-hidden="true"></i>
                </button>
                <form method="POST" action="{{ route('agreements.report-builder.duplicate', [$agreement, $report]) }}">
                    @csrf
                    <button type="submit" class="btn btn-outline-secondary btn-sm report-builder-icon-btn" data-bs-toggle="tooltip" data-bs-title="Duplicate" aria-label="Duplicate">
                        <i class="bi bi-files" aria-hidden="true"></i>
                    </button>
                </form>
                <span class="report-builder-toolbar-rule" aria-hidden="true"></span>
                <form method="POST" action="{{ route('agreements.report-builder.export', [$agreement, $report]) }}">
                    @csrf
                    <button
                        type="submit"
                        class="btn btn-primary btn-sm report-builder-export"
                        data-export-button @disabled(count($blocks) === 0)
                        aria-label="Export PDF"
                        data-confirm
                        data-confirm-title="Export this report?"
                        data-confirm-record="{{ $report->title }}"
                        data-confirm-message="This logs an export and saves a snapshot of the report as it is now. Exports can't be undone. The report stays a draft you can keep editing."
                        data-confirm-action="Export PDF"
                        data-confirm-tone="primary"
                        data-confirm-icon="bi-file-earmark-pdf"
                    >
                        <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                        <span class="report-builder-export-label">Export PDF</span>
                    </button>
                </form>
            </div>
        </header>

        @include('reports.partials.canvas-styles')

        <div class="report-builder-workspace">
            <aside class="report-builder-rail" aria-label="Report outline">
                <div class="report-outline-head">
                    <div class="report-outline-heading">
                        <span class="report-outline-title">Sections</span>
                        <span class="report-outline-count" data-outline-count>{{ count($blocks) }}</span>
                    </div>
                    <div class="dropdown report-add-dropdown">
                    <button type="button" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' data-bs-auto-close="true" data-add-section-toggle aria-expanded="false">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i>
                        Add section
                    </button>
                    <div class="dropdown-menu report-add-menu" data-add-menu>
                        <div data-add-available>
                            @foreach ($availableModules as $entry)
                                <button
                                    type="button"
                                    class="dropdown-item report-add-option"
                                    data-add-block-type="{{ $entry['module']->key() }}"
                                    data-add-order="{{ $entry['order'] }}"
                                    data-allows-multiple="{{ $entry['module']->allowsMultiple() ? '1' : '0' }}"
                                >
                                    <i class="bi {{ $entry['module']->icon() }}" aria-hidden="true"></i>
                                    <span class="report-add-option-copy">
                                        <span class="report-add-option-label">
                                            <span class="report-add-option-name text-truncate">{{ $entry['module']->label() }}</span>
                                            @if ($entry['module']->allowsMultiple() && $entry['count'] > 0)
                                                <span class="report-add-option-count" data-add-count> · {{ $entry['count'] }} in report</span>
                                            @endif
                                        </span>
                                        <span class="report-add-option-description text-truncate">{{ $entry['module']->description() }}</span>
                                    </span>
                                </button>
                            @endforeach
                        </div>
                        <div data-add-already @if ($addedModules->isEmpty()) hidden @endif>
                            <h6 class="dropdown-header">Already in report</h6>
                            <div data-add-already-list>
                                @foreach ($addedModules as $entry)
                                    <button
                                        type="button"
                                        class="dropdown-item report-add-option"
                                        data-add-block-type="{{ $entry['module']->key() }}"
                                        data-add-order="{{ $entry['order'] }}"
                                        data-allows-multiple="0"
                                        disabled
                                    >
                                        <i class="bi {{ $entry['module']->icon() }}" aria-hidden="true"></i>
                                        <span class="report-add-option-copy">
                                            <span class="report-add-option-label">
                                                <span class="report-add-option-name text-truncate">{{ $entry['module']->label() }}</span>
                                            </span>
                                            <span class="report-add-option-description text-truncate">{{ $entry['module']->description() }}</span>
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    </div>
                </div>
                <div class="report-outline-scroll" data-report-outline>
                    @include('reports.partials.outline', ['blocks' => $blocks])
                </div>
            </aside>

            <div class="report-builder-canvas" data-report-canvas>
                @include('reports.partials.canvas', ['report' => $report, 'blocks' => $blocks])
            </div>

            <x-form-drawer id="report-block-drawer" class="form-drawer--dock" title="Section" title-id="report-block-drawer-title" data-drawer-managed>
                <x-slot:description>
                    <span data-drawer-subtitle></span>
                </x-slot:description>
                <x-slot:summary>
                    <div class="report-drawer-nav">
                        <button type="button" class="btn btn-outline-secondary report-drawer-nav-btn" data-drawer-prev aria-label="Previous section">
                            <i class="bi bi-chevron-up" aria-hidden="true"></i>
                        </button>
                        <select class="form-select form-select-sm" data-drawer-block-select aria-label="Jump to section"></select>
                        <button type="button" class="btn btn-outline-secondary report-drawer-nav-btn" data-drawer-next aria-label="Next section">
                            <i class="bi bi-chevron-down" aria-hidden="true"></i>
                        </button>
                    </div>
                </x-slot:summary>

                <form id="report-block-editor-form" data-block-editor-form></form>

                <x-slot:footer>
                    <span class="report-save-status" data-builder-status>All changes saved</span>
                    <button type="button" class="btn btn-primary" data-editor-done>Done</button>
                </x-slot:footer>
            </x-form-drawer>
        </div>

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
