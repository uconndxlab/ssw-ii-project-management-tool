@php
    $config = $block['config'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-report-editor-group title="Content" key="content">
        @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => $block['module']->label()])

        @include('reports.modules.editor.partials.checklist', [
            'field' => 'columns',
            'label' => 'Columns',
            'switches' => true,
            'options' => [
                ['id' => 'show_deliverable', 'name' => 'Deliverable'],
                ['id' => 'show_contact', 'name' => 'Contact'],
                ['id' => 'show_organizations', 'name' => 'Organizations'],
                ['id' => 'show_model_column', 'name' => 'Model'],
            ],
            'help' => 'The date column always prints.',
        ])

        <x-form-switch
            name="config[mark_cancelled]"
            :id="$uid.'-cancelled'"
            label="Mark cancelled activities"
            :help="$block['data']['includes_cancelled'] ? null : 'This report leaves out cancelled activities. Include them in Report settings.'"
            :checked="$config['mark_cancelled']"
        />
    </x-report-editor-group>
</div>
