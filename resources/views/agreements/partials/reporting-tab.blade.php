<section class="card shadow-sm entity-show-card mb-4" aria-labelledby="report-drafts-heading">
    <div class="card-header py-2 px-3 d-flex align-items-center justify-content-between gap-2 flex-wrap">
        <div class="d-flex align-items-center gap-2">
            <h2 class="h5 mb-0" id="report-drafts-heading">Agreement PDF Reports (Drafts)</h2>
            @if ($reports->isNotEmpty())
                <span class="app-count">{{ $reports->count() }}</span>
            @endif
        </div>
        <div class="d-flex flex-wrap gap-2">
            <form method="POST" action="{{ route('agreements.report-builder.store', $agreement) }}">
                @csrf
                <button type="submit" class="btn btn-outline-primary btn-sm">New blank report</button>
            </form>
            <form method="POST" action="{{ route('agreements.report-builder.store', $agreement) }}">
                @csrf
                <input type="hidden" name="starter" value="1">
                <button type="submit" class="btn btn-primary btn-sm">New standard report</button>
            </form>
        </div>
    </div>
    <div class="card-body">
        @if ($reports->isEmpty())
            <p class="text-muted mb-0">No draft reports yet. Start a blank report, or add the standard agreement sections.</p>
        @else
            <div class="table-responsive app-embedded-table">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th scope="col">Title</th>
                            <th scope="col">Reporting period</th>
                            <th scope="col">Sections</th>
                            <th scope="col">Last updated</th>
                            <th class="app-col-actions" scope="col"><span class="visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($reports as $report)
                            @php $actionKey = 'report-draft-'.$report->id; @endphp
                            <tr>
                                <td>
                                    <a class="app-link" href="{{ route('agreements.report-builder.edit', [$agreement, $report]) }}">{{ $report->title }}</a>
                                </td>
                                <td class="text-nowrap">
                                    @if ($report->period_start || $report->period_end)
                                        {{ $report->period_start?->format('M j, Y') ?? '—' }} to {{ $report->period_end?->format('M j, Y') ?? '—' }}
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td>{{ count($report->blocks()) }}</td>
                                <td class="text-nowrap">
                                    {{ $report->updated_at?->format('M j, Y') }}
                                    <div class="text-muted small">
                                        {{ $report->updated_at?->format('g:i A') }}
                                        @if ($report->updatedBy)
                                            · <x-user-link :user="$report->updatedBy" class="app-link" />
                                        @endif
                                    </div>
                                </td>
                                <td class="app-col-actions">
                                    <div class="dropdown app-row-actions d-inline-block">
                                        <button type="button" class="btn btn-sm btn-link app-row-actions-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Report actions for {{ $report->title }}">
                                            <i class="bi bi-three-dots" aria-hidden="true"></i>
                                        </button>
                                        <div class="dropdown-menu dropdown-menu-end">
                                            <a class="dropdown-item" href="{{ route('agreements.report-builder.edit', [$agreement, $report]) }}"><i class="bi bi-pencil-square me-2" aria-hidden="true"></i>Open builder</a>
                                            <button type="submit" form="{{ $actionKey }}-duplicate" class="dropdown-item"><i class="bi bi-files me-2" aria-hidden="true"></i>Duplicate</button>
                                            <hr class="dropdown-divider">
                                            <button type="submit"
                                                    form="{{ $actionKey }}-delete"
                                                    data-confirm
                                                    data-confirm-title="Delete draft?"
                                                    data-confirm-record="{{ $report->title }}"
                                                    data-confirm-message="This draft will be deleted. Exported PDFs stay available."
                                                    data-confirm-action="Delete draft"
                                                    class="dropdown-item text-danger"><i class="bi bi-trash me-2" aria-hidden="true"></i>Delete</button>
                                        </div>
                                    </div>
                                    <form id="{{ $actionKey }}-duplicate" method="POST" action="{{ route('agreements.report-builder.duplicate', [$agreement, $report]) }}" class="d-none">
                                        @csrf
                                    </form>
                                    <form id="{{ $actionKey }}-delete" method="POST" action="{{ route('agreements.report-builder.destroy', [$agreement, $report]) }}" class="d-none">
                                        @csrf
                                        @method('DELETE')
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>

