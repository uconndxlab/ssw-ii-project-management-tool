<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $report->title }}</title>
    @include('reports.pdf.styles')
</head>
<body>
    @foreach ($blocks === [] ? [null] : $blocks as $block)
        <section class="report-page {{ is_array($block) && $block['orientation'] === 'landscape' ? 'report-page--landscape' : '' }} {{ $loop->last ? '' : 'report-page--break' }}">
            @include('reports.pdf.section', [
                'block' => $block,
                'report' => $report,
                'isFirst' => $loop->first,
            ])
        </section>
    @endforeach
</body>
</html>
