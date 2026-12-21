@php
    $data = $block['data'];
    $landscape = ($block['orientation'] ?? null) === 'landscape';
    $contentWidth = \App\Support\Reports\ReportPagePacker::contentWidth($landscape);
    $showEnd = $data['show_end_date_column'];
    $fixed = 34.0 + ($showEnd ? 24.0 : 0.0);
    $mm = fn (float $width): string => number_format($width, 2, '.', '');
    $colWidth = fn (float $width): string => \App\Support\Reports\ReportPagePacker::cellWidth($width, 'provider-matrix');
@endphp

<div class="report-flow" data-page-flow>
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading']])

    @if ($data['rows'] === [])
        <p class="placeholder-note">{{ $data['empty_message'] }}</p>
    @else
        @foreach ($data['column_bands'] as $band)
            @unless ($loop->first)
                <table class="matrix-gap" data-keep-with-next><tr><td>&nbsp;</td></tr></table>
            @endunless
            @php
                $count = count($band);
                $slot = ($contentWidth - $fixed) / max(1, $count);
                $slots = [];
                $used = $fixed;
                foreach ($band as $index => $column) {
                    if ($index === $count - 1) {
                        $slots[] = round($contentWidth - $used, 2);

                        break;
                    }

                    $width = round($slot, 2);
                    $slots[] = $width;
                    $used += $width;
                }
            @endphp
            <table class="matrix provider-matrix" data-page-set style="width: {{ $mm($contentWidth) }}mm;">
                <colgroup data-page-repeat>
                    <col style="width: {{ $colWidth(34) }}mm">
                    @if ($showEnd)
                        <col style="width: {{ $colWidth(24) }}mm">
                    @endif
                    @foreach ($slots as $width)
                        <col style="width: {{ $colWidth($width) }}mm">
                    @endforeach
                </colgroup>
                <thead data-page-repeat>
                    <tr class="matrix-band">
                        <th class="matrix-label" style="width: {{ $colWidth(34) }}mm;">Provider</th>
                        @if ($showEnd)
                            <th class="matrix-label" style="width: {{ $colWidth(24) }}mm;">
                                End date
                                @if ($data['end_date_column_sublabel'] !== '')
                                    <br><span class="column-sublabel">{{ $data['end_date_column_sublabel'] }}</span>
                                @endif
                            </th>
                        @endif
                        @foreach ($band as $index => $column)
                            <th style="width: {{ $colWidth($slots[$index]) }}mm;">{{ $column['name'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                @foreach ($data['rows'] as $row)
                    <tbody>
                        <tr>
                            <td class="matrix-label">{{ $row['name'] }}</td>
                            @if ($showEnd)
                                <td class="matrix-label" nowrap="nowrap">{{ $row['end_date'] !== '' ? $row['end_date'] : '—' }}</td>
                            @endif
                            @foreach ($band as $column)
                                @if ($column['cancelled'])
                                    <td>{{ $row['cancelled'] }}</td>
                                @else
                                    <td>{{ $row['counts'][$column['id']] ?? 0 }}</td>
                                @endif
                            @endforeach
                        </tr>
                    </tbody>
                @endforeach
                <tbody>
                    <tr class="matrix-total">
                        <td class="matrix-label">Total</td>
                        @if ($showEnd)
                            <td></td>
                        @endif
                        @foreach ($band as $column)
                            @if ($column['cancelled'])
                                <td>{{ $data['cancelled_total'] }}</td>
                            @else
                                <td>{{ $data['column_totals'][$column['id']] ?? 0 }}</td>
                            @endif
                        @endforeach
                    </tr>
                </tbody>
            </table>
        @endforeach
    @endif

    <template data-page-continued>
        @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'continued' => true])
    </template>
</div>
