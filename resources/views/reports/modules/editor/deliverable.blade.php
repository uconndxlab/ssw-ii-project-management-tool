@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-form-field label="Deliverable" :for="$uid.'-deliverable'" name="config.deliverable_id">
        <select id="{{ $uid }}-deliverable" class="form-select" name="config[deliverable_id]">
            @forelse ($data['deliverable_options'] as $option)
                <option value="{{ $option['id'] }}" @selected((int) $config['deliverable_id'] === (int) $option['id'])>{{ $option['label'] }}</option>
            @empty
                <option value="">No active deliverable</option>
            @endforelse
        </select>
    </x-form-field>

    <x-form-field label="Heading" :for="$uid.'-heading'" name="config.heading_override" help="Leave blank to use the deliverable name.">
        <input id="{{ $uid }}-heading" class="form-control" type="text" name="config[heading_override]" value="{{ $config['heading_override'] }}">
    </x-form-field>

    <x-form-field label="Window start" :for="$uid.'-start'" name="config.window_start" :help="$data['agreement_window_hint']">
        <input id="{{ $uid }}-start" class="form-control" type="date" name="config[window_start]" value="{{ $config['window_start'] }}">
    </x-form-field>

    <x-form-field label="Window end" :for="$uid.'-end'" name="config.window_end">
        <input id="{{ $uid }}-end" class="form-control" type="date" name="config[window_end]" value="{{ $config['window_end'] }}">
    </x-form-field>

    <x-form-options>
        <x-form-switch
            name="config[show_breakdown_rows]"
            :id="$uid.'-breakdown'"
            label="Show activity breakdown"
            :checked="$config['show_breakdown_rows']"
        />
    </x-form-options>
</div>
