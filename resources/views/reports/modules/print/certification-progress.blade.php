@php
    $data = $block['data'];
    $pages = $data['pages'] ?? $data['candidate_bands'];
@endphp

@if ($data['candidate_bands'] === [])
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'page' => 1, 'of' => 1])
    <p class="placeholder-note">{{ $data['empty_message'] }}</p>
@else
    @foreach ($pages as $pageBands)
        <div @class(['report-page-chunk' => ! $loop->first, 'report-keep-together' => $loop->first && ($block['share_page'] ?? false)]) @unless ($loop->first) data-page-break @endunless>
            @include('reports.modules.print.partials.section-heading', [
                'heading' => $data['heading'],
                'page' => $loop->iteration,
                'of' => count($pages),
            ])

            @foreach ($pageBands as $band)
                @php
                    $candidateCount = count($band['candidates']);
                    $tableSpan = 3 + ($candidateCount * 7);
                @endphp
                <table class="matrix cert-matrix">
                    <thead>
                        <tr>
                            <th class="matrix-label" rowspan="2">Requirement</th>
                            <th rowspan="2">Cert.</th>
                            <th rowspan="2">Re-Cert.</th>
                            @foreach ($band['candidates'] as $candidate)
                                <th class="matrix-band" colspan="7">{{ $candidate['name'] }}</th>
                            @endforeach
                        </tr>
                        <tr>
                            @foreach ($band['candidates'] as $candidate)
                                <th>Prev.</th>
                                <th>Q1</th>
                                <th>Q2</th>
                                <th>Q3</th>
                                <th>Q4</th>
                                <th>Total</th>
                                <th>%</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($band['sections'] as $section)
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
                        @endforeach
                    </tbody>
                </table>
            @endforeach

            @if ($loop->last)
                @foreach ($data['footnotes'] as $footnote)
                    <p class="matrix-note">{{ $footnote }}</p>
                @endforeach
            @endif
        </div>
    @endforeach
@endif
