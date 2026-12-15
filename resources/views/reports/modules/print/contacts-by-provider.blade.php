@php
    $data = $block['data'];
@endphp

<div class="module-intro">
    <h2 class="section-header">{{ $data['heading'] }}</h2>
</div>

@if ($data['rows'] === [])
    <p class="placeholder-note">{{ $data['empty_message'] }}</p>
@else
    <table class="matrix provider-matrix">
        <thead>
            <tr class="matrix-band">
                {{-- mPDF's auto layout squeezes the name column; a fixed width keeps provider names to two lines. --}}
                <th class="matrix-label" style="width: 34mm;">Provider</th>
                @if ($data['show_end_date_column'])
                    <th class="matrix-label">
                        End date
                        @if ($data['end_date_column_sublabel'] !== '')
                            <br><span class="column-sublabel">{{ $data['end_date_column_sublabel'] }}</span>
                        @endif
                    </th>
                @endif
                @foreach ($data['columns'] as $column)
                    <th>{{ $column['name'] }}</th>
                @endforeach
                @if ($data['include_cancelled_column'])
                    <th>{{ $data['cancelled_column_label'] }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($data['rows'] as $row)
                <tr>
                    <td class="matrix-label">{{ $row['name'] }}</td>
                    @if ($data['show_end_date_column'])
                        <td class="matrix-label" nowrap="nowrap">{{ $row['end_date'] !== '' ? $row['end_date'] : '—' }}</td>
                    @endif
                    @foreach ($data['columns'] as $column)
                        <td>{{ $row['counts'][$column['id']] ?? 0 }}</td>
                    @endforeach
                    @if ($data['include_cancelled_column'])
                        <td>{{ $row['cancelled'] }}</td>
                    @endif
                </tr>
            @endforeach
            <tr class="matrix-total">
                <td class="matrix-label">Total</td>
                @if ($data['show_end_date_column'])
                    <td></td>
                @endif
                @foreach ($data['columns'] as $column)
                    <td>{{ $data['column_totals'][$column['id']] ?? 0 }}</td>
                @endforeach
                @if ($data['include_cancelled_column'])
                    <td>{{ $data['cancelled_total'] }}</td>
                @endif
            </tr>
        </tbody>
    </table>
@endif
