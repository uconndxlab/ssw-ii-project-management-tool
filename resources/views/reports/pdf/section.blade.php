@if ($isFirst && (! is_array($block) || ($block['type'] ?? null) !== 'title_page'))
    <header class="report-banner">
        <p class="report-kicker">Agreement report</p>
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
@endif
@if (is_array($block))
    @include($block['module']->printView(), ['block' => $block, 'report' => $report])
@endif
