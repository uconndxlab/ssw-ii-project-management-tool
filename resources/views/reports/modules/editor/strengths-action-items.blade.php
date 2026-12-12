@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
    $groups = $config['groups'];
    $usedProgramIds = collect($groups)->pluck('program_id')->filter()->map(fn ($id) => (int) $id)->all();
    $groupKeys = collect($groups)->pluck('key')->all();
@endphp

<div class="report-module-editor" data-strengths-editor>
    <x-form-field label="Heading" :for="$uid.'-heading'" name="config.heading">
        <input id="{{ $uid }}-heading" class="form-control" type="text" name="config[heading]" value="{{ $config['heading'] }}">
    </x-form-field>

    <div class="d-flex flex-wrap gap-2 mb-3">
        <button type="button" class="btn btn-sm btn-outline-primary" data-add-group data-group-key="system" data-group-label="System" @if (in_array('system', $groupKeys, true)) hidden @endif>Add System</button>
        @foreach ($data['available_programs'] as $program)
            <button type="button" class="btn btn-sm btn-outline-primary" data-add-group data-group-key="program-{{ $program->id }}" data-group-label="{{ $program->name }}" data-program-id="{{ $program->id }}" @if (in_array($program->id, $usedProgramIds, true)) hidden @endif>Add {{ $program->name }}</button>
        @endforeach
    </div>

    <div data-groups data-next-index="{{ count($groups) }}">
        @foreach ($groups as $index => $group)
            <fieldset class="border rounded p-3 mb-3" data-group data-group-key="{{ $group['key'] }}">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                    <h3 class="h6 mb-0">{{ $group['label'] }}</h3>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-remove-group>Remove group</button>
                </div>
                <input type="hidden" name="config[groups][{{ $index }}][key]" value="{{ $group['key'] }}">
                <input type="hidden" name="config[groups][{{ $index }}][program_id]" value="{{ $group['program_id'] }}">
                <x-form-field label="Group name" :for="$uid.'-group-'.$index" name="config.groups.{{ $index }}.label">
                    <input id="{{ $uid }}-group-{{ $index }}" class="form-control" type="text" name="config[groups][{{ $index }}][label]" value="{{ $group['label'] }}">
                </x-form-field>
                <div class="mb-3" data-bullet-list data-bullet-name="config[groups][{{ $index }}][strengths][]" data-bullet-label="Strength">
                    <div class="form-label">Strengths</div>
                    @foreach ($group['strengths'] as $item)
                        <div class="d-flex gap-2 mb-2" data-bullet-row>
                            <input class="form-control" type="text" name="config[groups][{{ $index }}][strengths][]" value="{{ $item }}" aria-label="Strength">
                            <button type="button" class="btn btn-sm btn-outline-danger" data-remove-bullet>Remove</button>
                        </div>
                    @endforeach
                    <button type="button" class="btn btn-sm btn-outline-primary" data-add-bullet>+ Add strength</button>
                </div>
                <div data-bullet-list data-bullet-name="config[groups][{{ $index }}][action_items][]" data-bullet-label="Action item">
                    <div class="form-label">Action items</div>
                    @foreach ($group['action_items'] as $item)
                        <div class="d-flex gap-2 mb-2" data-bullet-row>
                            <input class="form-control" type="text" name="config[groups][{{ $index }}][action_items][]" value="{{ $item }}" aria-label="Action item">
                            <button type="button" class="btn btn-sm btn-outline-danger" data-remove-bullet>Remove</button>
                        </div>
                    @endforeach
                    <button type="button" class="btn btn-sm btn-outline-primary" data-add-bullet>+ Add action item</button>
                </div>
            </fieldset>
        @endforeach
    </div>
</div>

