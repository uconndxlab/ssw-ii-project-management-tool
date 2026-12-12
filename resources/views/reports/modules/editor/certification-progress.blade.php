@php
    $config = $block['config'];
    $data = $block['data'];
    $uid = $block['id'];
@endphp

<div class="report-module-editor">
    <x-form-field label="Heading" :for="$uid.'-heading'" name="config.heading">
        <input id="{{ $uid }}-heading" class="form-control" type="text" name="config[heading]" value="{{ $config['heading'] }}">
    </x-form-field>

    <x-form-field label="Year" :for="$uid.'-year'" name="config.year" help="Quarters are counted inside this calendar year. Work after the report period is left out.">
        <input id="{{ $uid }}-year" class="form-control" type="number" min="1900" max="2200" name="config[year]" value="{{ $config['year'] }}">
    </x-form-field>

    <x-form-field label="Candidates per page" :for="$uid.'-per-page'" name="config.candidates_per_page" help="Each page repeats the requirement columns beside this many candidates.">
        <select id="{{ $uid }}-per-page" class="form-select" name="config[candidates_per_page]">
            @foreach ([1, 2, 3] as $count)
                <option value="{{ $count }}" @selected((int) $config['candidates_per_page'] === $count)>{{ $count }}</option>
            @endforeach
        </select>
    </x-form-field>

    <x-form-field label="Certificates" :for="$uid.'-certificates'" name="config.certificate_ids" help="Leave all unchecked to include every certificate on this roster." group>
        @forelse ($data['available_certificates'] as $certificate)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="{{ $uid }}-certificate-{{ $certificate['id'] }}" name="config[certificate_ids][]" value="{{ $certificate['id'] }}" @checked(in_array($certificate['id'], $config['certificate_ids'], true))>
                <label class="form-check-label" for="{{ $uid }}-certificate-{{ $certificate['id'] }}">{{ $certificate['name'] }}</label>
            </div>
        @empty
            <p class="form-text mb-0">This agreement has no certificates on its roster yet.</p>
        @endforelse
    </x-form-field>

    <x-form-field label="Candidates" :for="$uid.'-candidates'" name="config.candidate_ids" help="Leave all unchecked to include every candidate on this roster." group>
        @forelse ($data['available_candidates'] as $candidate)
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="{{ $uid }}-candidate-{{ $candidate['id'] }}" name="config[candidate_ids][]" value="{{ $candidate['id'] }}" @checked(in_array($candidate['id'], $config['candidate_ids'], true))>
                <label class="form-check-label" for="{{ $uid }}-candidate-{{ $candidate['id'] }}">{{ $candidate['name'] }}</label>
            </div>
        @empty
            <p class="form-text mb-0">This agreement has no certification candidates yet.</p>
        @endforelse
    </x-form-field>
</div>
