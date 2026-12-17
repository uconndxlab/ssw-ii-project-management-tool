@php
    $data = $block['data'];
    $pages = $data['pages'] ?? ($data['entries'] === [] ? [] : [$data['entries']]);
@endphp

@if ($pages === [])
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'page' => 1, 'of' => 1])
    <p class="placeholder-note">No activities in this period.</p>
@else
    @foreach ($pages as $pageEntries)
        <div @class(['report-page-chunk' => ! $loop->first, 'report-keep-together' => $loop->first && ($block['share_page'] ?? false)]) @unless ($loop->first) data-page-break @endunless>
            @include('reports.modules.print.partials.section-heading', [
                'heading' => $data['heading'],
                'page' => $loop->iteration,
                'of' => count($pages),
            ])

            @if ($loop->first && $data['no_extras'])
                <p class="placeholder-note">No additional logging fields selected.</p>
            @endif
            @foreach ($pageEntries as $entry)
                <table class="detail-card">
                    <tr class="detail-banner">
                        <td class="detail-date">{{ $entry['date'] }}</td>
                        <td class="detail-title">{{ $entry['title'] }}</td>
                    </tr>
                    @if ($entry['organizations'] !== '')
                        <tr>
                            <th>Organizations</th>
                            <td>{{ $entry['organizations'] }}</td>
                        </tr>
                    @endif
                    <tr>
                        <th>Attendees</th>
                        <td>{{ $entry['attendees'] !== '' ? $entry['attendees'] : '—' }}</td>
                    </tr>
                    <tr>
                        <th>Summary</th>
                        <td>{{ $entry['summary'] !== '' ? $entry['summary'] : '—' }}</td>
                    </tr>
                    @foreach ($entry['extra_fields'] as $field)
                        <tr>
                            <th>{{ $field['label'] }}</th>
                            <td>{{ $field['value'] }}</td>
                        </tr>
                    @endforeach
                </table>
            @endforeach
        </div>
    @endforeach
@endif
