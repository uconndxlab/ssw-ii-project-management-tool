@php
    $config = $block['config'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-form-field label="Heading" :for="$uid.'-heading'" name="config.heading">
        <input id="{{ $uid }}-heading" class="form-control" type="text" name="config[heading]" value="{{ $config['heading'] }}">
    </x-form-field>

    <x-form-field label="Program model column" :for="$uid.'-model'" name="config.show_model_column" help="Automatic shows the column when more than one program is involved.">
        <select id="{{ $uid }}-model" class="form-select" name="config[show_model_column]">
            <option value="auto" @selected($config['show_model_column'] === 'auto')>Automatic</option>
            <option value="always" @selected($config['show_model_column'] === 'always')>Always</option>
            <option value="never" @selected($config['show_model_column'] === 'never')>Never</option>
        </select>
    </x-form-field>

    <x-form-options>
        <x-form-switch
            name="config[show_organizations]"
            :id="$uid.'-organizations'"
            label="Show organizations"
            :checked="$config['show_organizations']"
        />
    </x-form-options>
</div>
