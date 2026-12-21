@extends('layouts.app')

@section('title', $report->title)

@section('hide-rail', '1')

@section('content')
    <div
        class="report-builder-shell"
        data-report-builder
        data-page-geometry='@json(\App\Support\Reports\ReportPagePacker::geometry())'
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
                    <input type="hidden" name="page_breaks" data-page-breaks value="{}">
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
                        <button type="button" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">
                            <i class="bi bi-plus-lg" aria-hidden="true"></i>
                            Add section
                        </button>
                        @include('reports.partials.add-section-menu')
                    </div>
                </div>
                <div class="report-outline-scroll" data-report-outline>
                    @include('reports.partials.outline', ['blocks' => $blocks])
                </div>
            </aside>

            <div class="report-builder-canvas" data-report-canvas>
                @include('reports.partials.canvas', ['report' => $report, 'blocks' => $blocks])
            </div>

            {{-- Flyout for the Add section menus' Deliverable Progress entry; outside both menus so their scroll areas can't clip it. --}}
            <div class="dropdown-menu show report-add-flyout" data-add-flyout-menu hidden>
                <button type="button" class="dropdown-item" data-add-block-type="deliverable">One deliverable</button>
                <button type="button" class="dropdown-item" data-add-block-type="custom_deliverable">Custom deliverable table</button>
            </div>

            <x-form-drawer id="report-block-drawer" class="form-drawer--dock" title="Section" title-id="report-block-drawer-title" data-drawer-managed>
                <x-slot:description>
                    <span data-drawer-subtitle></span>
                </x-slot:description>
                <x-slot:summary>
                    <div class="report-drawer-nav">
                        <button type="button" class="btn btn-outline-secondary report-drawer-nav-btn" data-drawer-prev aria-label="Previous section">
                            <i class="bi bi-chevron-left" aria-hidden="true"></i>
                        </button>
                        <select class="form-select form-select-sm" data-drawer-block-select aria-label="Jump to section"></select>
                        <button type="button" class="btn btn-outline-secondary report-drawer-nav-btn" data-drawer-next aria-label="Next section">
                            <i class="bi bi-chevron-right" aria-hidden="true"></i>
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

        <div class="modal fade" id="report-settings-modal" tabindex="-1" aria-labelledby="report-settings-heading" aria-hidden="true"
             @if ($setup || $errors->hasAny(['title', 'period_start', 'period_end', 'settings', 'settings.*'])) data-open-on-load @endif>
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="report-settings-form" data-settings-form>
                    @csrf
                    <input type="hidden" name="version" value="{{ $report->version }}" data-report-version>
                    <div class="modal-header align-items-start">
                        <div class="min-w-0 me-3">
                            <h5 class="modal-title" id="report-settings-heading">{{ $setup ? 'Set up this report' : 'Report settings' }}</h5>
                            @if ($setup)
                                <div class="small text-muted mt-1" data-setup-note>Check the title and reporting period. You can change them later in Report settings.</div>
                            @endif
                        </div>
                        <button type="button" class="btn-close mt-1" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <x-form-field label="Title" for="report-settings-title" name="title" required>
                            <input id="report-settings-title" class="form-control" type="text" name="title" value="{{ old('title', $report->title) }}" maxlength="255" required>
                        </x-form-field>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <x-form-field label="Period start" for="report-settings-period-start" name="period_start">
                                    <input id="report-settings-period-start" class="form-control" type="date" name="period_start" value="{{ old('period_start', $report->period_start?->toDateString()) }}">
                                </x-form-field>
                            </div>
                            <div class="col-md-6">
                                <x-form-field label="Period end" for="report-settings-period-end" name="period_end">
                                    <input id="report-settings-period-end" class="form-control" type="date" name="period_end" value="{{ old('period_end', $report->period_end?->toDateString()) }}">
                                </x-form-field>
                            </div>
                        </div>
                        <x-form-options>
                            <x-form-switch name="settings[include_internal_only]" label="Include internal-only activities" :checked="old('settings.include_internal_only', ! $settings['exclude_internal_only'])" />
                            <x-form-switch name="settings[include_cancelled]" label="Include cancelled activities" :checked="old('settings.include_cancelled', ! $settings['exclude_cancelled'])" />
                            <x-form-switch name="settings[include_not_yet_complete]" label="Include activities that are not yet complete" :checked="old('settings.include_not_yet_complete', ! $settings['exclude_not_yet_complete'])" />
                        </x-form-options>
                        @if ($starterSections !== [])
                            @include('reports.modules.editor.partials.checklist', [
                                'uid' => 'report-settings',
                                'field' => 'sections',
                                'label' => 'Add sections',
                                'allLabel' => 'sections',
                                'options' => $starterSections,
                                'name' => 'sections',
                            ])
                        @endif
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-primary">{{ $setup ? 'Start building' : 'Save settings' }}</button>
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    @vite('resources/js/report-builder.js')
@endpush