<div class="row g-4">
    <div class="col-lg-8">
        <section class="card shadow-sm entity-show-card" aria-labelledby="report-history-heading">
            <div class="card-header py-2 px-3 d-flex align-items-center gap-2 flex-wrap">
                <h2 class="h5 mb-0" id="report-history-heading">Exported versions &amp; requested reports</h2>
                @if ($reportRequests->isNotEmpty())
                    <span class="app-count">{{ $reportRequests->count() }}</span>
                @endif
            </div>
            <div class="card-body">
                @if ($reportRequests->isEmpty())
                    <p class="text-muted mb-0">No reports requested yet.</p>
                @else
                    <div class="table-responsive app-embedded-table">
                        <table class="table mb-0 align-top">
                            <thead>
                                <tr>
                                    <th class="text-nowrap" scope="col">Date/Time</th>
                                    <th scope="col">Requested by</th>
                                    <th scope="col">Report</th>
                                    <th scope="col">Format</th>
                                    <th scope="col">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($reportRequests as $reportRequest)
                                    <tr>
                                        <td class="text-nowrap">{{ $reportRequest->created_at->format('M j, Y') }}<div class="text-muted small">{{ $reportRequest->created_at->format('g:i A') }}</div></td>
                                        <td>
                                            <x-user-link :user="$reportRequest->user" :label="$reportRequest->user_name" class="app-link" />
                                            <div class="text-muted small">
                                                {{ $reportRequest->user_email }}
                                                @if ($reportRequest->user_id === null)
                                                    · account removed
                                                @endif
                                            </div>
                                        </td>
                                        <td>
                                            {{ $reportRequest->title ?: $reportRequest->type->label() }}
                                            @if (filled($reportRequest->title))
                                                <div class="text-muted small">{{ $reportRequest->type->label() }}</div>
                                            @endif
                                        </td>
                                        <td><span class="badge app-tag">{{ $reportRequest->format->label() }}</span></td>
                                        <td>
                                            @if ($reportRequest->type === \App\Enums\ReportType::AgreementReport)
                                                <div class="d-flex flex-wrap gap-2">
                                                    @if (filled($reportRequest->file_path))
                                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('agreements.reports.download', [$agreement, $reportRequest]) }}">Download PDF</a>
                                                    @endif
                                                    <form method="POST" action="{{ route('agreements.reports.copy', [$agreement, $reportRequest]) }}">
                                                        @csrf
                                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Copy to draft</button>
                                                    </form>
                                                </div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="text-muted small mt-3 mb-0">Names and emails are recorded as they were when the report was requested.</p>
                @endif
            </div>
        </section>
    </div>
    <div class="col-lg-4">
        <section class="card shadow-sm entity-show-card" aria-labelledby="report-new-heading">
            <div class="card-header py-2 px-3"><h2 class="h5 mb-0" id="report-new-heading">Basic activity export</h2></div>
            <div class="card-body">
                <p class="small mb-2">One row per activity, with the essentials below.</p>
                <h3 class="app-subhead mb-2">Columns</h3>
                <ul class="small text-muted ps-3 mb-3">
                    <li>Date, activity family and type</li>
                    <li>Agreements covered</li>
                    <li>Organizations</li>
                    <li>Completions</li>
                    <li>Logged by</li>
                    <li>Internal only, cancelled, not yet complete</li>
                    <li>One column per logging field, labeled with where it was asked: this agreement, activity family, activity type or another covered agreement</li>
                </ul>
                <form method="POST" action="{{ route('agreements.reports.store', $agreement) }}">
                    @csrf
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <button type="submit" class="btn btn-primary"><i class="bi bi-download me-2" aria-hidden="true"></i>Download CSV</button>
                        <span class="text-muted small">{{ $reportActivityCount }} {{ \Illuminate\Support\Str::plural('activity', $reportActivityCount) }}</span>
                    </div>
                </form>
            </div>
        </section>
    </div>
</div>
