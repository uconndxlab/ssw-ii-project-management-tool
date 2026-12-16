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
    $unit = is_string($data['unit_label'] ?? null) ? mb_strtolower($data['unit_label']) : '';
    $unitSuffix = $unit !== '' ? ' '.$unit : '';
    $completedLabel = $figure((float) $data['completed']);
    $target = (float) $data['target'];
    $caption = $target > 0
        ? $completedLabel.' of '.$figure($target).$unitSuffix.' completed'
        : $completedLabel.$unitSuffix.' completed';
    $landscape = ($block['orientation'] ?? null) === 'landscape';
    if ($landscape) {
        $tableWidth = 250;
        $labelWidth = 70;
        $chunks = \App\Support\Reports\MonthAxis::chunks($axis, 12);
    } else {
        $tableWidth = 186;
        $labelWidth = 64;
        $chunks = \App\Support\Reports\MonthAxis::chunks($axis);
    }
@endphp

<div class="module-intro">
    @if (filled($data['eyebrow'] ?? null))
        <p class="section-eyebrow">{{ $data['eyebrow'] }}</p>
    @endif
    <h2 class="section-header">{{ $data['page_title'] }}</h2>
    @if ($data['period_label'] !== '')
        <p class="section-subtitle">{{ $data['period_label'] }}</p>
    @endif
</div>

@if ($data['deliverable'] === null)
    <p class="placeholder-note">No active deliverable is available for this agreement.</p>
@else
    <table class="summary-line">
        <tr>
            <td>
                <span class="summary-percent">{{ $percentLabel }}</span>
                <span class="summary-caption">{{ $caption }}</span>
            </td>
        </tr>
    </table>

    <table class="summary-bar">
        <tr>
            @if ($bar > 0)
                <td class="summary-bar__fill" style="width: {{ $bar }}%;">&nbsp;</td>
            @endif
            @if ($bar < 100)
                <td class="summary-bar__rest" style="width: {{ 100 - $bar }}%;">&nbsp;</td>
            @endif
        </tr>
    </table>

    @if ($axis['truncated'])
        <p class="matrix-note">Showing the first {{ count($axis['months']) }} months of this range.</p>
    @endif

    @if ($axis['months'] === [] && $data['rows'] === [])
        <p class="placeholder-note">No credited activity in this period.</p>
    @else
        @foreach ($chunks as $chunk)
            @php
                $showTotal = $loop->last;
                $slots = max(1, count($chunk['months']) + ($showTotal ? 1 : 0));
                $slotWidth = ($tableWidth - $labelWidth) / $slots;
                $slot = number_format($slotWidth, 2, '.', '');
            @endphp
            @unless ($loop->first)
                <table class="matrix-gap"><tr><td>&nbsp;</td></tr></table>
            @endunless
            <table class="matrix matrix-chunk" style="width: {{ $tableWidth }}mm;">
                <colgroup>
                    <col style="width: {{ $labelWidth }}mm">
                    @foreach ($chunk['months'] as $month)
                        <col style="width: {{ $slot }}mm">
                    @endforeach
                    @if ($showTotal)
                        <col style="width: {{ $slot }}mm">
                    @endif
                </colgroup>
                <thead>
                    @if ($chunk['months'] !== [])
                        <tr>
                            <th class="matrix-label" rowspan="2" style="width: {{ $labelWidth }}mm;">{{ $loop->first ? 'Activity' : 'Activity (continued)' }}</th>
                            @foreach ($chunk['years'] as $year)
                                <th class="matrix-band" colspan="{{ $year['colspan'] }}">{{ $year['year'] }}</th>
                            @endforeach
                            @if ($showTotal)
                                <th rowspan="2" style="width: {{ $slot }}mm;">Total</th>
                            @endif
                        </tr>
                        <tr>
                            @foreach ($chunk['months'] as $month)
                                <th style="width: {{ $slot }}mm;">{{ $month['label'] }}</th>
                            @endforeach
                        </tr>
                    @else
                        <tr class="matrix-band">
                            <th class="matrix-label" style="width: {{ $labelWidth }}mm;">{{ $loop->first ? 'Activity' : 'Activity (continued)' }}</th>
                            @if ($showTotal)
                                <th style="width: {{ $slot }}mm;">Total</th>
                            @endif
                        </tr>
                    @endif
                </thead>
                <tbody>
                    @if ($data['show_breakdown_rows'])
                        @foreach ($data['rows'] as $row)
                            <tr>
                                <td class="matrix-label">{{ $row['label'] }}</td>
                                @foreach ($chunk['months'] as $month)
                                    <td>{{ $cell((float) $row['months'][$month['key']]) }}</td>
                                @endforeach
                                @if ($showTotal)
                                    <td>{{ $cell((float) $row['total']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    @endif
                    <tr class="matrix-total">
                        <td class="matrix-label">Total</td>
                        @foreach ($chunk['months'] as $month)
                            <td>{{ $cell((float) $data['monthly_totals'][$month['key']]) }}</td>
                        @endforeach
                        @if ($showTotal)
                            <td>{{ $cell((float) $data['grand_total']) }}</td>
                        @endif
                    </tr>
                </tbody>
            </table>
        @endforeach
    @endif
@endif
