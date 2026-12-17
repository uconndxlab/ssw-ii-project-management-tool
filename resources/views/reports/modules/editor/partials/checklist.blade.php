@php
    $selected = $config[$field] ?? [];
    $inputName = $name ?? 'config['.$field.']';
    $selectedFamilies = isset($groups) ? $config['activity_family_ids'] : [];
    $count = count($selected) + count($selectedFamilies);
    $total = count($options) + count($groups ?? []);
@endphp

<x-form-field group :for="$uid.'-'.$field" :name="$name ?? 'config.'.$field" class="report-checklist" data-checklist>
    <x-slot:label>
        {{ $label }}
        <span class="small fw-normal text-muted" data-checklist-count aria-live="polite">{{ $count }} of {{ $total }}</span>
    </x-slot:label>
    @if ($options === [])
        <p class="form-text mb-0">{{ $empty }}</p>
    @else
        <div class="report-checklist-box">
            <label class="report-checklist-all">
                <input class="form-check-input" type="checkbox" data-checklist-all @checked($count === $total)>
                All {{ $allLabel ?? strtolower($label) }}
            </label>
            <div class="report-scroll-frame">
                <div class="report-checklist-options report-scroll">
                    @foreach ($groups ?? [['id' => null, 'name' => null]] as $group)
                        @php($members = $group['id'] === null ? $options : array_filter($options, fn (array $option): bool => $option['group'] === $group['id']))
                        @if ($group['id'] !== null)
                            <label class="report-checklist-group">
                                <input class="form-check-input" type="checkbox" name="config[activity_family_ids][]" value="{{ $group['id'] }}" @checked(in_array((int) $group['id'], $selectedFamilies, true))>
                                {{ $group['name'] }}
                            </label>
                            <fieldset>
                                <legend class="visually-hidden">{{ $group['name'] }} activity types</legend>
                        @endif
                        @foreach ($members as $option)
                            <label @class(['report-checklist-member' => $group['id'] !== null])>
                                <input class="form-check-input" type="checkbox" name="{{ $inputName }}[]" value="{{ $option['id'] }}" @checked(in_array($option['id'], $selected, true))>
                                {{ $option['name'] }}
                            </label>
                        @endforeach
                        @if ($group['id'] !== null)
                            </fieldset>
                        @endif
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</x-form-field>
