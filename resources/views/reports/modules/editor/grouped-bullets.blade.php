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
    <x-report-editor-group title="Content" key="content">
        @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => $block['module']->label()])

        <div data-groups-field data-field-name="config.groups">
            <div class="form-label" id="{{ $uid }}-groups-label">{{ $nounLabel }} by program</div>
            <div class="report-bullet-groups" data-groups data-next-index="{{ count($groups) }}" role="group" aria-labelledby="{{ $uid }}-groups-label">
                @foreach ($groups as $index => $group)
                    @include('reports.modules.editor.partials.bullet-group', ['index' => $index, 'group' => $group])
                @endforeach
            </div>

            <div class="dropdown" data-add-group-menu @if ($addable->pluck('key')->diff($usedKeys)->isEmpty()) hidden @endif>
                <button type="button" class="report-bullet-group-add" data-bs-toggle="dropdown" aria-expanded="false" aria-haspopup="menu">
                    <i class="bi bi-plus-lg" aria-hidden="true"></i>
                    <span>Add a program list</span>                </button>
                <div class="dropdown-menu" role="menu">
                    @foreach ($addable as $option)
                        <button
                            type="button"
                            class="dropdown-item"
                            role="menuitem"
                            data-add-group="{{ $option['key'] }}"
                            @if (in_array($option['key'], $usedKeys, true)) hidden @endif
                        >{{ $option['label'] }}</button>
                    @endforeach
                </div>
            </div>

            @foreach ($addable as $option)
                <template data-group-template="{{ $option['key'] }}">
                    @include('reports.modules.editor.partials.bullet-group', [
                        'index' => '__INDEX__',
                        'group' => ['key' => $option['key'], 'label' => $option['label'], 'program_id' => $option['program_id'], 'items' => []],
                    ])
                </template>
            @endforeach
        </div>
    </x-report-editor-group>
</div>
