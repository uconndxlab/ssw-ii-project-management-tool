@if ($data['uncontracted_types'] !== [])
    <x-form-note tone="warning">
        These activities don't track {{ $data['unit_label'] }} in any deliverable, so they won't appear in the tables:
        <ul>
            @foreach ($data['uncontracted_types'] as $name)
                <li>{{ $name }}</li>
            @endforeach
        </ul>
    </x-form-note>
@endif
