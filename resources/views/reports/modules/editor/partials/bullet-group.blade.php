@php
    $groupId = $uid.'-group-'.$index;
    $rows = collect($group['items'])->map(fn (string $item, int $row) => ['row_key' => 'row-'.$row, 'value' => $item])->all();
@endphp

<div class="repeater repeater-row-card report-bullet-group" data-group="{{ $group['key'] }}" data-field-name="config.groups.{{ $group['key'] }}">
    <div class="report-bullet-group-header">
        <span class="report-bullet-group-name">{{ $group['label'] }}</span>
        <button
            type="button"
            class="repeater-icon-btn repeater-icon-btn-danger"
            data-remove-group
            data-bs-toggle="tooltip"
            data-bs-title="Remove {{ $group['label'] }}"
            aria-label="Remove {{ $group['label'] }}"
        ><i class="bi bi-trash3" aria-hidden="true"></i></button>
    </div>

    <input type="hidden" name="config[groups][{{ $index }}][key]" value="{{ $group['key'] }}">
    <input type="hidden" name="config[groups][{{ $index }}][program_id]" value="{{ $group['program_id'] }}">
    <input type="hidden" name="config[groups][{{ $index }}][label]" value="{{ $group['label'] }}">

    <div class="report-bullet-group-body">
        <x-inline-string-list
            :list-id="$groupId.'-items'"
            name="config[groups][{{ $index }}][items]"
            :rows="$rows"
            :label="$nounLabel.' for '.$group['label']"
            hide-label
            :add-button-text="'Add '.$noun"
            :empty-message="'Nothing listed for '.$group['label'].' yet.'"
            :input-placeholder="\Illuminate\Support\Str::ucfirst($noun)"
        />
    </div>
</div>
