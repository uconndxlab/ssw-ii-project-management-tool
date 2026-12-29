@php
    $exportLabel = filled($export->title) ? $export->title : 'Agreement report';
    $exportDate = $export->created_at->format('M j, Y');
    $exportTime = $export->created_at->format('g:i A');
@endphp
<tr class="small">
    <td colspan="3" class="ps-4">
        <i class="bi bi-file-earmark-pdf me-2 text-muted" aria-hidden="true"></i>@if ($showTitle){{ $exportLabel }} · @endif{{ 'PDF exported '.$exportDate.', '.$exportTime }}
        · <x-user-link :user="$export->user" :label="$export->user_name" />
        @if ($export->user_id === null)
            · account removed
        @endif
    </td>
    <td class="app-col-actions">
        <div class="dropdown app-row-actions d-inline-block">
            <button type="button" class="btn btn-sm btn-link app-row-actions-toggle" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" aria-label="Export actions for {{ $exportLabel }}, {{ $exportDate }}, {{ $exportTime }}">
                <i class="bi bi-three-dots" aria-hidden="true"></i>
            </button>
            <div class="dropdown-menu dropdown-menu-end">
                @if (filled($export->file_path))
                    <a class="dropdown-item" href="{{ route('agreements.reports.download', [$agreement, $export]) }}"><i class="bi bi-download me-2" aria-hidden="true"></i>Download PDF</a>
                @endif
                <button type="submit" form="report-export-{{ $export->id }}-copy" class="dropdown-item"><i class="bi bi-files me-2" aria-hidden="true"></i>New draft from this export</button>
            </div>
        </div>
        <form id="report-export-{{ $export->id }}-copy" method="POST" action="{{ route('agreements.reports.copy', [$agreement, $export]) }}" class="d-none">
            @csrf
        </form>
    </td>
</tr>
