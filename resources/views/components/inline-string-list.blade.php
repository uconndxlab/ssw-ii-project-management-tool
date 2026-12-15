@props([
    'listId',
    'name',
    'rows' => [],
    'label' => null,
    'hideLabel' => false,
    'required' => false,
    'addButtonText' => 'Add Item',
    'emptyMessage' => 'None added yet.',
    'suggestions' => [],
    'inputPlaceholder' => 'Enter a value…',
    'valueField' => 'value',
])

@php
    $normalizedRows = collect($rows)
        ->filter(fn ($row) => is_array($row))
        ->map(function ($row, $index) {
            $rowKey = (string) ($row['row_key'] ?? ('row-' . $index));

            return [
                'row_key' => $rowKey,
                'id' => (string) ($row['id'] ?? ''),
                'value' => (string) ($row['value'] ?? $row['label'] ?? ''),
                '_delete' => !empty($row['_delete']) ? '1' : '0',
            ];
        })
        ->values();

    $suggestions = collect($suggestions)
        ->filter(fn ($value) => filled($value))
        ->map(fn ($value) => (string) $value)
        ->unique()
        ->values();

    $errorMessages = collect($errors->get($name))
        ->flatten()
        ->merge(collect($errors->get($name . '.*.value'))->flatten())
        ->merge(collect($errors->get($name . '.*.label'))->flatten())
        ->unique()
        ->values();

    $datalistId = $listId . '-suggestions';
    $visibleRows = $normalizedRows->where('_delete', '0');
@endphp

<div id="{{ $listId }}"
     class="inline-string-list repeater repeater--nested"
     data-inline-string-list
     data-name="{{ $name }}"
     data-value-field="{{ $valueField }}"
     data-input-placeholder="{{ $inputPlaceholder }}"
     data-empty-message="{{ $emptyMessage }}"
     data-datalist-id="{{ $suggestions->isNotEmpty() ? $datalistId : '' }}">
    @if($label)
        <label id="{{ $listId }}-label" @class(['form-label', 'required-label' => $required, 'visually-hidden' => $hideLabel])>{{ $label }}</label>
    @endif

    <div class="d-grid gap-2" data-inline-string-rows>
        @foreach($normalizedRows as $row)
            @php($removeLabel = 'Remove '.(filled($row['value']) ? trim($row['value']) : 'item'))
            <div class="{{ $row['_delete'] === '1' ? 'd-none' : '' }}" data-inline-string-row="{{ $row['row_key'] }}">
                @if($row['id'] !== '')
                    <input type="hidden" name="{{ $name }}[{{ $row['row_key'] }}][id]" value="{{ $row['id'] }}">
                @endif
                <input type="hidden" name="{{ $name }}[{{ $row['row_key'] }}][_delete]" value="{{ $row['_delete'] }}" data-inline-string-delete>
                <div class="d-flex align-items-center gap-2">
                    <input type="text"
                           class="form-control @if($errorMessages->isNotEmpty()) is-invalid @endif"
                           name="{{ $name }}[{{ $row['row_key'] }}][{{ $valueField }}]"
                           value="{{ $row['value'] }}"
                           placeholder="{{ $inputPlaceholder }}"
                           @if($suggestions->isNotEmpty()) list="{{ $datalistId }}" @endif
                           @if($label) aria-labelledby="{{ $listId }}-label" @endif
                           data-inline-string-input>
                    <button type="button"
                            class="repeater-icon-btn repeater-icon-btn-danger flex-shrink-0"
                            aria-label="{{ $removeLabel }}"
                            title="{{ $removeLabel }}"
                            data-inline-string-remove>
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                    </button>
                </div>
            </div>
        @endforeach
    </div>

    <div class="text-muted small mt-2 {{ $visibleRows->isNotEmpty() ? 'd-none' : '' }}" data-inline-string-empty>
        {{ $emptyMessage }}
    </div>

    <button type="button" class="repeater-add mt-2" data-inline-string-add>
        <i class="bi bi-plus-lg" aria-hidden="true"></i>
        <span>{{ $addButtonText }}</span>
    </button>

    @if($errorMessages->isNotEmpty())
        @foreach($errorMessages as $message)
            <div class="text-danger small mt-1">{{ $message }}</div>
        @endforeach
    @endif

    @if($suggestions->isNotEmpty())
        <datalist id="{{ $datalistId }}">
            @foreach($suggestions as $suggestion)
                <option value="{{ $suggestion }}"></option>
            @endforeach
        </datalist>
    @endif
</div>
