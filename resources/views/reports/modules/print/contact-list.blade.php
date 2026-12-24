@php
    $data = $block['data'];
    $columns = ['date' => 'Date'];
    if ($data['show_deliverable']) {
        $columns['deliverable'] = 'Deliverable';
    }
    if ($data['show_contact']) {
        $columns['contact'] = 'Contact';
    }
    if ($data['show_organizations']) {
        $columns['organizations'] = 'Organizations';
    }
    if ($data['show_model']) {
        $columns['model'] = 'Model';
    }
    $colWidth = fn (string $key): string => \App\Support\Reports\ReportPagePacker::cellWidth($data['column_widths'][$key], 'report-table');
@endphp

<div class="report-flow" data-page-flow>
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading']])

    @if ($data['rows'] === [])
        <p class="placeholder-note">No activities in this period.</p>
    @else
        <table class="report-table" data-page-set style="width:100%">
            <colgroup data-page-repeat>
                @foreach (array_keys($columns) as $key)
                    <col style="width: {{ $colWidth($key) }}mm">
                @endforeach
            </colgroup>
            <thead data-page-repeat>
                <tr>
                    @foreach ($columns as $key => $label)
                        <th style="width: {{ $colWidth($key) }}mm">{{ $label }}</th>
                    @endforeach
                </tr>
            </thead>
            @foreach ($data['rows'] as $row)
                <tbody>
                    <tr>
                        <td>{{ $row['date'] }}@if ($row['cancelled'])<br><span class="row-cancelled">&nbsp;Cancelled&nbsp;</span>@endif</td>
                        @if ($data['show_deliverable'])
                            <td>{{ $row['deliverable'] }}</td>
                        @endif
                        @if ($data['show_contact'])
                            <td>{{ $row['contact'] }}</td>
                        @endif
                        @if ($data['show_organizations'])
                            <td>{{ $row['organizations'] !== '' ? $row['organizations'] : '—' }}</td>
                        @endif
                        @if ($data['show_model'])
                            <td>{{ $row['model'] !== '' ? $row['model'] : '—' }}</td>
                        @endif
                    </tr>
                </tbody>
            @endforeach
        </table>
    @endif

    <template data-page-continued>
        @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'continued' => true])
    </template>
</div>
