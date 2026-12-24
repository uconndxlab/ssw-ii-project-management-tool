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

<div class="report-flow" data-page-flow>
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading']])

    @if ($filledGroups === [] && ! $isPdf)
        <p class="placeholder-note">{{ $data['empty_note'] }}</p>
    @endif

    @foreach ($filledGroups as $group)
        @if ($severalGroups || $group['label'] !== 'System')
            <h3 class="group-heading" data-keep-with-next>{{ $group['label'] }}</h3>
        @endif
        <ul class="bullet-list" data-page-set>
            @foreach ($group['items'] as $item)
                <li>{{ $item }}</li>
            @endforeach
        </ul>
    @endforeach

    <template data-page-continued>
        @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'continued' => true])
    </template>
</div>
