@php
    $data = $block['data'];
    $pages = $data['pages'] ?? ($data['rows'] === [] ? [] : [$data['rows']]);
@endphp

@if ($pages === [])
    @include('reports.modules.print.partials.section-heading', ['heading' => $data['heading'], 'page' => 1, 'of' => 1])
    <p class="placeholder-note">No activities in this period.</p>
@else
    @foreach ($pages as $pageRows)
        <div @class(['report-page-chunk' => ! $loop->first, 'report-keep-together' => $loop->first && ($block['share_page'] ?? false)]) @unless ($loop->first) data-page-break @endunless>
            @include('reports.modules.print.partials.section-heading', [
                'heading' => $data['heading'],
                'page' => $loop->iteration,
                'of' => count($pages),
            ])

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
                    @foreach ($pageRows as $row)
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
        </div>
    @endforeach
@endif
