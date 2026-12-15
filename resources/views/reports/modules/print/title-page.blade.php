@php
    $data = $block['data'];
@endphp

<table class="cover-spacer">
    <tr>
        <td height="120">&nbsp;</td>
    </tr>
</table>

<h1 class="cover-title">{{ $data['agreement_title'] }}</h1>
@if ($data['subtitle'] !== '')
    <p class="cover-subtitle">{{ $data['subtitle'] }}</p>
@endif

<table class="cover-accent">
    <tr>
        <td>&nbsp;</td>
    </tr>
</table>

<table class="cover-meta">
    <tr>
        <th>Reporting period</th>
        <td>{{ $data['period_label'] }}</td>
    </tr>
    <tr>
        <th>{{ $data['people_heading'] }}</th>
        <td>
            @if ($data['people'] !== [])
                <p class="cover-people">
                    @foreach ($data['people'] as $person)
                        {{ $person }}@if (! $loop->last)<br>@endif
                    @endforeach
                </p>
            @else
                <p class="placeholder-note">None listed</p>
            @endif
            @if (! ($data['is_pdf'] ?? false) && filled($data['resolved_source_note']))
                <p class="cover-note">{{ $data['resolved_source_note'] }}</p>
            @endif
        </td>
    </tr>
    @if ($data['show_program_badges'] && $data['programs']->isNotEmpty())
        <tr>
            <th>Programs</th>
            <td>{{ $data['programs']->pluck('name')->join(', ') }}</td>
        </tr>
    @endif
</table>
