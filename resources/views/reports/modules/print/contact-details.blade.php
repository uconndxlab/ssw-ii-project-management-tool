@php
    $data = $block['data'];
    $contentWidth = \App\Support\Reports\ReportPagePacker::contentWidth(($block['orientation'] ?? null) === 'landscape');
    $labelWidth = \App\Support\Reports\ReportPagePacker::cellWidth($contentWidth * 0.22, 'detail-card');
    $valueWidth = \App\Support\Reports\ReportPagePacker::cellWidth($contentWidth * 0.78, 'detail-card');
@endphp

<div class="report-flow" data-page-flow>
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading']])

    @if ($data['entries'] === [])
        <p class="placeholder-note">No activities in this period.</p>
    @else
        @foreach ($data['entries'] as $entry)
            {{-- One width per column: conflicting cell widths resolve differently in the browser and mPDF. Padding is 8px a side. --}}
            {{-- autosize="1" stops mPDF shrinking the text to squeeze a card onto the page. --}}
            <table class="detail-card" autosize="1">
                <colgroup>
                    <col style="width: {{ $labelWidth }}mm">
                    <col style="width: {{ $valueWidth }}mm">
                </colgroup>
                <tr class="detail-banner">
                    <td class="detail-date" style="width: {{ $labelWidth }}mm">{{ $entry['date'] }}</td>
                    <td class="detail-title" style="width: {{ $valueWidth }}mm">{{ $entry['title'] }}@if ($entry['parents'] !== '')<br><span class="detail-parents">{{ $entry['parents'] }}</span>@endif</td>
                </tr>
                @if ($entry['organizations'] !== '')
                    <tr>
                        <th style="width: {{ $labelWidth }}mm">Organizations</th>
                        <td>{{ $entry['organizations'] }}</td>
                    </tr>
                @endif
                <tr>
                    <th style="width: {{ $labelWidth }}mm">Attendees</th>
                    <td>{{ $entry['attendees'] !== '' ? $entry['attendees'] : '—' }}</td>
                </tr>
                <tr>
                    <th style="width: {{ $labelWidth }}mm">Summary</th>
                    <td>{{ $entry['summary'] !== '' ? $entry['summary'] : '—' }}</td>
                </tr>
                @foreach ($entry['extra_fields'] as $field)
                    <tr>
                        <th style="width: {{ $labelWidth }}mm">{{ $field['label'] }}</th>
                        <td>{{ $field['value'] }}</td>
                    </tr>
                @endforeach
            </table>
        @endforeach
    @endif

    <template data-page-continued>
        @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'continued' => true])
    </template>
</div>
