@extends('layouts.app')

@section('title', $report->title)

@section('hide-rail', '1')

@section('content')
    <div
        class="report-builder-shell"
        data-report-builder
        data-live='@json($live)'
        data-page-geometry='@json(\App\Support\Reports\ReportPagePacker::geometry())'
        data-settings-url="{{ route('agreements.report-builder.update', [$agreement, $report]) }}"
        data-preview-url="{{ route('agreements.report-builder.preview', [$agreement, $report]) }}"
        data-warnings-url="{{ route('agreements.report-builder.warnings', [$agreement, $report]) }}"
        data-blocks-url="{{ route('agreements.report-builder.blocks.store', [$agreement, $report]) }}"
        data-reorder-url="{{ route('agreements.report-builder.blocks.reorder', [$agreement, $report]) }}"
        data-editor-url-template="{{ route('agreements.report-builder.blocks.edit', [$agreement, $report, '__BLOCK__']) }}"
        data-block-url-template="{{ route('agreements.report-builder.blocks.update', [$agreement, $report, '__BLOCK__']) }}"
    >
        <header class="report-builder-toolbar" data-builder-toolbar>
            <div class="report-builder-toolbar-start">
                <a class="report-builder-back" href="{{ route('agreements.show', $agreement) }}#reporting" aria-label="Back to {{ $agreement->name }}">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i>
                </a>
                <div class="report-builder-heading">
                    <div class="report-builder-heading-row">
                        <h1 class="report-builder-title" data-builder-title>{{ $report->title }}</h1>
                        <span class="app-status app-status--neutral">Draft</span>
                    </div>
                    <div class="report-builder-state">
                        {{-- What the export check found, as icons and numbers. The script fills them in, with the words as label and tooltip. --}}
                        <button type="button" class="report-builder-checks" data-builder-checks aria-haspopup="dialog" hidden>
                            <span class="report-issue is-live" data-checks="updates"><i class="bi bi-bell-fill" aria-hidden="true"></i><span></span></span>
                            <span class="report-unsaved" data-checks="unsaved"><span></span></span>
                            <span class="report-issue is-stop" data-checks="errors"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i><span></span></span>
                            <span class="report-issue" data-checks="warnings"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i><span></span></span>
                            <i class="bi bi-check-circle-fill text-success" data-checks-ready aria-hidden="true"></i>
                        </button>
                        <span class="report-builder-activity" data-builder-activity>{{ $report->activityLabel() }}</span>
                        <span class="report-save-status" data-builder-status></span>
                    </div>
                </div>
            </div>
            {{-- PDF-viewer controls: type a page and press Enter to jump; Ctrl/Cmd with +, −, 0 or the wheel zooms. --}}
            <div class="report-viewer" role="group" aria-label="Pages and zoom">
                {{-- Like Chrome's PDF viewer: "3 / 18", and the number is a borderless field that shows its edge on hover and focus. --}}
                <label class="report-viewer-page">
                    <input type="text" class="report-viewer-page-input" inputmode="numeric" autocomplete="off" value="1" data-page-input aria-label="Page number" aria-describedby="report-viewer-page-total">
                    <span id="report-viewer-page-total"><span aria-hidden="true">/</span><span class="visually-hidden">of</span> <span data-page-total>1</span></span>
                </label>
                <span class="report-builder-toolbar-rule" aria-hidden="true"></span>
                <div class="report-viewer-zoom-group" role="group" aria-label="Zoom">
                    <button type="button" class="report-builder-back report-viewer-step" data-zoom-out data-bs-toggle="tooltip" data-bs-placement="bottom" data-bs-title="Zoom out" aria-label="Zoom out" aria-keyshortcuts="Control+Minus Meta+Minus">
                        <i class="bi bi-dash-lg" aria-hidden="true"></i>
                    </button>
                    <div class="dropdown">
                        <button type="button" class="report-viewer-zoom" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-haspopup="menu" aria-label="Zoom level" data-zoom-label>100%</button>
                        <div class="dropdown-menu" role="menu" aria-label="Zoom level">
                            @foreach (['fit', 50, 75, 100, 125, 150, 200] as $level)
                                <button type="button" @class(['dropdown-item', 'active' => $loop->first]) role="menuitemradio"
                                        aria-checked="{{ $loop->first ? 'true' : 'false' }}" data-zoom-level="{{ $level }}">{{ $level === 'fit' ? 'Fit width' : $level.'%' }}</button>
                            @endforeach
                        </div>
                    </div>
                    <button type="button" class="report-builder-back report-viewer-step" data-zoom-in data-bs-toggle="tooltip" data-bs-placement="bottom" data-bs-title="Zoom in" aria-label="Zoom in" aria-keyshortcuts="Control+Equal Meta+Equal">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
            <div class="report-builder-toolbar-actions">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-save-all hidden>Save all</button>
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
                <button type="button" class="btn btn-primary btn-sm report-builder-export" data-export-button @disabled(count($blocks) === 0) aria-label="Export PDF" aria-haspopup="dialog">
                    <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                    <span class="report-builder-export-label">Export PDF</span>
                </button>
            </div>
        </header>

        @include('reports.partials.canvas-styles')

        <div class="report-builder-workspace" data-outline-key="report-builder:outline-collapsed">
            <script>
                // Apply the saved pin before the grid's first paint, like the app sidebar.
                try {
                    const workspace = document.currentScript.parentElement;
                    workspace.classList.toggle('is-outline-collapsed', localStorage.getItem(workspace.dataset.outlineKey) === '1');
                } catch {}
            </script>
            {{-- Pinned, the list takes its column. Unpinned, a slim rail shows the pin and one tick per section; hovering or focusing it slides the list out over the canvas. --}}
            <aside class="report-builder-rail" id="report-builder-outline" aria-label="Report outline">
                <div class="report-outline-head">
                    <div class="report-outline-heading">
                        <span class="report-outline-title">Sections</span>
                        <span class="app-count" data-outline-count @if ($blocks === []) hidden @endif>{{ count($blocks) }}</span>
                    </div>
                    {{-- Placed like the app sidebar's pin: at the end of the header. --}}
                    <button type="button" class="report-outline-pin" data-outline-pin title="Pin sections open" aria-label="Pin sections open" aria-pressed="true">
                        <i class="bi bi-pin-angle report-outline-pin-off" aria-hidden="true"></i>
                        <i class="bi bi-pin-angle-fill report-outline-pin-on" aria-hidden="true"></i>
                    </button>
                </div>
                <div class="report-notice" data-list-notice hidden>
                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                    <div><span></span><small></small></div>
                    <button type="button" class="btn btn-outline-primary btn-sm" data-refresh-list>Refresh</button>
                </div>
                <div class="report-outline-scroll" data-report-outline>
                    @include('reports.partials.outline', ['blocks' => $blocks])
                </div>
                <div class="report-outline-foot">
                    <button type="button" class="btn btn-outline-primary btn-sm report-outline-add" data-add-toggle data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">
                        <i class="bi bi-plus-lg" aria-hidden="true"></i>
                        Add section
                    </button>
                    @include('reports.partials.add-section-menu')
                </div>
            </aside>

            <div class="report-builder-canvas" data-report-canvas tabindex="0" role="region" aria-label="Report canvas">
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

                <div class="report-notices">
                    <div class="report-notice" data-outdated-notice hidden>
                        <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                        <div><span></span><small></small></div>
                        <button type="button" class="btn btn-outline-primary btn-sm" data-refresh-section>Refresh section</button>
                    </div>
                    <div class="report-notice" data-updated-notice hidden>
                        <i class="bi bi-bell-fill" aria-hidden="true"></i>
                        <div>Updated since you last viewed it</div>
                        <button type="button" class="btn btn-outline-primary btn-sm" data-mark-viewed>Mark as viewed</button>
                    </div>
                    <div class="report-notice" data-merge-notice hidden>
                        <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                        <div>
                            Refreshed, with your edits on top<small></small>
                            <div class="report-notice-theirs report-scroll-frame" data-merge-theirs hidden>
                                <div class="report-scroll" role="group" aria-label="Their version" tabindex="0">
                                    <strong>Their version</strong>
                                    <dl></dl>
                                </div>
                            </div>
                        </div>
                        <button type="button" class="btn-close" data-close-merge aria-label="Dismiss refresh notice"></button>
                    </div>
                </div>
                <form id="report-block-editor-form" data-block-editor-form></form>

                <x-slot:footer>
                    <span class="report-save-status" data-section-status>All changes saved</span>
                    <button type="button" class="btn btn-outline-secondary" data-discard-section disabled>Discard changes</button>
                    <button type="button" class="btn btn-primary" data-save-section disabled>Save</button>
                </x-slot:footer>
            </x-form-drawer>
        </div>

        <dialog class="app-confirm-dialog app-confirm-dialog--primary report-export-dialog" data-export-dialog aria-labelledby="report-export-heading">
            <button type="button" class="btn-close app-confirm-close" data-export-cancel aria-label="Close"></button>
            <div class="app-confirm-body">
                <div data-export-check>
                    @include('reports.partials.export-check')
                </div>
            </div>
            <form method="POST" action="{{ route('agreements.report-builder.export', [$agreement, $report]) }}" class="app-confirm-actions" id="report-export-form" data-export-form>
                @csrf
                <input type="hidden" name="page_breaks" data-page-breaks value="{}">
                <p class="report-check-status" data-check-status role="status"></p>
                <button type="button" class="btn btn-outline-secondary" data-export-cancel autofocus>Cancel</button>
                <button type="submit" class="btn btn-primary" data-export-submit disabled>Export PDF</button>
            </form>
        </dialog>

        <div class="modal fade" id="report-settings-modal" tabindex="-1" aria-labelledby="report-settings-heading" aria-hidden="true"
             @if ($errors->hasAny(['title', 'period_start', 'period_end', 'settings', 'settings.*'])) data-open-on-load @endif>
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="report-settings-form" data-settings-form>
                    @csrf
                    <input type="hidden" name="version" value="{{ $report->version }}" data-report-version>
                    <div class="modal-header align-items-start">
                        <h5 class="modal-title" id="report-settings-heading">Report settings</h5>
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
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save settings</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    @vite('resources/js/report-builder.js')
@endpush
