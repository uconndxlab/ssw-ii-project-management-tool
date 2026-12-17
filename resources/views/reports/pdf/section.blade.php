@if ($isFirst && (! is_array($block) || ($block['type'] ?? null) !== 'title_page'))
    @include('reports.pdf.banner', ['report' => $report])
@endif
@if (is_array($block))
    @php
        $pages = $block['data']['pages'] ?? null;
        $paginatesItself = is_array($pages) && $pages !== [];
        $sharePage = ($block['share_page'] ?? false) === true;
    @endphp
    @if ($sharePage)
        {{-- The gap sits outside the kept-together block, so mPDF measures only the section itself. --}}
        <div class="report-shared-section">
            @if ($paginatesItself)
                @include($block['module']->printView(), ['block' => $block, 'report' => $report])
            @else
                <div class="report-keep-together">
                    @include($block['module']->printView(), ['block' => $block, 'report' => $report])
                </div>
            @endif
        </div>
    @else
        @include($block['module']->printView(), ['block' => $block, 'report' => $report])
    @endif
@endif
