{{-- Lives outside #agreement-reports so an htmx table refresh never replaces it while open. --}}
@can('create', [\App\Models\Report::class, $agreement])
    @php
        [$start, $end] = \App\Models\Report::defaultReportingPeriodForAgreement($agreement);
        $settings = \App\Models\Report::defaultSettings();
        $newReport = new \App\Models\Report(['period_start' => $start, 'period_end' => $end]);
        $newReport->setRelation('reportable', $agreement);
        $modules = app(\App\Support\Reports\ReportModuleRegistry::class)
            ->starterModules(\App\Support\Reports\ReportContext::fromReport($newReport));
        $hasReportErrors = $errors->hasAny(['title', 'period_start', 'period_end', 'settings', 'settings.*', 'sections', 'sections.*']);
        $selectedSections = $hasReportErrors ? (array) old('sections', []) : $modules->except('custom_deliverable')->keys()->all();
        // A malformed submission (e.g. title[]=x) flashes an array; redisplay only strings.
        $oldText = fn (string $key, ?string $default): ?string => is_string($value = old($key, $default)) ? $value : $default;
    @endphp
    <div class="modal fade" id="report-new-modal" tabindex="-1" aria-labelledby="report-new-heading" aria-hidden="true"
         @if ($hasReportErrors) data-open-on-load @endif>
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <form class="modal-content" method="POST" action="{{ route('agreements.report-builder.store', $agreement) }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="report-new-heading">New report</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    @if ($hasReportErrors)
                        <x-form-errors />
                    @endif
                    <x-form-field label="Title" for="report-new-title" name="title" required>
                        <input id="report-new-title" class="form-control" type="text" name="title" value="{{ $oldText('title', $agreement->name) }}" maxlength="255" required>
                    </x-form-field>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <x-form-field label="Period start" for="report-new-period-start" name="period_start">
                                <input id="report-new-period-start" class="form-control" type="date" name="period_start" value="{{ $oldText('period_start', $start?->toDateString()) }}">
                            </x-form-field>
                        </div>
                        <div class="col-md-6">
                            <x-form-field label="Period end" for="report-new-period-end" name="period_end">
                                <input id="report-new-period-end" class="form-control" type="date" name="period_end" value="{{ $oldText('period_end', $end?->toDateString()) }}">
                            </x-form-field>
                        </div>
                    </div>
                    <x-form-options>
                        <x-form-switch name="settings[include_internal_only]" label="Include internal-only activities" :checked="old('settings.include_internal_only', ! $settings['exclude_internal_only'])" />
                        <x-form-switch name="settings[include_cancelled]" label="Include cancelled activities" :checked="old('settings.include_cancelled', ! $settings['exclude_cancelled'])" />
                        <x-form-switch name="settings[include_not_yet_complete]" label="Include activities that are not yet complete" :checked="old('settings.include_not_yet_complete', ! $settings['exclude_not_yet_complete'])" />
                    </x-form-options>
                    @include('reports.modules.editor.partials.checklist', [
                        'uid' => 'report-new',
                        'field' => 'sections',
                        'name' => 'sections',
                        'label' => 'Sections',
                        'options' => $modules->map(fn ($module) => ['id' => $module->key(), 'name' => $module->label()])->values()->all(),
                        'config' => ['sections' => $selectedSections],
                    ])
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary" data-busy-label="Creating…">Start building</button>
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    @push('scripts')
        @vite('resources/js/report-builder.js')
    @endpush
@endcan
