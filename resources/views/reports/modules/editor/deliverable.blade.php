@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
    $agreement = $report->reportable;
    $start = $report->period_start ?? $agreement->start_date;
    $end = $report->period_end ?? $agreement->extension_end_date ?? $agreement->end_date;
    $range = collect([$start?->format('M j, Y'), $end?->format('M j, Y')])->filter()->implode(' – ');
@endphp

<div class="report-module-editor">
    <x-form-field label="Deliverable" :for="$uid.'-deliverable'" name="config.deliverable_id">
        <select id="{{ $uid }}-deliverable" class="form-select" name="config[deliverable_id]" data-deliverable-source>
            @forelse ($data['deliverable_options'] as $option)
                <option value="{{ $option['id'] }}" data-default-heading="{{ $option['heading'] }}" @selected((int) $config['deliverable_id'] === (int) $option['id'])>{{ $option['label'] }}</option>
            @empty
                <option value="">No active deliverable</option>
            @endforelse
        </select>
    </x-form-field>

    @include('reports.modules.editor.partials.default-text', ['field' => 'heading_override', 'label' => 'Heading', 'default' => $data['deliverable']['heading'] ?? $block['module']->label()])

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
            label="Include progress from before the start date"
            :checked="$config['show_previous']"
            class="mt-3"
        />
    </x-form-subsection>

    <x-form-options>
        <x-form-switch
            name="config[show_breakdown_rows]"
            :id="$uid.'-breakdown'"
            label="Show activity breakdown"
            :checked="$config['show_breakdown_rows']"
        />
    </x-form-options>
</div>
