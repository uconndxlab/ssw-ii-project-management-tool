@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-report-editor-group title="Content" key="content">
        @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => $block['module']->label()])

        <x-form-field label="Year" :for="$uid.'-year'" name="config.year">
            <input id="{{ $uid }}-year" class="form-control" type="number" min="1900" max="2200" name="config[year]" value="{{ $config['year'] }}">
        </x-form-field>

        @include('reports.modules.editor.partials.checklist', [
            'field' => 'certificate_ids',
            'label' => 'Certificates',
            'options' => $data['available_certificates'],
            'empty' => 'This agreement has no certificates on its roster yet.',
        ])

        @include('reports.modules.editor.partials.checklist', [
            'field' => 'candidate_ids',
            'label' => 'Candidates',
            'options' => $data['available_candidates'],
            'empty' => 'This agreement has no certification candidates yet.',
        ])

        <x-form-field label="Candidates per row" :for="$uid.'-per-page'" name="config.candidates_per_page">
            <select id="{{ $uid }}-per-page" class="form-select" name="config[candidates_per_page]">
                @foreach ([1, 2, 3] as $count)
                    <option value="{{ $count }}" @selected((int) $config['candidates_per_page'] === $count)>{{ $count }}</option>
                @endforeach
            </select>
        </x-form-field>
    </x-report-editor-group>
</div>
