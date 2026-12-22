@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-report-editor-group title="Content" key="content">
        @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => $block['module']->label()])

        <x-form-field label="Attendees field" :for="$uid.'-attendees'" name="config.attendees_field_id">
            <select id="{{ $uid }}-attendees" class="form-select" name="config[attendees_field_id]">
                <option value="">None</option>
                @foreach ($data['available_logging_fields'] as $field)
                    <option value="{{ $field['id'] }}" @selected((int) $config['attendees_field_id'] === (int) $field['id'])>{{ $field['name'] }}</option>
                @endforeach
            </select>
        </x-form-field>

        <x-form-switch
            name="config[include_internal_staff_in_attendees]"
            :id="$uid.'-staff'"
            label="Include internal staff in attendees"
            :checked="$config['include_internal_staff_in_attendees']"
        />

        <x-form-field label="Summary field" :for="$uid.'-summary'" name="config.summary_field_id">
            <select id="{{ $uid }}-summary" class="form-select" name="config[summary_field_id]">
                <option value="">None</option>
                @foreach ($data['available_logging_fields'] as $field)
                    <option value="{{ $field['id'] }}" @selected((int) $config['summary_field_id'] === (int) $field['id'])>{{ $field['name'] }}</option>
                @endforeach
            </select>
        </x-form-field>

        @include('reports.modules.editor.partials.checklist', [
            'field' => 'extra_logging_field_ids',
            'label' => 'Additional logging fields',
            'options' => $data['available_logging_fields'],
            'empty' => 'This agreement has no logging fields yet.',
        ])
    </x-report-editor-group>
</div>
