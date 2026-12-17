@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    @include('reports.modules.editor.partials.default-text', ['field' => 'heading', 'label' => 'Heading', 'default' => $block['module']->label()])

    @include('reports.modules.editor.partials.checklist', [
        'field' => 'activity_type_ids',
        'label' => 'Activity types',
        'options' => $data['available_activity_types'],
        'empty' => 'This agreement has no activity types yet.',
    ])

    <x-form-subsection title="Columns" class="mt-4">
        <div data-provider-option>
            <x-form-switch
                name="config[include_cancelled_column]"
                :id="$uid.'-cancelled'"
                label="Show cancelled column"
                :checked="$config['include_cancelled_column']"
            />
            <div class="report-option-follow" data-provider-follow @unless ($config['include_cancelled_column']) hidden @endunless>
                @include('reports.modules.editor.partials.default-text', ['field' => 'cancelled_column_label', 'label' => 'Column label', 'default' => 'Cancelled'])
            </div>
        </div>

        <div data-provider-option>
            <x-form-switch
                name="config[show_end_date_column]"
                :id="$uid.'-end-date'"
                label="Show end date column"
                :checked="$config['show_end_date_column']"
            />
            <div class="report-option-follow" data-provider-follow @unless ($config['show_end_date_column']) hidden @endunless>
                @include('reports.modules.editor.partials.default-text', ['field' => 'end_date_column_sublabel', 'label' => 'Column sublabel', 'default' => 'No longer coaching'])

                <x-form-field label="End dates" group :for="$uid.'-org-ends'" name="config.organization_end_dates" class="mb-0">
                    @forelse ($data['organization_options'] as $organization)
                        <div class="report-org-end">
                            <label class="form-label mb-0" for="{{ $uid }}-org-end-{{ $organization['id'] }}">{{ $organization['name'] }}</label>
                            <input id="{{ $uid }}-org-end-{{ $organization['id'] }}" class="form-control form-control-sm" type="date" name="config[organization_end_dates][{{ $organization['id'] }}]" value="{{ $organization['end_date'] }}">
                        </div>
                    @empty
                        <p class="form-text mb-0">This agreement has no provider organizations yet.</p>
                    @endforelse
                    {{-- Changing the report period can temporarily hide activity-only providers. --}}
                    @foreach (array_diff_key($config['organization_end_dates'], array_column($data['organization_options'], null, 'id')) as $id => $date)
                        <input type="hidden" name="config[organization_end_dates][{{ $id }}]" value="{{ $date }}">
                    @endforeach
                </x-form-field>
            </div>
        </div>
    </x-form-subsection>

    <x-form-options>
        <x-form-switch
            name="config[include_empty_organizations]"
            :id="$uid.'-empty'"
            label="Include organizations with no contacts"
            :checked="$config['include_empty_organizations']"
        />
    </x-form-options>
</div>
