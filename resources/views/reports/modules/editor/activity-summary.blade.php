@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
    $agreement = $report->reportable;
    $start = $report->period_start ?? $agreement->start_date;
    $end = $report->period_end ?? $agreement->extension_end_date ?? $agreement->end_date;
    $range = collect([$start?->format('M j, Y'), $end?->format('M j, Y')])->filter()->implode(' – ');
    $choices = [
        'group_by' => [
            'label' => 'Rows',
            'options' => [
                'family_type' => 'Families and activity types',
                'family' => 'Families only',
                'activity_type' => 'Activity types only',
            ],
        ],
        'measure' => [
            'label' => 'Measure',
            'options' => [
                'count' => 'Completions',
                'observed_hours' => 'Observed hours',
                'allotted_hours' => 'Allotted hours',
                'allotted_days' => 'Allotted days',
            ],
        ],
    ];
@endphp

<div class="report-module-editor">
    @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => \App\Support\Reports\Modules\ActivitySummaryModule::DEFAULT_HEADING])

    @include('reports.modules.editor.partials.checklist', [
        'field' => 'activity_type_ids',
        'label' => 'Activity types',
        'options' => $data['available_activity_types'],
        'groups' => $data['activity_families'],
        'empty' => 'This agreement has no activity types yet.',
    ])
    <div data-editor-notice aria-live="polite">
        @include('reports.modules.editor.partials.activity-summary-notice')
    </div>

    <x-form-subsection title="Table" class="mt-4">
        @foreach ($choices as $field => $choice)
            <x-form-field group :label="$choice['label']" :name="'config.'.$field">
                @foreach ($choice['options'] as $value => $label)
                    <div class="form-check">
                        <input class="form-check-input" type="radio" id="{{ $uid }}-{{ $field }}-{{ $value }}" name="config[{{ $field }}]" value="{{ $value }}" @checked($config[$field] === $value)>
                        <label class="form-check-label" for="{{ $uid }}-{{ $field }}-{{ $value }}">{{ $label }}</label>
                    </div>
                @endforeach
            </x-form-field>
        @endforeach
    </x-form-subsection>

    <x-form-subsection title="Reporting window" class="mt-4" data-default-group>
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
        <x-form-switch
            name="config[show_previous]"
            :id="$uid.'-previous'"
            label="Show progress from before this window"
            :checked="$config['show_previous']"
            class="mt-3"
        />
    </x-form-subsection>
</div>
