@php
    $data = $block['data'];
@endphp

@if ($data['candidate_bands'] === [] || ($data['candidate_bands'][0]['sections'] ?? []) === [])
    <div class="module-intro">
        <h2 class="section-header">{{ $data['heading'] }}</h2>
    </div>
    <p class="placeholder-note">No certification requirements in this report.</p>
@else
    @foreach ($data['candidate_bands'] as $band)
        @php
            $candidateCount = count($band['candidates']);
            $tableSpan = 3 + ($candidateCount * 7);
        @endphp
        <div @class(['cert-band-break' => ! $loop->first]) @unless ($loop->first) data-page-break @endunless>
            <div class="module-intro">
                <h2 class="section-header">{{ $loop->first ? $data['heading'] : $data['heading'].' (continued)' }}</h2>
            </div>

            <table class="matrix cert-matrix">
                <thead>
                    <tr>
                        <th class="matrix-label" rowspan="2">Requirement</th>
                        <th rowspan="2">Cert.</th>
                        <th rowspan="2">Re-Cert.</th>
                        @foreach ($band['candidates'] as $candidate)
                            <th class="matrix-candidate" colspan="7">{{ $candidate['name'] }}</th>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($band['candidates'] as $candidate)
                            <th class="matrix-subhead">Prev.</th>
                            <th class="matrix-subhead">Q1</th>
                            <th class="matrix-subhead">Q2</th>
                            <th class="matrix-subhead">Q3</th>
                            <th class="matrix-subhead">Q4</th>
                            <th class="matrix-subhead">Total</th>
                            <th class="matrix-subhead">%</th>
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

            @foreach ($data['footnotes'] as $footnote)
                <p class="matrix-note">{{ $footnote }}</p>
            @endforeach
        </div>
    @endforeach
@endif
