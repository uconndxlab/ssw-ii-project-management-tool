@php
    $sort = $reportSort ?? 'last_edited';
    $direction = $reportDirection ?? 'desc';
    $flip = function (string $col) use ($sort, $direction): string {
        if ($sort === $col) {
            return $direction === 'asc' ? 'desc' : 'asc';
        }

        return $col === 'last_edited' ? 'desc' : 'asc';
    };
    $sortUrl = fn (string $col): string => route('agreements.report-builder.index', [
        'agreement' => $agreement,
        'sort' => $col,
        'direction' => $flip($col),
    ]);
@endphp

<section class="card shadow-sm entity-show-card app-index-table-card" aria-labelledby="reports-heading">
    <div class="card-header py-2 px-3 d-flex align-items-center justify-content-between gap-2 flex-wrap">
        <div class="d-flex align-items-center gap-2">
            <h2 class="h5 mb-0" id="reports-heading">Reports</h2>
            @if ($reports->isNotEmpty())
                <span class="app-count">{{ $reports->count() }}</span>
            @endif
            <span class="visually-hidden" data-result-count>Showing {{ $reports->count() }} {{ \Illuminate\Support\Str::plural('report', $reports->count()) }}</span>
        </div>
        <div class="d-flex align-items-center gap-2">
            <form method="POST" action="{{ route('agreements.reports.store', $agreement) }}">
                @csrf
                <button type="submit" class="btn btn-outline-secondary btn-sm" title="Export {{ $reportActivityCount }} {{ \Illuminate\Support\Str::plural('activity', $reportActivityCount) }} as CSV"><i class="bi bi-download me-1" aria-hidden="true"></i>Download CSV</button>
            </form>
            <div class="dropdown">
                <button type="button" class="btn btn-primary btn-sm dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">New report</button>
                <div class="dropdown-menu dropdown-menu-end">
                    <button type="submit" class="dropdown-item" form="report-new-standard">Standard sections</button>
                    <button type="submit" class="dropdown-item" form="report-new-blank">Blank</button>
                </div>
            </div>
        </div>
    </div>
    <form id="report-new-standard" method="POST" action="{{ route('agreements.report-builder.store', $agreement) }}" class="d-none">
        @csrf
        <input type="hidden" name="starter" value="1">
    </form>
    <form id="report-new-blank" method="POST" action="{{ route('agreements.report-builder.store', $agreement) }}" class="d-none">
        @csrf
    </form>

    <div class="card-body">
        @if ($reports->isEmpty() && $orphanReportExports->isEmpty())
            <p class="text-muted mb-0">No reports yet. Start one with New report.</p>
        @else
            <x-table-scroll aria-label="Agreement reports" frame-class="app-embedded-table">
                <table class="table table-hover align-middle mb-0 app-data-table">
                <thead>
                    <tr>
                        <th scope="col">
                            <x-table-sort-link column="report" label="Report" :sort="$sort" :direction="$direction" :url="$sortUrl('report')" target="#agreement-reports" :push-url="false" />
                        </th>
                        <th scope="col" class="text-nowrap">
                            <x-table-sort-link column="status" label="Status" :sort="$sort" :direction="$direction" :url="$sortUrl('status')" target="#agreement-reports" :push-url="false" />
                        </th>
                        <th scope="col" class="text-nowrap">
                            <x-table-sort-link column="last_edited" label="Last edited" :sort="$sort" :direction="$direction" :url="$sortUrl('last_edited')" target="#agreement-reports" :push-url="false" />
                        </th>
                        <th class="app-col-actions" scope="col"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($reports as $report)
                        @php
                            $actionKey = 'report-draft-'.$report->id;
                            $exports = $reportExports->get($report->id, collect());
                            $latestExport = $exports->first();
                            $sectionCount = count($report->blocks());
                            $periodDates = array_values(array_filter([
                                $report->period_start?->format('M j, Y'),
                                $report->period_end?->format('M j, Y'),
                            ]));
                            $periodLabel = $periodDates === [] ? 'No reporting period' : implode(' – ', $periodDates);
                        @endphp
                        <tr>
                            <td>
                                <a class="app-link" href="{{ route('agreements.report-builder.edit', [$agreement, $report]) }}">{{ $report->title }}</a>
                                <div class="text-muted small">{{ $periodLabel }} · {{ $sectionCount }} {{ \Illuminate\Support\Str::plural('section', $sectionCount) }}</div>
                            </td>
                            <td class="text-nowrap">
                                @if ($exports->isNotEmpty())
                                    <span class="app-status app-status--success">Exported</span>
                                    <div class="text-muted small">{{ $latestExport->created_at->format('M j, Y') }}</div>
                                    @if ($report->updated_at?->gt($latestExport->created_at))
                                        <div class="text-muted small">Edited since export</div>
                                    @endif
                                @else
                                    <span class="app-status app-status--neutral">Draft</span>
                                @endif
                            </td>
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
                                        @if (filled($latestExport?->file_path))
                                            <a class="dropdown-item" href="{{ route('agreements.reports.download', [$agreement, $latestExport]) }}"><i class="bi bi-download me-2" aria-hidden="true"></i>Download latest PDF</a>
                                        @endif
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
                        @foreach ($exports as $export)
                            @include('agreements.partials.report-export-row', ['showTitle' => false])
                        @endforeach
                    @endforeach
                </tbody>
                @if ($orphanReportExports->isNotEmpty())
                    <tbody>
                        <tr>
                            <th colspan="4" scope="rowgroup" class="small text-muted fw-semibold">From deleted drafts</th>
                        </tr>
                        @foreach ($orphanReportExports as $export)
                            @include('agreements.partials.report-export-row', ['showTitle' => true])
                        @endforeach
                    </tbody>
                @endif
            </table>
        </x-table-scroll>
        @endif
    </div>
</section>
