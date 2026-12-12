@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
    $sources = [
        'national_coaches' => 'National coaches',
        'activity_deliverers' => 'Activity deliverers',
        'principal_investigators' => 'Principal investigators',
        'agreement_staff' => 'Agreement staff',
        'custom' => 'Custom list',
    ];
@endphp

<div class="report-module-editor">
    <x-form-field label="Agreement title" :for="$uid.'-title'" name="config.agreement_title">
        <input id="{{ $uid }}-title" class="form-control" type="text" name="config[agreement_title]" value="{{ $config['agreement_title'] }}">
    </x-form-field>

    <x-form-field label="Subtitle" :for="$uid.'-subtitle'" name="config.subtitle">
        <input id="{{ $uid }}-subtitle" class="form-control" type="text" name="config[subtitle]" value="{{ $config['subtitle'] }}">
    </x-form-field>

    <x-form-field label="Reporting period" :for="$uid.'-period'" name="config.period_label_override" help="Leave blank to use the report dates.">
        <input id="{{ $uid }}-period" class="form-control" type="text" name="config[period_label_override]" value="{{ $config['period_label_override'] }}" placeholder="{{ $data['period_label'] }}">
    </x-form-field>

    <x-form-field label="People heading" :for="$uid.'-people-heading'" name="config.people_heading">
        <input id="{{ $uid }}-people-heading" class="form-control" type="text" name="config[people_heading]" value="{{ $config['people_heading'] }}">
    </x-form-field>

    <x-form-field label="People source" :for="$uid.'-source'" name="config.people_source" :help="$data['resolved_source_note']">
        <select id="{{ $uid }}-source" class="form-select" name="config[people_source]">
            @foreach ($sources as $value => $label)
                <option value="{{ $value }}" @selected($config['people_source'] === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </x-form-field>

    @if ($data['people'] !== [])
        <p class="form-text">Currently shows {{ implode(', ', $data['people']) }}.</p>
    @endif

    <x-form-field label="Selected people" :for="$uid.'-people'" name="config.selected_user_ids" help="Choose people to replace the source list. Leave this blank to use the source.">
        <select id="{{ $uid }}-people" class="form-select" name="config[selected_user_ids][]" multiple size="6">
            @foreach ($data['available_users'] as $user)
                <option value="{{ $user->id }}" @selected(in_array($user->id, $config['selected_user_ids'], true))>{{ $user->name }}</option>
            @endforeach
        </select>
    </x-form-field>

    <x-form-field label="Additional names" :for="$uid.'-custom'" name="config.custom_people" help="One name per line. These are added after the selected people.">
        <textarea id="{{ $uid }}-custom" class="form-control" name="config[custom_people]" rows="3">{{ implode("\n", $config['custom_people']) }}</textarea>
    </x-form-field>

    <x-form-options>
        <x-form-switch
            name="config[show_program_badges]"
            :id="$uid.'-badges'"
            label="Show program badges"
            :checked="$config['show_program_badges']"
        />
    </x-form-options>
</div>
