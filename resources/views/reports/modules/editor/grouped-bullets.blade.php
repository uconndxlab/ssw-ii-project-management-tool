@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
    $groups = $config['groups'];
    $noun = $data['item_noun'];
    $nounPlural = \Illuminate\Support\Str::plural($noun);
    $nounLabel = \Illuminate\Support\Str::ucfirst($nounPlural);
    $usedKeys = collect($groups)->pluck('key')->all();
    $addable = collect([['key' => 'system', 'label' => 'System', 'program_id' => null]])
        ->merge(collect($data['available_programs'])->map(fn ($program) => ['key' => 'program-'.$program->id, 'label' => $program->name, 'program_id' => $program->id]));
@endphp

<div class="report-module-editor" data-grouped-bullets-editor>
    @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => $block['module']->label()])

    <div class="form-subsections" data-groups data-next-index="{{ count($groups) }}">
        @foreach ($groups as $index => $group)
            @include('reports.modules.editor.partials.bullet-group', ['index' => $index, 'group' => $group])
        @endforeach
    </div>

    <div class="d-flex flex-wrap gap-2 mt-3">
        @foreach ($addable as $option)
            <button
                type="button"
                class="btn btn-sm btn-outline-primary"
                data-add-group="{{ $option['key'] }}"
                @if (in_array($option['key'], $usedKeys, true)) hidden @endif
            ><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>{{ $option['label'] }}</button>
            <template data-group-template="{{ $option['key'] }}">
                @include('reports.modules.editor.partials.bullet-group', [
                    'index' => '__INDEX__',
                    'group' => ['key' => $option['key'], 'label' => $option['label'], 'program_id' => $option['program_id'], 'items' => []],
                ])
            </template>
        @endforeach
    </div>
</div>
