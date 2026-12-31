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
    @if ($data['people'] !== [])
        <tr>
            <th>{{ $data['people_heading'] }}</th>
            <td>
                <p class="cover-people">
                    @foreach ($data['people'] as $person)
                        {{ $person }}@if (! $loop->last)<br>@endif
                    @endforeach
                </p>
            </td>
        </tr>
    @endif
    @if ($data['show_program_badges'] && $data['programs']->isNotEmpty())
        <tr>
            <th>Programs</th>
            <td>{{ $data['programs']->pluck('name')->join(', ') }}</td>
        </tr>
    @endif
</table>
