<header class="report-banner">
    <h1 class="report-title">{{ $report->title }}</h1>
    @if ($report->period_start || $report->period_end)
        <p class="report-period">
            @if ($report->period_start)
                {{ $report->period_start->format('F j, Y') }}
            @endif
            @if ($report->period_start && $report->period_end)
                to
            @endif
            @if ($report->period_end)
                {{ $report->period_end->format('F j, Y') }}
            @endif
        </p>
    @endif
</header>
