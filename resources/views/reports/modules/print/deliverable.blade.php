@php
    $data = $block['data'];
    $axis = $data['axis'];
    $figure = function (float $value): string {
        $rounded = round($value, 1);

        return abs($rounded - (int) $rounded) < 0.001
            ? number_format($rounded, 0)
            : number_format($rounded, 1);
    };
    $cell = function (float $value) use ($figure): string {
        return abs($value) < 0.00001 ? '—' : $figure($value);
    };
    $percent = $data['percent'];
    $percentLabel = $percent === null
        ? '—'
        : $figure((float) $percent).'%';
    $bar = $percent === null ? 0 : (int) round(min(100, max(0, (float) $percent)));
@endphp

<div class="module-intro">
    @if (filled($data['deliverable']['program_name'] ?? null))
        <p class="program-badge"><span class="program-badge-mark" aria-hidden="true"></span>{{ $data['deliverable']['program_name'] }}</p>
    @endif
    <h2 class="section-header">{{ $data['heading'] }}</h2>
    @if ($data['period_label'] !== '')
        <p class="section-subtitle">{{ $data['period_label'] }}</p>
    @endif
</div>

@if ($data['deliverable'] === null)
    <p class="placeholder-note">No active deliverable is available for this agreement.</p>
@else
    <table class="kpi-strip">
        <tr>
            <td>
                <div class="kpi-label">Contracted</div>
                <div class="kpi-value">{{ $figure((float) $data['target']) }}</div>
                @if (filled($data['unit_label']))
                    <div class="kpi-unit">{{ $data['unit_label'] }}</div>
                @endif
            </td>
            <td>
                <div class="kpi-label">Completed</div>
                <div class="kpi-value">{{ $figure((float) $data['completed']) }}</div>
                @if (filled($data['unit_label']))
                    <div class="kpi-unit">{{ $data['unit_label'] }}</div>
                @endif
            </td>
            <td>
                <div class="kpi-label">Progress</div>
                <div class="kpi-value">{{ $percentLabel }}</div>
            </td>
        </tr>
    </table>

    <table class="kpi-bar">
        <tr>
            @if ($bar > 0)
                <td class="kpi-bar__fill" style="width: {{ $bar }}%;">&nbsp;</td>
            @endif
            @if ($bar < 100)
                <td class="kpi-bar__rest" style="width: {{ 100 - $bar }}%;">&nbsp;</td>
            @endif
        </tr>
    </table>

    @if ($axis['truncated'])
        <p class="matrix-note">Showing the first {{ count($axis['months']) }} months of this range.</p>
    @endif

    @if ($axis['months'] === [] && $data['rows'] === [])
        <p class="placeholder-note">No credited activity in this period.</p>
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
                @if ($data['show_breakdown_rows'])
                    @foreach ($data['rows'] as $row)
                        <tr>
                            <td class="matrix-label">{{ $row['label'] }}</td>
                            @foreach ($axis['months'] as $month)
                                <td>{{ $cell((float) $row['months'][$month['key']]) }}</td>
                            @endforeach
                            <td>{{ $cell((float) $row['total']) }}</td>
                        </tr>
                    @endforeach
                @endif
                <tr class="matrix-total">
                    <td class="matrix-label">Total</td>
                    @foreach ($axis['months'] as $month)
                        <td>{{ $cell((float) $data['monthly_totals'][$month['key']]) }}</td>
                    @endforeach
                    <td>{{ $cell((float) $data['grand_total']) }}</td>
                </tr>
            </tbody>
        </table>
    @endif
@endif
