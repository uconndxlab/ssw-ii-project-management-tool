@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-form-field label="Heading" :for="$uid.'-heading'" name="config.heading">
        <input id="{{ $uid }}-heading" class="form-control" type="text" name="config[heading]" value="{{ $config['heading'] }}">
    </x-form-field>

    <x-form-field label="Attendees field" :for="$uid.'-attendees'" name="config.attendees_field_id" help="Combined with internal staff when that option is on.">
        <select id="{{ $uid }}-attendees" class="form-select" name="config[attendees_field_id]">
            <option value="">None</option>
            @foreach ($data['available_logging_fields'] as $field)
                <option value="{{ $field['id'] }}" @selected((int) $config['attendees_field_id'] === (int) $field['id'])>{{ $field['name'] }}</option>
            @endforeach
        </select>
    </x-form-field>

    <x-form-field label="Summary field" :for="$uid.'-summary'" name="config.summary_field_id">
        <select id="{{ $uid }}-summary" class="form-select" name="config[summary_field_id]">
            <option value="">None</option>
            @foreach ($data['available_logging_fields'] as $field)
                <option value="{{ $field['id'] }}" @selected((int) $config['summary_field_id'] === (int) $field['id'])>{{ $field['name'] }}</option>
            @endforeach
        </select>
    </x-form-field>

    <x-form-field label="Additional logging fields" :for="$uid.'-extra'" name="config.extra_logging_field_ids" help="Non-empty answers are printed under each activity." group>
        @forelse ($data['available_logging_fields'] as $field)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="{{ $uid }}-field-{{ $field['id'] }}" name="config[extra_logging_field_ids][]" value="{{ $field['id'] }}" @checked(in_array($field['id'], $config['extra_logging_field_ids'], true))>
                <label class="form-check-label" for="{{ $uid }}-field-{{ $field['id'] }}">{{ $field['name'] }}</label>
            </div>
        @empty
            <p class="form-text mb-0">This agreement has no logging fields yet.</p>
        @endforelse
    </x-form-field>

    <x-form-options>
        <x-form-switch
            name="config[include_internal_staff_in_attendees]"
            :id="$uid.'-staff'"
            label="Include internal staff in attendees"
            :checked="$config['include_internal_staff_in_attendees']"
        />
    </x-form-options>
</div>
