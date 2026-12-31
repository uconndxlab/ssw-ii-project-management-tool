<?php

namespace App\Support\Reports\Modules;

use App\Models\Agreement;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use App\Support\Reports\ReportPicks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

abstract class BaseReportModule implements ReportModule
{
    use InterpretsReportConfig;

    /** A year outside these is a typing mistake, like 0026. */
    public const FIRST_YEAR = 2000;

    public const LAST_YEAR = 2100;

    public const YEAR_LIMIT = 'The year must be from '.self::FIRST_YEAR.' to '.self::LAST_YEAR;

    abstract protected function viewName(): string;

    public function allowsMultiple(): bool
    {
        return false;
    }

    public function orientation(): string
    {
        return 'portrait';
    }

    public function sharesPageByDefault(): bool
    {
        return false;
    }

    public function supports(Model $reportable): bool
    {
        return $reportable instanceof Agreement;
    }

    public function pickFields(): array
    {
        return [];
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        return ReportPicks::issues($this, $saved, $config);
    }

    /**
     * A section left empty because its picks are gone only says that, not also that nothing is chosen.
     *
     * @param  list<ReportIssue>  $issues
     */
    protected function hasMissingPicks(array $issues): bool
    {
        return array_any($issues, fn (ReportIssue $issue): bool => $issue->picks !== []);
    }

    /**
     * Checks a section's own dates. A blank one follows the report's.
     *
     * @return list<ReportIssue>
     */
    protected function periodIssues(string $start, string $end, ?Carbon $reportStart, ?Carbon $reportEnd): array
    {
        $from = $this->configDate($start);
        $to = $this->configDate($end);
        if ($this->mistypedYear($from) || $this->mistypedYear($to)) {
            return [$this->mistypedYearIssue('period')];
        }

        $first = $from ?? $reportStart;
        $last = $to ?? $reportEnd;
        if ($first !== null && $last !== null && $last->lt($first)) {
            $range = $this->rangeLabel($first, $last).'.';

            // With no dates of its own, the section can't fix this: one report date is blank and the agreement's fills in.
            return [$from === null && $to === null
                ? new ReportIssue('', 'The report ends before it starts', $range.' Set both dates in Report settings.', stops: true)
                : new ReportIssue('period', 'The end date is before the start date', $range, stops: true, refused: true)];
        }

        if (($from !== null && $reportStart !== null && $from->lt($reportStart)) || ($to !== null && $reportEnd !== null && $to->gt($reportEnd))) {
            return [new ReportIssue('period', 'These dates go outside the report period', 'The report covers '.$this->rangeLabel($reportStart, $reportEnd).'.')];
        }

        return [];
    }

    protected function mistypedYear(?Carbon $date): bool
    {
        return $date !== null && ($date->year < self::FIRST_YEAR || $date->year > self::LAST_YEAR);
    }

    protected function mistypedYearIssue(string $field, string $detail = ''): ReportIssue
    {
        return new ReportIssue($field, self::YEAR_LIMIT, $detail, stops: true, refused: true);
    }

    final public function printView(): string
    {
        return 'reports.modules.print.'.$this->viewName();
    }

    final public function editorView(): string
    {
        return 'reports.modules.editor.'.$this->viewName();
    }
}
