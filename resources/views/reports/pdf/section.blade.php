@if ($isFirst && (! is_array($block) || ($block['type'] ?? null) !== 'title_page'))
    @include('reports.pdf.banner', ['report' => $report])
@endif
@if (is_array($block))
    @include($block['module']->printView(), ['block' => $block, 'report' => $report])
@endif
