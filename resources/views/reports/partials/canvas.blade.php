@if ($blocks === [])
    <article class="report-paper-sheet">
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
        <article class="report-paper-sheet {{ $block['orientation'] === 'landscape' ? 'report-paper-sheet--landscape' : '' }}" data-canvas-block="{{ $block['id'] }}" data-block-label="{{ $block['module']->label() }}">
            <div class="report-paper-chrome">
                <span>Section {{ $loop->iteration }} · {{ $block['module']->label() }} · {{ ucfirst($block['orientation']) }}</span>
                <span class="report-paper-chrome-actions">
                    <button type="button" class="btn btn-sm btn-outline-primary" data-edit-block="{{ $block['id'] }}">Edit section</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-remove-block="{{ $block['id'] }}">Remove</button>
                </span>
            </div>
            <div class="report-paper-scope" data-open-block="{{ $block['id'] }}">
                @include($block['module']->printView(), ['block' => $block, 'report' => $report])
            </div>
        </article>
    @endforeach
@endif
