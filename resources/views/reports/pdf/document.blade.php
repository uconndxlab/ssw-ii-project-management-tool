<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $report->title }}</title>
    @include('reports.pdf.styles')
</head>
<body>
    @if (is_string($pagedHtml ?? null))
        {!! $pagedHtml !!}
    @else
    @foreach ($blocks === [] ? [null] : $blocks as $block)
        @php
            $pageClasses = ['report-page'];
            if (is_array($block) && $block['orientation'] === 'landscape') {
                $pageClasses[] = 'report-page--landscape';
            }
            if (! $loop->first && (! is_array($block) || $block['share_page'] !== true)) {
                $pageClasses[] = 'report-page--new';
            }
        @endphp
        <section class="{{ implode(' ', $pageClasses) }}">
            @if (is_array($block) && $block['share_page'] === true)
                <div class="report-shared-section">
                    @include('reports.pdf.section', [
                        'block' => $block,
                        'report' => $report,
                        'isFirst' => $loop->first,
                    ])
                </div>
            @else
                @include('reports.pdf.section', [
                    'block' => $block,
                    'report' => $report,
                    'isFirst' => $loop->first,
                ])
            @endif
        </section>
    @endforeach
    @endif
</body>
</html>
