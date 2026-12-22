@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
    $headings = \App\Support\Reports\Modules\TitlePageModule::SOURCE_HEADINGS;
    $customPeople = $config['people_source'] === 'custom';
    $reportStart = $report->period_start?->toDateString() ?? '';
    $reportEnd = $report->period_end?->toDateString() ?? '';
    $reportRange = collect([$report->period_start?->format('M j, Y'), $report->period_end?->format('M j, Y')])->filter()->implode(' – ');
    $periodInvalid = (bool) ($data['period_range_invalid'] ?? false);
    $customPeriod = ($config['period_display'] ?? 'full') === 'custom';
    $nameRows = collect($config['custom_people'])->map(fn (string $name, int $index) => ['row_key' => 'row-'.$index, 'value' => $name])->all();
@endphp

<div class="report-module-editor">
    <x-report-editor-group title="Title" key="title">
        @include('reports.modules.editor.partials.default-text', ['field' => 'agreement_title', 'label' => 'Agreement title', 'default' => $report->reportable->name])

        @include('reports.modules.editor.partials.default-text', ['field' => 'subtitle', 'label' => 'Subtitle', 'default' => \App\Support\Reports\Modules\TitlePageModule::SUBTITLE])
    </x-report-editor-group>

    <x-report-editor-group title="People & programs" key="people">
        <x-form-field label="Source" :for="$uid.'-source'" name="config.people_source">
            <select id="{{ $uid }}-source" class="form-select" name="config[people_source]" data-people-source>
                @foreach ($headings as $value => $heading)
                    <option
                        value="{{ $value }}"
                        data-default-heading="{{ $heading }}"
                        @if (in_array($value, $data['empty_sources'], true)) data-people-warning="No {{ strtolower($heading) }} found for this report. Add names below, or the title page leaves this row off." @endif
                        @selected($config['people_source'] === $value)
                    >{{ $value === 'custom' ? 'Choose people' : ucfirst(strtolower($heading)) }}</option>
                @endforeach
            </select>
            <div class="form-text text-warning-emphasis" data-people-warning-text hidden><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i><span></span></div>
        </x-form-field>

        @include('reports.modules.editor.partials.default-text', ['field' => 'people_heading', 'label' => 'Heading', 'default' => $data['default_people_heading']])

        <div data-people-picker @if (! $customPeople) hidden @endif>
            <x-form-field label="People" group :for="$uid.'-people'" name="config.selected_user_ids">
                <div @class(['report-check-list', 'report-check-list--scroll' => $data['available_users']->count() > 8])>
                    @forelse ($data['available_users'] as $user)
                        <div class="form-check">
                            <input
                                id="{{ $uid }}-person-{{ $user->id }}"
                                class="form-check-input"
                                type="checkbox"
                                name="config[selected_user_ids][]"
                                value="{{ $user->id }}"
                                @checked(in_array($user->id, $config['selected_user_ids'], true))
                                @disabled(! $customPeople)
                            >
                            <label class="form-check-label" for="{{ $uid }}-person-{{ $user->id }}">{{ $user->name }}</label>
                        </div>
                    @empty
                        <p class="form-text mb-0">No people are linked to this agreement yet. Add names below.</p>
                    @endforelse
                </div>
            </x-form-field>
        </div>

        <x-inline-string-list
            :list-id="$uid.'-names'"
            name="config[custom_people]"
            :rows="$nameRows"
            label="Additional names"
            add-button-text="Add name"
            empty-message="Listed after the people above."
            input-placeholder="Name"
        />

        <x-form-switch
            name="config[show_program_badges]"
            :id="$uid.'-badges'"
            label="Show programs"
            :checked="$config['show_program_badges']"
        />
    </x-report-editor-group>

    <x-report-editor-group title="Period" key="period" data-period-editor data-default-group>
        <div>
            <div class="row g-2">
                <div class="col-6">
                    <x-form-field label="Start" :for="$uid.'-period-start'" name="config.period_start" class="mb-0">
                        <input id="{{ $uid }}-period-start" class="form-control @if ($periodInvalid) is-invalid @endif" type="date" name="config[period_start]" value="{{ $config['period_start'] ?: $reportStart }}" data-default-value="{{ $reportStart }}" aria-describedby="{{ $uid }}-period-help" data-period-start>
                    </x-form-field>
                </div>
                <div class="col-6">
                    <x-form-field label="End" :for="$uid.'-period-end'" name="config.period_end" class="mb-0">
                        <input id="{{ $uid }}-period-end" class="form-control @if ($periodInvalid) is-invalid @endif" type="date" name="config[period_end]" value="{{ $config['period_end'] ?: $reportEnd }}" data-default-value="{{ $reportEnd }}" aria-describedby="{{ $uid }}-period-help" data-period-end>
                    </x-form-field>
                </div>
            </div>
            <div id="{{ $uid }}-period-feedback" class="invalid-feedback d-block" data-period-feedback @unless ($periodInvalid) hidden @endunless>
                End is before start, so the title page uses the report dates.
            </div>
            <div class="form-text" id="{{ $uid }}-period-help">
                {{ $reportRange !== '' ? 'Report dates: '.$reportRange : 'Report dates not set' }}
                <span data-reset-note hidden>· <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-reset-default>Reset</button></span>
            </div>
        </div>

        <x-form-field label="Display" :for="$uid.'-period-display'" name="config.period_display">
            <select id="{{ $uid }}-period-display" class="form-select" name="config[period_display]" data-period-display>
                <option value="full" @selected(($config['period_display'] ?? 'full') === 'full')>Full dates</option>
                <option value="months" @selected(($config['period_display'] ?? 'full') === 'months')>Months only</option>
                <option value="custom" @selected($customPeriod)>Custom text</option>
            </select>
        </x-form-field>
        <div data-period-custom @unless ($customPeriod) hidden @endunless>
            @include('reports.modules.editor.partials.default-text', ['field' => 'period_label_override', 'label' => 'Custom text', 'default' => $data['default_period_label']])
        </div>
    </x-report-editor-group>
</div>
