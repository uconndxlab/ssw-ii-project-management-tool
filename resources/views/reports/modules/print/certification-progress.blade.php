@php
    $data = $block['data'];
    $landscape = ($block['orientation'] ?? null) === 'landscape';
    $contentWidth = \App\Support\Reports\ReportPagePacker::contentWidth($landscape);
    $mm = fn (float $width): string => number_format($width, 2, '.', '');
    $colWidth = fn (float $width): string => \App\Support\Reports\ReportPagePacker::cellWidth($width, 'cert-matrix');
@endphp

<div class="report-flow" data-page-flow>
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading']])

    @if ($data['candidate_bands'] === [])
        <p class="placeholder-note">{{ $data['empty_message'] }}</p>
    @else
        @foreach ($data['candidate_bands'] as $band)
            @php
                $candidateCount = count($band['candidates']);
                $tableSpan = 3 + ($candidateCount * 7);
                $slotCount = $candidateCount * 7;
                // Requirement 50mm + Cert. 14mm + Re-Cert. 14mm. The rest is split across each candidate's 7 columns.
                $slot = $slotCount > 0 ? ($contentWidth - 78.0) / $slotCount : 0.0;
                $slots = [];
                $used = 78.0;
                foreach (range(0, max(0, $slotCount - 1)) as $index) {
                    if ($index === $slotCount - 1) {
                        $slots[] = round($contentWidth - $used, 2);

                        break;
                    }

                    $width = round($slot, 2);
                    $slots[] = $width;
                    $used += $width;
                }
                $candidateSlots = array_chunk($slots, 7);
            @endphp
            <table class="matrix cert-matrix" data-page-set style="width: {{ $mm($contentWidth) }}mm;">
                <colgroup data-page-repeat>
                    <col style="width: {{ $colWidth(50) }}mm">
                    <col style="width: {{ $colWidth(14) }}mm">
                    <col style="width: {{ $colWidth(14) }}mm">
                    @foreach ($slots as $width)
                        <col style="width: {{ $colWidth($width) }}mm">
                    @endforeach
                </colgroup>
                <thead data-page-repeat>
                    <tr>
                        <th class="matrix-label" rowspan="2" style="width: {{ $colWidth(50) }}mm;">Requirement</th>
                        <th rowspan="2" style="width: {{ $colWidth(14) }}mm;">Cert.</th>
                        <th rowspan="2" style="width: {{ $colWidth(14) }}mm;">Re-Cert.</th>
                        @foreach ($band['candidates'] as $candidateIndex => $candidate)
                            <th class="matrix-band" colspan="7" style="width: {{ $colWidth(array_sum($candidateSlots[$candidateIndex])) }}mm;">{{ $candidate['name'] }}</th>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($slots as $index => $width)
                            <th style="width: {{ $colWidth($width) }}mm;">{{ ['Prev.', 'Q1', 'Q2', 'Q3', 'Q4', 'Total', '%'][$index % 7] }}</th>
                        @endforeach
                    </tr>
                </thead>
                @foreach ($band['sections'] as $section)
                    <tbody>
                        <tr class="matrix-group">
                            <td colspan="{{ $tableSpan }}">{{ $section['heading'] }}</td>
                        </tr>
                        @foreach ($section['rows'] as $row)
                            <tr>
                                <td class="matrix-label">{{ $row['label'] }}</td>
                                <td>{{ $row['cert'] }}</td>
                                <td>{{ $row['recert'] }}</td>
                                @foreach ($row['cells'] as $cell)
                                    @if ($cell['not_enrolled'])
                                        <td class="cert-unenrolled" colspan="7">—</td>
                                    @else
                                        <td>{{ $cell['prev'] }}</td>
                                        <td>{{ $cell['q1'] }}</td>
                                        <td>{{ $cell['q2'] }}</td>
                                        <td>{{ $cell['q3'] }}</td>
                                        <td>{{ $cell['q4'] }}</td>
                                        <td>{{ $cell['total'] }}</td>
                                        <td>{{ $cell['percent'] === null ? '—' : $cell['percent'].'%' }}</td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        @endforeach

        @foreach ($data['footnotes'] as $footnote)
            <p class="matrix-note">{{ $footnote }}</p>
        @endforeach
    @endif

    <template data-page-continued>
        @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'continued' => true])
    </template>
</div>
