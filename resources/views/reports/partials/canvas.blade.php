@if ($blocks === [])
    <article class="report-paper-sheet report-paper-sheet--empty">
        <div class="report-paper-scope report-paper-empty">
            <h2 class="h4">This report is empty</h2>
            <p>Add sections one at a time.</p>
            <div class="d-flex flex-wrap gap-2">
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
                @foreach ([true, false] as $stops)
                    @php
                        $issues = array_values(array_filter($block['issues'], fn ($issue) => $issue->stops === $stops));
                        $status = count($issues).' '.\Illuminate\Support\Str::plural($stops ? 'error' : 'warning', count($issues));
                        $details = implode("\n", array_map(fn ($issue) => trim($issue->title.'. '.$issue->detail), $issues));
                    @endphp
                    @if ($issues)
                        <span @class(['report-page-note', $stops ? 'is-stop' : 'is-warning']) title="{{ $details }}">
                            <span><i class="bi {{ $stops ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill' }}" aria-hidden="true"></i>{{ $status }}</span>
                            <button type="button" data-edit-block="{{ $block['id'] }}" data-edit-field="{{ $issues[0]->field }}" aria-label="Open first field, {{ $status }}. {{ $details }}">
                                <i class="bi bi-chevron-right" aria-hidden="true"></i>
                            </button>
                        </span>
                    @endif
                @endforeach
                <span class="report-page-note" data-outdated-tab="{{ $block['id'] }}" hidden>
                    <span><i class="bi bi-clock-history" aria-hidden="true"></i><span></span></span>
                    <button type="button" data-refresh-section="{{ $block['id'] }}"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i></button>
                </span>
                <span class="report-page-note" data-updated-tab="{{ $block['id'] }}" hidden>
                    <span><i class="bi bi-bell-fill" aria-hidden="true"></i><span></span></span>
                    <button type="button" data-mark-viewed="{{ $block['id'] }}"><i class="bi bi-check-lg" aria-hidden="true"></i></button>
                </span>
                <span class="report-page-note" data-unsaved-mark="{{ $block['id'] }}" hidden><span class="report-unsaved">Unsaved</span></span>
            </div>
            @foreach (array_filter($block['issues'], fn ($issue) => $issue->replacesPage) as $missing)
                <div class="report-missing-card app-callout app-callout--danger" data-open-block="{{ $block['id'] }}">
                    <i class="bi bi-exclamation-octagon-fill app-callout-icon" aria-hidden="true"></i>
                    <div class="app-callout-body">
                        <div class="app-callout-title">{{ $missing->title }}</div>
                        {{ $missing->detail }}
                    </div>
                </div>
            @endforeach
            @unless (array_any($block['issues'], fn ($issue) => $issue->replacesPage))
                <article class="report-paper-sheet" data-open-block="{{ $block['id'] }}">
                    <div class="report-paper-scope">
                        @if ($loop->first && $block['type'] !== 'title_page')
                            @include('reports.pdf.banner', ['report' => $report])
                        @endif
                        @include($block['module']->printView(), ['block' => $block, 'report' => $report])
                    </div>
                </article>
            @endunless
        </section>
    @endforeach
@endif
