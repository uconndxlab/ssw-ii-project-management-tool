@php
    $data = $block['data'];
@endphp

<div class="module-intro">
    <h2 class="section-header">{{ $data['heading'] }}</h2>
</div>

@forelse ($data['entries'] as $entry)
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
@empty
    <p class="placeholder-note">No activities in this period.</p>
@endforelse
