@php
    $data = $block['data'];
    $isPdf = (bool) $data['is_pdf'];
    $filledGroups = [];
    foreach ($data['groups'] as $group) {
        if ($group['items'] !== []) {
            $filledGroups[] = $group;
        }
    }
    $severalGroups = count($filledGroups) > 1;
@endphp

<h2 class="section-header">{{ $data['heading'] }}</h2>

@if ($filledGroups === [] && ! $isPdf)
    <p class="placeholder-note">{{ $data['empty_note'] }}</p>
@endif

@foreach ($filledGroups as $group)
    @if ($severalGroups || $group['label'] !== 'System')
        <h3 class="group-heading">{{ $group['label'] }}</h3>
    @endif
    <ul class="bullet-list">
        @foreach ($group['items'] as $item)
            <li>{{ $item }}</li>
        @endforeach
    </ul>
@endforeach
