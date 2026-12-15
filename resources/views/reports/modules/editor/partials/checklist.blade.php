@php
    $selected = $config[$field] ?? [];
    $inputName = $name ?? 'config['.$field.']';
    $count = count($selected);
@endphp

<x-form-field group :for="$uid.'-'.$field" :name="$name ?? 'config.'.$field" class="report-checklist" data-checklist>
    <x-slot:label>
        {{ $label }}
        <span class="small fw-normal text-muted" data-checklist-count aria-live="polite">{{ $count }} of {{ count($options) }}</span>
    </x-slot:label>
    @if ($options === [])
        <p class="form-text mb-0">{{ $empty }}</p>
    @else
        <div class="report-checklist-box">
            <label class="report-checklist-all">
                <input class="form-check-input" type="checkbox" data-checklist-all @checked($count === count($options))>
                All {{ $allLabel ?? strtolower($label) }}
            </label>
            <div class="report-scroll-frame">
                <div class="report-checklist-options report-scroll">
                    @foreach ($options as $option)
                        <label>
                            <input class="form-check-input" type="checkbox" name="{{ $inputName }}[]" value="{{ $option['id'] }}" @checked(in_array($option['id'], $selected, true))>
                            {{ $option['name'] }}
                        </label>
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</x-form-field>
