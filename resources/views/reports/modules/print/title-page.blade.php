@php
    $data = $block['data'];
@endphp

<table class="cover-band">
    <tr>
        <td>
            <p class="cover-school">UConn School of Social Work</p>
            <p class="cover-org">Innovate Impact</p>
        </td>
    </tr>
</table>
<table class="cover-rule">
    <tr>
        <td>&nbsp;</td>
    </tr>
</table>

<h1 class="cover-title">{{ $data['agreement_title'] }}</h1>
@if ($data['subtitle'] !== '')
    <p class="cover-subtitle">{{ $data['subtitle'] }}</p>
@endif

<table class="cover-meta">
    <tr>
        <th>Reporting Period</th>
        <td>{{ $data['period_label'] }}</td>
    </tr>
    <tr>
        <th>{{ $data['people_heading'] }}</th>
        <td>
            @if ($data['people'] !== [])
                <ul class="cover-people">
                    @foreach ($data['people'] as $person)
                        <li>{{ $person }}</li>
                    @endforeach
                </ul>
            @else
                <p class="placeholder-note">None listed</p>
            @endif
            @if (! ($data['is_pdf'] ?? false) && filled($data['resolved_source_note']))
                <p class="cover-note">{{ $data['resolved_source_note'] }}</p>
            @endif
        </td>
    </tr>
</table>

@if ($data['show_program_badges'] && $data['programs']->isNotEmpty())
    <p class="program-kicker">Involved Programs</p>
    <table class="program-badges">
        @foreach ($data['programs']->chunk(3) as $row)
            <tr>
                @foreach ($row as $program)
                    <td>
                        <span class="program-badge"><span class="program-badge-mark" aria-hidden="true"></span>{{ $program->name }}</span>
                    </td>
                @endforeach
            </tr>
        @endforeach
    </table>
@endif
