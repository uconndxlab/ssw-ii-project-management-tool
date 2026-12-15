@php
    $config = $block['config'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => $block['module']->label()])

    <x-form-options>
        <x-form-switch
            name="config[show_model_column]"
            :id="$uid.'-model'"
            label="Show program model column"
            :checked="$config['show_model_column']"
        />
        <x-form-switch
            name="config[show_organizations]"
            :id="$uid.'-organizations'"
            label="Show organizations"
            :checked="$config['show_organizations']"
        />
    </x-form-options>
</div>
