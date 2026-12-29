@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
    $agreement = $report->reportable;
    $start = $report->period_start ?? $agreement->start_date;
    $end = $report->period_end ?? $agreement->extension_end_date ?? $agreement->end_date;
    $range = collect([$start?->format('M j, Y'), $end?->format('M j, Y')])->filter()->implode(' – ');
    $measures = [
        'count' => 'Completions',
        'observed_hours' => 'Observed hours',
        'allotted_hours' => 'Allotted hours',
        'allotted_days' => 'Allotted days',
    ];
    $levels = ['Families only', 'Families and activity types'];
    if ($data['available_sub_activities'] !== []) {
        $levels[] = 'Families, activity types, and sub-activities';
    }
@endphp

<div class="report-module-editor">
    <x-report-editor-group title="Content" key="content">
        @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => \App\Support\Reports\Modules\CustomDeliverableModule::DEFAULT_HEADING])

        <x-form-switch
            name="config[show_date_range]"
            :id="$uid.'-date-range'"
            label="Show date range under the heading"
            :checked="$config['show_date_range']"
        />

        @if ($data['available_activity_types'] !== [])
            {{-- Not saved: it decides which rows are listed below, and only listed rows are saved. --}}
            <x-form-field group label="Level of detail" data-checklist-detail>
                @foreach ($levels as $value => $label)
                    <div class="form-check">
                        <input class="form-check-input" type="radio" id="{{ $uid }}-detail-{{ $value }}" name="row_detail" value="{{ $value }}">
                        <label class="form-check-label" for="{{ $uid }}-detail-{{ $value }}">{{ $label }}</label>
                    </div>
                @endforeach
            </x-form-field>
        @endif

        @include('reports.modules.editor.partials.checklist', [
            'field' => 'activity_type_ids',
            'label' => 'Rows',
            'options' => $data['available_activity_types'],
            'groups' => $data['activity_families'],
            'children' => $data['available_sub_activities'],
            'empty' => 'This agreement has no activity types yet.',
        ])

        <x-form-field group label="Measure" name="config.measure">
            @foreach ($measures as $value => $label)
                <div class="form-check">
                    <input class="form-check-input" type="radio" id="{{ $uid }}-measure-{{ $value }}" name="config[measure]" value="{{ $value }}" @checked($config['measure'] === $value)>
                    <label class="form-check-label" for="{{ $uid }}-measure-{{ $value }}">{{ $label }}</label>
                </div>
            @endforeach
        </x-form-field>
    </x-report-editor-group>

    <x-report-editor-group title="Period" key="period" data-default-group>
        <div data-field-name="config.period">
            <div class="row g-2">
                <div class="col-6">
                    <x-form-field label="Start" :for="$uid.'-start'" name="config.window_start" class="mb-0">
                        <input id="{{ $uid }}-start" class="form-control" type="date" name="config[window_start]" value="{{ $config['window_start'] ?: $start?->toDateString() }}" data-default-value="{{ $start?->toDateString() }}" aria-describedby="{{ $uid }}-window-help">
                    </x-form-field>
                </div>
                <div class="col-6">
                    <x-form-field label="End" :for="$uid.'-end'" name="config.window_end" class="mb-0">
                        <input id="{{ $uid }}-end" class="form-control" type="date" name="config[window_end]" value="{{ $config['window_end'] ?: $end?->toDateString() }}" data-default-value="{{ $end?->toDateString() }}" aria-describedby="{{ $uid }}-window-help">
                    </x-form-field>
                </div>
            </div>
            <div class="form-text" id="{{ $uid }}-window-help">
                Default: {{ $range ?: 'Dates not set' }}
                <span data-reset-note hidden>· <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-reset-default>Reset</button></span>
            </div>
        </div>

        <x-form-switch
            name="config[show_previous]"
            :id="$uid.'-previous'"
            label="Include progress from before the start date"
            :checked="$config['show_previous']"
        />
    </x-report-editor-group>
</div>
