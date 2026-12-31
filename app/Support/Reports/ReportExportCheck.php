<?php

namespace App\Support\Reports;

use App\Models\Agreement;
use App\Models\Report;
use App\Support\CarbonDate;

/**
 * Everything the export dialog lists: the sections' issues and the report's own.
 *
 * @phpstan-import-type ResolvedBlock from ReportPdfRenderer
 *
 * @phpstan-type CheckRow array{key: string, block_id: ?string, name: string, issue: ReportIssue}
 */
final class ReportExportCheck
{
    /**
     * @param  list<ResolvedBlock>  $blocks
     * @return array{fix: list<CheckRow>, warnings: list<CheckRow>, ignored: list<CheckRow>}
     */
    public static function rows(Report $report, array $blocks): array
    {
        $rows = ['fix' => [], 'warnings' => [], 'ignored' => []];
        $period = self::periodIssue($report);
        if ($period !== null) {
            $key = $period->key('report');
            $rows[in_array($key, $report->ignored_warnings ?? [], true) ? 'ignored' : 'warnings'][] = [
                'key' => $key,
                'block_id' => null,
                'name' => 'Report settings',
                'issue' => $period,
            ];
        }

        foreach ($blocks as $index => $block) {
            $row = fn (ReportIssue $issue): array => [
                'key' => $issue->key($block['id']),
                'block_id' => $block['id'],
                'name' => ($index + 1).'. '.($block['subtitle'] ?: $block['module']->label()),
                'issue' => $issue,
            ];
            foreach ($block['issues'] as $issue) {
                $rows[$issue->stops ? 'fix' : 'warnings'][] = $row($issue);
            }
            foreach ($block['ignored'] as $issue) {
                $rows['ignored'][] = $row($issue);
            }
        }

        return $rows;
    }

    private static function periodIssue(Report $report): ?ReportIssue
    {
        $start = $report->period_start;
        $end = $report->period_end;
        if ($start === null || $end === null) {
            $missing = match (true) {
                $start === null && $end === null => 'start or end date',
                $start === null => 'start date',
                default => 'end date',
            };

            return new ReportIssue('period', "The report has no {$missing}", 'Set the report period in Report settings.');
        }

        $agreement = $report->reportable;
        if (! $agreement instanceof Agreement) {
            return null;
        }

        $first = CarbonDate::parse($agreement->start_date);
        $last = CarbonDate::parse($agreement->extension_end_date ?? $agreement->end_date);
        if (($first === null || $start->gte($first)) && ($last === null || $end->lte($last))) {
            return null;
        }

        $runs = match (true) {
            $first === null => 'ends '.$last->format('F j, Y'),
            $last === null => 'starts '.$first->format('F j, Y'),
            default => 'runs '.$first->format('F j, Y').' – '.$last->format('F j, Y'),
        };

        return new ReportIssue('period', 'The report period goes outside the agreement', "The agreement {$runs}.");
    }
}
