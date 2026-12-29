@php
    // With 'switches', each option id is its own on/off setting instead of an entry in one saved list.
    $switches ??= false;
    $selected = $switches ? array_keys(array_filter(array_intersect_key($config, array_column($options, 'name', 'id')))) : ($config[$field] ?? []);
    $inputName = $name ?? 'config['.$field.']';
    $selectedFamilies = isset($groups) ? $config['activity_family_ids'] : [];
    $selectedChildren = isset($children) ? ($config['sub_activity_ids'] ?? []) : [];
    $childrenByType = collect($children ?? [])->groupBy('type');
    $count = count($selected) + count($selectedFamilies) + count($selectedChildren);
    $total = count($options) + count($groups ?? []) + count($children ?? []);
@endphp

<x-form-field group :for="$uid.'-'.$field" :name="$name ?? 'config.'.$field" :help="$help ?? null" class="report-checklist" data-checklist>
    <x-slot:label>
        {{ $label }}
        <span class="small fw-normal text-muted" data-checklist-count aria-live="polite">{{ $count }} of {{ $total }}</span>
    </x-slot:label>
    {{-- The New report dialog uses this list too, with no section behind it. --}}
    @includeWhen(isset($block), 'reports.modules.editor.partials.missing-picks')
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
                            <div class="report-checklist-group">
                                <label>
                                    <input class="form-check-input" type="checkbox" data-depth="0" name="config[activity_family_ids][]" value="{{ $group['id'] }}" @checked(in_array((int) $group['id'], $selectedFamilies, true))>
                                    {{ $group['name'] }}
                                </label>
                                <button type="button" class="report-checklist-toggle" data-checklist-toggle aria-expanded="true" aria-controls="{{ $uid }}-family-{{ $group['id'] }}">
                                    <span data-checklist-tally></span><span class="visually-hidden"> rows under {{ $group['name'] }}</span>
                                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                </button>
                            </div>
                            <fieldset id="{{ $uid }}-family-{{ $group['id'] }}" data-level="1">
                                <legend class="visually-hidden">{{ $group['name'] }} activity types</legend>
                        @endif
                        @foreach ($members as $option)
                            @if ($group['id'] === null)
                                <label>
                                    @if ($switches)
                                        <input type="hidden" name="config[{{ $option['id'] }}]" value="0">
                                    @endif
                                    <input class="form-check-input" type="checkbox" name="{{ $switches ? 'config['.$option['id'].']' : $inputName.'[]' }}" value="{{ $switches ? '1' : $option['id'] }}" @checked(in_array($option['id'], $selected, true))>
                                    {{ $option['name'] }}
                                </label>
                                @continue
                            @endif
                            <div class="report-checklist-member">
                                <label>
                                    <input class="form-check-input" type="checkbox" data-depth="1" name="{{ $inputName }}[]" value="{{ $option['id'] }}" @checked(in_array($option['id'], $selected, true))>
                                    {{ $option['name'] }}
                                </label>
                                @if (isset($childrenByType[$option['id']]))
                                    <button type="button" class="report-checklist-toggle" data-checklist-toggle aria-expanded="false" aria-controls="{{ $uid }}-type-{{ $option['id'] }}">
                                        <span data-checklist-tally></span><span class="visually-hidden"> sub-activities of {{ $option['name'] }}</span>
                                        <i class="bi bi-chevron-right" aria-hidden="true"></i>
                                    </button>
                                @endif
                            </div>
                            @if (isset($childrenByType[$option['id']]))
                                <fieldset id="{{ $uid }}-type-{{ $option['id'] }}" data-level="2" hidden>
                                    <legend class="visually-hidden">{{ $option['name'] }} sub-activities</legend>
                                    @foreach ($childrenByType[$option['id']] as $child)
                                        <label class="report-checklist-submember">
                                            <input class="form-check-input" type="checkbox" data-depth="2" name="config[sub_activity_ids][]" value="{{ $child['id'] }}" @checked(in_array($child['id'], $selectedChildren, true))>
                                            {{ $child['name'] }}
                                        </label>
                                    @endforeach
                                </fieldset>
                            @endif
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
