@php
    $data = $block['data'];
    $isPdf = (bool) $data['is_pdf'];
@endphp

<h2 class="section-header">{{ $data['heading'] }}</h2>

@if (! $data['has_any_items'] && ! $isPdf)
    <p class="placeholder-note">Add strengths and action items for each group.</p>
@endif

@foreach ($data['groups'] as $group)
    @php
        $blank = $group['strengths'] === [] && $group['action_items'] === [];
    @endphp
    @if ($blank && $isPdf)
        @continue
    @endif

    <h3 class="group-heading">{{ $group['label'] }}</h3>
    <table class="bullet-pair">
        <tr>
            <td>
                <h3>Strengths</h3>
                @if ($group['strengths'] !== [])
                    <ul>
                        @foreach ($group['strengths'] as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                @elseif (! $isPdf)
                    <p class="placeholder-note">None yet.</p>
                @endif
            </td>
            <td>
                <h3>Action Items</h3>
                @if ($group['action_items'] !== [])
                    <ul>
                        @foreach ($group['action_items'] as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                @elseif (! $isPdf)
                    <p class="placeholder-note">None yet.</p>
                @endif
            </td>
        </tr>
    </table>
@endforeach
