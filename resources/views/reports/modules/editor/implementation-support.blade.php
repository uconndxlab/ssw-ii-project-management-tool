@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-form-field label="Heading" :for="$uid.'-heading'" name="config.heading">
        <input id="{{ $uid }}-heading" class="form-control" type="text" name="config[heading]" value="{{ $config['heading'] }}">
    </x-form-field>

    <x-form-field label="Window start" :for="$uid.'-start'" name="config.window_start" :help="$data['agreement_window_hint']">
        <input id="{{ $uid }}-start" class="form-control" type="date" name="config[window_start]" value="{{ $config['window_start'] }}">
    </x-form-field>

    <x-form-field label="Window end" :for="$uid.'-end'" name="config.window_end">
        <input id="{{ $uid }}-end" class="form-control" type="date" name="config[window_end]" value="{{ $config['window_end'] }}">
    </x-form-field>

    <x-form-field label="Contact families" :for="$uid.'-families'" name="config.contact_family_ids" help="Leave all unchecked to include every family in the window." group>
        @forelse ($data['available_families'] as $family)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="{{ $uid }}-family-{{ $family->id }}" name="config[contact_family_ids][]" value="{{ $family->id }}" @checked(in_array($family->id, $config['contact_family_ids'], true))>
                <label class="form-check-label" for="{{ $uid }}-family-{{ $family->id }}">{{ $family->name }}</label>
            </div>
        @empty
            <p class="form-text mb-0">This agreement has no contact families on its activities yet.</p>
        @endforelse
    </x-form-field>

    <x-form-options>
        <x-form-switch
            name="config[show_activity_types]"
            :id="$uid.'-types'"
            label="Show activity types"
            :checked="$config['show_activity_types']"
        />
    </x-form-options>
</div>
