@php
    $data = $block['data'];
@endphp

<div class="module-intro">
    <h2 class="section-header">{{ $data['heading'] }}</h2>
</div>

@if ($data['rows'] === [])
    <p class="placeholder-note">No activities in this period.</p>
@else
    <table class="report-table">
        <thead>
            <tr>
                <th>Date</th>
                <th>Deliverable</th>
                <th>Contact</th>
                @if ($data['show_organizations'])
                    <th>Organizations</th>
                @endif
                @if ($data['show_model'])
                    <th>Model</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($data['rows'] as $row)
                <tr>
                    <td>{{ $row['date'] }}</td>
                    <td>{{ $row['deliverable'] }}</td>
                    <td>{{ $row['contact'] }}</td>
                    @if ($data['show_organizations'])
                        <td>{{ $row['organizations'] !== '' ? $row['organizations'] : '—' }}</td>
                    @endif
                    @if ($data['show_model'])
                        <td>{{ $row['model'] !== '' ? $row['model'] : '—' }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
