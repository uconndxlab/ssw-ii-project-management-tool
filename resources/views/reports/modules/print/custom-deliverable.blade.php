@php
    $data = $block['data'];
    $axis = $data['axis'];
    $figure = \App\Support\Reports\Modules\CustomDeliverableModule::figure(...);
    $cell = fn (?float $value): string => $value === null || $value === 0.0 ? '' : $figure($value);
    $bar = (int) round(min(100, max(0, $data['percent'] ?? 0)));
    $landscape = ($block['orientation'] ?? null) === 'landscape';
    $tableWidth = $landscape ? 250 : 186;
    $labelWidth = $landscape ? 70 : 64;
    $contractLabel = $tableWidth - 74;
    $colWidth = fn (float|string $width): string => \App\Support\Reports\ReportPagePacker::cellWidth((float) $width, 'matrix');
    $chunks = \App\Support\Reports\MonthAxis::chunks($axis, $landscape ? 12 : 6);
    $contract = fn (?float $value): string => $value === null ? 'N/A' : $figure($value);
    $rows = $data['rows'];
    if ($data['contracted'] !== null) {
        $rows[] = [
            'level' => 'total',
            'label' => 'Total',
            'previous' => $data['previous_total'],
            'months' => $data['monthly_totals'],
            'total' => $data['grand_total'],
            'contracted' => $data['contracted'],
            'percent' => $data['percent'],
        ];
    }
    $groups = [];
    $current = [];
    foreach ($rows as $index => $row) {
        $item = ['index' => $index, 'row' => $row];
        if ($row['level'] === 'total') {
            if ($current !== []) {
                $groups[] = $current;
                $current = [];
            }
            $groups[] = [$item];

            continue;
        }

        $startsGroup = $row['level'] === 'family'
            || $current === []
            || ($current[0]['row']['level'] ?? null) !== 'family';
        if ($startsGroup && $current !== []) {
            $groups[] = $current;
            $current = [];
        }
        $current[] = $item;
    }
    if ($current !== []) {
        $groups[] = $current;
    }
@endphp

