@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-form-field label="Heading" :for="$uid.'-heading'" name="config.heading">
        <input id="{{ $uid }}-heading" class="form-control" type="text" name="config[heading]" value="{{ $config['heading'] }}">
    </x-form-field>

    <x-form-field label="Activity types" :for="$uid.'-types'" name="config.activity_type_ids" help="Leave all unchecked to include every activity type linked to a provider in this period." group>
        @forelse ($data['available_activity_types'] as $type)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="{{ $uid }}-type-{{ $type['id'] }}" name="config[activity_type_ids][]" value="{{ $type['id'] }}" @checked(in_array($type['id'], $config['activity_type_ids'], true))>
                <label class="form-check-label" for="{{ $uid }}-type-{{ $type['id'] }}">{{ $type['name'] }}</label>
            </div>
        @empty
            <p class="form-text mb-0">This agreement has no activity types yet.</p>
        @endforelse
    </x-form-field>

    <x-form-options>
        <x-form-switch
            name="config[include_cancelled_column]"
            :id="$uid.'-cancelled'"
            label="Show cancelled column"
            :checked="$config['include_cancelled_column']"
        />
        <x-form-field label="Cancelled column label" :for="$uid.'-cancelled-label'" name="config.cancelled_column_label">
            <input id="{{ $uid }}-cancelled-label" class="form-control" type="text" name="config[cancelled_column_label]" value="{{ $config['cancelled_column_label'] }}">
        </x-form-field>
        <x-form-switch
            name="config[show_end_date_column]"
            :id="$uid.'-end-date'"
            label="Show end date column"
            :checked="$config['show_end_date_column']"
        />
        <x-form-field label="End date sublabel" :for="$uid.'-end-sublabel'" name="config.end_date_column_sublabel">
            <input id="{{ $uid }}-end-sublabel" class="form-control" type="text" name="config[end_date_column_sublabel]" value="{{ $config['end_date_column_sublabel'] }}">
        </x-form-field>
        <x-form-switch
            name="config[include_empty_organizations]"
            :id="$uid.'-empty'"
            label="Include organizations with no contacts"
            :checked="$config['include_empty_organizations']"
        />
    </x-form-options>

    <x-form-field label="Organization end dates" :for="$uid.'-end-dates'" name="config.organization_end_dates" help="Shown in the end date column. Free text, such as a month or a full date." group>
        @forelse ($data['organization_options'] as $organization)
            <label class="form-label" for="{{ $uid }}-org-end-{{ $organization['id'] }}">{{ $organization['name'] }}</label>
            <input id="{{ $uid }}-org-end-{{ $organization['id'] }}" class="form-control mb-2" type="text" name="config[organization_end_dates][{{ $organization['id'] }}]" value="{{ $organization['end_date'] }}">
        @empty
            <p class="form-text mb-0">This agreement has no provider organizations yet.</p>
        @endforelse
    </x-form-field>
</div>
