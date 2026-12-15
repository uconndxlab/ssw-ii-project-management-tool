@php
    $groupId = $uid.'-group-'.$index;
    $rows = collect($group['items'])->map(fn (string $item, int $row) => ['row_key' => 'row-'.$row, 'value' => $item])->all();
@endphp

<x-form-subsection :title="$group['label']" data-group="{{ $group['key'] }}">
    <x-slot:meta>
        <button
            type="button"
            class="repeater-icon-btn repeater-icon-btn-danger"
            data-remove-group
            data-bs-toggle="tooltip"
            data-bs-title="Remove {{ $group['label'] }}"
            aria-label="Remove {{ $group['label'] }}"
        ><i class="bi bi-trash3" aria-hidden="true"></i></button>
    </x-slot:meta>

    <input type="hidden" name="config[groups][{{ $index }}][key]" value="{{ $group['key'] }}">
    <input type="hidden" name="config[groups][{{ $index }}][program_id]" value="{{ $group['program_id'] }}">
    <input type="hidden" name="config[groups][{{ $index }}][label]" value="{{ $group['label'] }}">

    <x-inline-string-list
        :list-id="$groupId.'-items'"
        name="config[groups][{{ $index }}][items]"
        :rows="$rows"
        :label="$nounLabel"
        hide-label
        :add-button-text="'Add '.$noun"
        :empty-message="'No '.$nounPlural.' yet.'"
        :input-placeholder="\Illuminate\Support\Str::ucfirst($noun)"
    />
</x-form-subsection>
