{{-- The export dialog's body. The script fills in the unsaved sections and what's left to fix. --}}
@php
    $check = \App\Support\Reports\ReportExportCheck::rows($report, $blocks);
    $exports = $report->reportRequests()->pluck('created_at');
@endphp

<input type="hidden" name="revision" value="{{ $report->revision() }}" form="report-export-form">
<div class="app-confirm-heading report-check-heading">
    <span class="app-confirm-icon" aria-hidden="true"><i class="bi bi-file-earmark-pdf"></i></span>
    <div>
        <h2 id="report-export-heading">Export {{ $report->title }}</h2>
        <p>
            Saved <time datetime="{{ $report->updated_at?->toIso8601String() }}" data-check-time>{{ $report->updated_at?->format('M j, Y') }}</time>
            · {{ $exports->count() }} {{ \Illuminate\Support\Str::plural('export', $exports->count()) }}@if ($exports->isNotEmpty()), last <time datetime="{{ $exports->max()->toIso8601String() }}" data-check-time>{{ $exports->max()->format('M j, Y') }}</time>@endif
        </p>
    </div>
</div>

<section class="report-check-group report-check-group--live" data-check-waiting hidden>
    <h3 class="report-check-title"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i>The PDF will differ from your pages<span></span></h3>
</section>

<section class="report-check-group report-check-group--live" data-check-updates hidden>
    <h3 class="report-check-title">
        <i class="bi bi-bell-fill" aria-hidden="true"></i>Updated, not viewed yet
        <button type="button" class="btn btn-link btn-sm" data-mark-all>Mark all as viewed</button>
        <span></span>
    </h3>
</section>

<section class="report-check-group report-check-group--fix" data-check-fixes hidden>
    <h3 class="report-check-title"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>Fix before exporting<span data-check-fix-count></span></h3>
    <div class="report-check-row" data-check-unsaved hidden>
        <div class="report-check-text"><strong></strong><span></span></div>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-check-save>Save all</button>
    </div>
    @foreach ($check['fix'] as $row)
        @include('reports.partials.export-check-row', ['kind' => 'fix'])
    @endforeach
</section>

@if ($check['warnings'] !== [])
    <section class="report-check-group report-check-group--warning" data-check-warnings>
        <h3 class="report-check-title"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>Worth a look<span>{{ count($check['warnings']) }}</span></h3>
        @foreach ($check['warnings'] as $row)
            @include('reports.partials.export-check-row', ['kind' => 'warning'])
        @endforeach
    </section>
@endif

<div class="alert alert-success mb-0" data-check-ready hidden>Looks good. Ready to export.</div>

@if ($check['ignored'] !== [])
    <details class="report-check-ignored" data-check-ignored>
        <summary>{{ count($check['ignored']) }} ignored {{ \Illuminate\Support\Str::plural('warning', count($check['ignored'])) }}</summary>
        <div class="report-check-group">
            @foreach ($check['ignored'] as $row)
                @include('reports.partials.export-check-row', ['kind' => 'ignored'])
            @endforeach
        </div>
    </details>
@endif

<p class="report-check-note">Each export is saved with the agreement, so you can download it again.</p>
