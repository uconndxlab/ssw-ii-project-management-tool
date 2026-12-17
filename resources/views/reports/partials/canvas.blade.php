@if ($blocks === [])
    <article class="report-paper-sheet report-paper-sheet--empty">
        <div class="report-paper-scope report-paper-empty">
            <h2 class="h4">This report is empty</h2>
            <p>Start with the standard agreement report, or add one section at a time.</p>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary" data-apply-starter>Add standard agreement report</button>
                <div class="dropdown">
                    <button type="button" class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false">Add a section</button>
                    @include('reports.partials.add-section-menu')
                </div>
            </div>
        </div>
    </article>
@else
    @foreach ($blocks as $block)
        <section @class(['report-sheet', 'report-sheet--landscape' => $block['orientation'] === 'landscape']) data-canvas-block="{{ $block['id'] }}" data-block-type="{{ $block['type'] }}" data-block-label="{{ $block['module']->label() }}" data-orientation="{{ $block['orientation'] }}" @if ($block['share_page']) data-share-page @endif>
            <div class="report-paper-label" data-paper-label>
                <span>{{ $loop->iteration }} · {{ $block['module']->label() }}</span>
                <button type="button" class="btn btn-link btn-sm" data-edit-block="{{ $block['id'] }}">Edit</button>
            </div>
            <article class="report-paper-sheet" data-open-block="{{ $block['id'] }}">
                <div class="report-paper-scope">
                    @if ($loop->first && $block['type'] !== 'title_page')
                        @include('reports.pdf.banner', ['report' => $report])
                    @endif
                    @include($block['module']->printView(), ['block' => $block, 'report' => $report])
                </div>
            </article>
        </section>
    @endforeach
@endif
