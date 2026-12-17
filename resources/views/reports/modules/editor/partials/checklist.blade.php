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
                    {{-- With groups, each group heading ticks or unticks its own options; it is not saved itself. --}}
                    @foreach ($groups ?? [['id' => null, 'name' => null]] as $group)
                        @php($members = $group['id'] === null ? $options : array_filter($options, fn (array $option): bool => $option['group'] === $group['id']))
                        @if ($group['id'] !== null)
                            <label class="report-checklist-group">
                                <input class="form-check-input" type="checkbox" data-checklist-group="{{ $group['id'] }}" @checked(array_diff(array_column($members, 'id'), $selected) === [])>
                                {{ $group['name'] }}
                            </label>
                        @endif
                        @foreach ($members as $option)
                            <label @if ($group['id'] !== null) class="report-checklist-member" data-option-group="{{ $group['id'] }}" @endif>
                                <input class="form-check-input" type="checkbox" name="{{ $inputName }}[]" value="{{ $option['id'] }}" @checked(in_array($option['id'], $selected, true))>
                                {{ $option['name'] }}
                            </label>
                        @endforeach
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</x-form-field>
