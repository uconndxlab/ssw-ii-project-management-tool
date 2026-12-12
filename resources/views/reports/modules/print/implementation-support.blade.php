@php
    $data = $block['data'];
    $axis = $data['axis'];
    $cell = function (int $value): string {
        return $value > 0 ? (string) $value : '—';
    };
@endphp

<div class="module-intro">
    <h2 class="section-header">{{ $data['heading'] }}</h2>
    @if ($data['period_label'] !== '')
        <p class="section-subtitle">{{ $data['period_label'] }}</p>
    @endif
</div>

@if ($axis['truncated'])
    <p class="matrix-note">Showing the first {{ count($axis['months']) }} months of this range.</p>
@endif

@if ($data['families'] === [])
    <p class="placeholder-note">No activities in this period.</p>
@else
    <table class="matrix">
        <thead>
            @if ($axis['months'] !== [])
                <tr>
                    <th class="matrix-label" rowspan="2">Activity</th>
                    @foreach ($axis['years'] as $year)
                        <th class="matrix-year" colspan="{{ $year['colspan'] }}">{{ $year['year'] }}</th>
                    @endforeach
                    <th rowspan="2">Total</th>
                </tr>
                <tr>
                    @foreach ($axis['months'] as $month)
                        <th>{{ $month['label'] }}</th>
                    @endforeach
                </tr>
            @else
                <tr>
                    <th class="matrix-label">Activity</th>
                    <th>Total</th>
                </tr>
            @endif
        </thead>
        <tbody>
            @foreach ($data['families'] as $family)
                @if ($data['show_activity_types'])
                    @foreach ($family['types'] as $type)
                        <tr>
                            <td class="matrix-label matrix-indent">{{ $type['name'] }}</td>
                            @foreach ($axis['months'] as $month)
                                <td>{{ $cell((int) $type['months'][$month['key']]) }}</td>
                            @endforeach
                            <td>{{ $cell((int) $type['total']) }}</td>
                        </tr>
                    @endforeach
                @endif
                <tr class="matrix-family">
                    <td class="matrix-label">{{ $family['name'] }}</td>
                    @foreach ($axis['months'] as $month)
                        <td>{{ $cell((int) $family['months'][$month['key']]) }}</td>
                    @endforeach
                    <td>{{ $cell((int) $family['total']) }}</td>
                </tr>
            @endforeach
            <tr class="matrix-total">
                <td class="matrix-label">Total</td>
                @foreach ($axis['months'] as $month)
                    <td>{{ $cell((int) $data['monthly_totals'][$month['key']]) }}</td>
                @endforeach
                <td>{{ $cell((int) $data['grand_total']) }}</td>
            </tr>
        </tbody>
    </table>
@endif
