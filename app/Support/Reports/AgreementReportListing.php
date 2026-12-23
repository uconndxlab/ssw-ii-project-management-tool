<?php

namespace App\Support\Reports;

use App\Enums\ReportType;
use App\Models\Agreement;
use App\Models\Report;
use App\Models\ReportRequest;
use Illuminate\Support\Collection;

final class AgreementReportListing
{
    /**
     * The agreement Reporting tab's drafts (sorted), their PDF exports, and exports whose draft is gone.
     *
     * @return array{
     *     reports: Collection<int, Report>,
     *     reportExports: Collection<int|string, Collection<int, ReportRequest>>,
     *     orphanReportExports: Collection<int, ReportRequest>,
     *     reportActivityCount: int,
     *     reportSort: string,
     *     reportDirection: string
     * }
     */
    public static function data(Agreement $agreement, mixed $sort = null, mixed $direction = null): array
    {
        $sortColumn = in_array($sort, ['report', 'status', 'last_edited'], true) ? (string) $sort : 'last_edited';
        $defaultDirection = $sortColumn === 'last_edited' ? 'desc' : 'asc';
        $sortDirection = in_array($direction, ['asc', 'desc'], true) ? (string) $direction : $defaultDirection;

        $reports = $agreement->reports()
            ->with(['createdBy', 'updatedBy'])
            ->withCount('blocks')
            ->get();

        $reportIds = $reports->modelKeys();
        $agreementReportExports = $agreement->reportRequests()
            ->with('user')
            ->where('type', ReportType::AgreementReport)
            ->latest()
            ->orderByDesc('id')
            ->get()
            ->toBase();

        $reportExports = $agreementReportExports
            ->whereIn('report_id', $reportIds)
            ->groupBy('report_id');

        $multiplier = $sortDirection === 'asc' ? 1 : -1;
        $sortedReports = $reports->sort(function (Report $a, Report $b) use ($sortColumn, $multiplier, $reportExports): int {
            $comparison = match ($sortColumn) {
                'report' => strcasecmp($a->title, $b->title),
                'status' => (function () use ($a, $b, $reportExports): int {
                    $aExport = $reportExports->get($a->id)?->first();
                    $bExport = $reportExports->get($b->id)?->first();
                    $aRank = $aExport !== null ? 1 : 0;
                    $bRank = $bExport !== null ? 1 : 0;

                    if ($aRank !== $bRank) {
                        return $aRank <=> $bRank;
                    }

                    $aTime = $aExport?->created_at?->getTimestamp() ?? 0;
                    $bTime = $bExport?->created_at?->getTimestamp() ?? 0;

                    return $aTime <=> $bTime;
                })(),
                default => ($a->updated_at?->getTimestamp() ?? 0) <=> ($b->updated_at?->getTimestamp() ?? 0),
            };

            if ($comparison !== 0) {
                return $comparison * $multiplier;
            }

            return ($a->id <=> $b->id) * $multiplier;
        })->values();

        return [
            'reports' => $sortedReports,
            'reportExports' => $reportExports,
            'orphanReportExports' => $agreementReportExports
                ->whereNotIn('report_id', $reportIds)
                ->values(),
            'reportActivityCount' => $agreement->activities()->count(),
            'reportSort' => $sortColumn,
            'reportDirection' => $sortDirection,
        ];
    }
}
