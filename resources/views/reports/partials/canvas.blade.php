@if ($blocks === [])
    <article class="report-paper-sheet report-paper-sheet--empty">
        <div class="report-paper-scope report-paper-empty">
            <h2 class="h4">This report is empty</h2>
            <p>Start with the standard agreement report, or add one section at a time.</p>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-primary" data-apply-starter>Add standard agreement report</button>
                <button type="button" class="btn btn-outline-primary" data-focus-add-section>Add a section</button>
            </div>
        </div>
    </article>
@else
    @foreach ($blocks as $block)
        <section class="report-sheet" data-canvas-block="{{ $block['id'] }}" data-block-label="{{ $block['module']->label() }}">
            <div class="report-paper-label" data-paper-label>
                <span>{{ $loop->iteration }} · {{ $block['module']->label() }}</span>
                <button type="button" class="btn btn-link btn-sm" data-edit-block="{{ $block['id'] }}">Edit</button>
            </div>
            <article class="report-paper-sheet" data-open-block="{{ $block['id'] }}">
                <div class="report-paper-scope">
                    @include($block['module']->printView(), ['block' => $block, 'report' => $report])
                </div>
            </article>
        </section>
    @endforeach
@endif