<div class="report-flow" data-page-flow>
    <div class="module-intro" data-keep-with-next>
        <h2 class="section-header">{{ $data['page_title'] }} <span class="section-page-count is-pending" data-page-count>00 of 00</span></h2>
        @if ($data['period_label'] !== '')
            <p class="section-subtitle">{{ $data['period_label'] }}</p>
        @endif
    </div>

    @if ($data['contracted'] !== null)
        <table class="summary-line" data-keep-with-next>
            <tr>
                <td>
                    <span class="summary-percent">{{ $data['percent'] === null ? '—' : $figure($data['percent']).'%' }}</span>
                    <span class="summary-caption">{{ $figure($data['completed']) }} of {{ $figure($data['contracted']) }} {{ $data['unit_label'] }}</span>
                </td>
            </tr>
        </table>

        <table class="summary-bar" data-keep-with-next>
            <tr>
                @if ($bar > 0)
                    <td class="summary-bar__fill" style="width: {{ $bar }}%;">&nbsp;</td>
                @endif
                @if ($bar < 100)
                    <td class="summary-bar__rest" style="width: {{ 100 - $bar }}%;">&nbsp;</td>
                @endif
            </tr>
        </table>
    @endif
    @if ($rows === [])
        <p class="placeholder-note">No rows selected.</p>
    @else
        <table class="matrix contract-table" data-page-set style="width: {{ $tableWidth }}mm;">
            <colgroup data-page-repeat>
                <col style="width: {{ $colWidth($contractLabel) }}mm">
                <col style="width: {{ $colWidth(26) }}mm">
                <col style="width: {{ $colWidth(26) }}mm">
                <col style="width: {{ $colWidth(22) }}mm">
            </colgroup>
            <thead data-page-repeat>
                <tr class="matrix-band">
                    <th class="matrix-label" style="width: {{ $colWidth($contractLabel) }}mm;">Activity</th>
                    <th style="width: {{ $colWidth(26) }}mm;">Completed</th>
                    <th style="width: {{ $colWidth(26) }}mm;">Contracted</th>
                    <th style="width: {{ $colWidth(22) }}mm;">Progress</th>
                </tr>
            </thead>
            @foreach ($groups as $group)
                <tbody>
                    @foreach ($group as $item)
                        @php
                            $row = $item['row'];
                            $index = $item['index'];
                        @endphp
                        <tr @class([
                            'matrix-family' => $row['level'] === 'family',
                            'contract-item' => $row['level'] === 'type',
                            'contract-open' => ($rows[$index + 1]['level'] ?? null) === 'type',
                            'matrix-total' => $row['level'] === 'total',
                        ])>
                            <td class="matrix-label">{{ $row['level'] === 'type' ? '• ' : '' }}{{ $row['label'] }}</td>
                            <td>{{ $figure($row['total']) }}</td>
                            <td>{{ $contract($row['contracted']) }}</td>
                            <td>{{ $row['percent'] === null ? '—' : $figure($row['percent']).'%' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            @endforeach
        </table>

        @if ($axis['truncated'])
            <p class="matrix-note">Showing the first {{ count($axis['months']) }} months of this range.</p>
        @endif

        @foreach ($chunks as $chunk)
            @php
                $showPrevious = $loop->first && $data['show_previous_column'];
                $showTotal = $loop->last;
                $showContracted = $showTotal && $data['show_contracted_column'];
                $slots = count($chunk['months']) + (int) $showPrevious + (int) $showTotal;
                $slot = number_format(($tableWidth - $labelWidth - ($showContracted ? 21 : 0)) / $slots, 2, '.', '');
                $rowspan = $chunk['months'] === [] ? 1 : 2;
            @endphp
            @unless ($loop->first)
                <table class="matrix-gap" data-keep-with-next><tr><td>&nbsp;</td></tr></table>
            @endunless
            <table class="matrix matrix-chunk" data-page-set style="width: {{ $tableWidth }}mm;">
                <colgroup data-page-repeat>
                    <col style="width: {{ $colWidth($labelWidth) }}mm">
                    @for ($i = 0; $i < $slots; $i++)
                        <col style="width: {{ $colWidth($slot) }}mm">
                    @endfor
                    @if ($showContracted)
                        <col style="width: {{ $colWidth(21) }}mm">
                    @endif
                </colgroup>
                <thead data-page-repeat>
                    <tr @class(['matrix-band' => $rowspan === 1])>
                        <th class="matrix-label" rowspan="{{ $rowspan }}" style="width: {{ $colWidth($labelWidth) }}mm;">{{ $loop->first ? 'Activity' : 'Activity (continued)' }}</th>
                        @if ($showPrevious)
                            <th rowspan="{{ $rowspan }}" style="width: {{ $colWidth($slot) }}mm;">Prev.</th>
                        @endif
                        @foreach ($chunk['years'] as $year)
                            <th class="matrix-band" colspan="{{ $year['colspan'] }}">{{ $year['year'] }}</th>
                        @endforeach
                        @if ($showTotal)
                            <th rowspan="{{ $rowspan }}" style="width: {{ $colWidth($slot) }}mm;">Total</th>
                        @endif
                        @if ($showContracted)
                            <th rowspan="{{ $rowspan }}" style="width: {{ $colWidth(21) }}mm;">Contracted</th>
                        @endif
                    </tr>
                    @if ($chunk['months'] !== [])
                        <tr>
                            @foreach ($chunk['months'] as $month)
                                <th style="width: {{ $colWidth($slot) }}mm;">{{ $month['label'] }}</th>
                            @endforeach
                        </tr>
                    @endif
                </thead>
                @foreach ($groups as $group)
                    <tbody>
                        @foreach ($group as $item)
                            @php $row = $item['row']; @endphp
                            <tr @class(['matrix-total' => $row['level'] === 'total', 'matrix-family' => $row['level'] === 'family'])>
                                <td @class(['matrix-label', 'matrix-indent' => $row['level'] === 'type'])>{{ $row['label'] }}</td>
                                @if ($showPrevious)
                                    <td>{{ $cell($row['previous']) }}</td>
                                @endif
                                @foreach ($chunk['months'] as $month)
                                    <td>{{ $cell($row['months'][$month['key']]) }}</td>
                                @endforeach
                                @if ($showTotal)
                                    <td>{{ $cell($row['total']) }}</td>
                                @endif
                                @if ($showContracted)
                                    <td>{{ $contract($row['contracted']) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        @endforeach
        @if ($data['show_previous_column'])
            <p class="matrix-note">"Prev." is progress before {{ $data['window_start_label'] }}.</p>
        @endif
        @if ($data['has_uncontracted_rows'])
            <p class="matrix-note">Rows marked N/A have no contract and aren't counted in the total.</p>
        @endif
    @endif

    <template data-page-continued>
        @include('reports.modules.print.partials.section-heading', ['heading' => $data['page_title'], 'continued' => true])
    </template>
</div>
