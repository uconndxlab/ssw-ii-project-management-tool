<?php

namespace App\Support\Reports;

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\Report;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

class ReportContext
{
    public function __construct(
        public readonly Model $reportable,
        public readonly Report $report,
        public readonly ?Carbon $periodStart,
        public readonly ?Carbon $periodEnd,
        public readonly bool $excludeInternalOnly,
        public readonly bool $excludeCancelled,
        public readonly bool $excludeNotYetComplete,
        public readonly bool $isPdf = false,
        public readonly bool $leadsWithBanner = false,
        public readonly string $orientation = 'portrait',
    ) {}

    /**
     * Context for the report's first section when it is not a title page, which the PDF tops with the report banner.
     */
    public function withLeadingBanner(): self
    {
        return new self(
            reportable: $this->reportable,
            report: $this->report,
            periodStart: $this->periodStart,
            periodEnd: $this->periodEnd,
            excludeInternalOnly: $this->excludeInternalOnly,
            excludeCancelled: $this->excludeCancelled,
            excludeNotYetComplete: $this->excludeNotYetComplete,
            isPdf: $this->isPdf,
            leadsWithBanner: true,
            orientation: $this->orientation,
        );
    }

    public function withOrientation(string $orientation): self
    {
        return new self(
            reportable: $this->reportable,
            report: $this->report,
            periodStart: $this->periodStart,
            periodEnd: $this->periodEnd,
            excludeInternalOnly: $this->excludeInternalOnly,
            excludeCancelled: $this->excludeCancelled,
            excludeNotYetComplete: $this->excludeNotYetComplete,
            isPdf: $this->isPdf,
            leadsWithBanner: $this->leadsWithBanner,
            orientation: $orientation,
        );
    }

    public function isLandscape(): bool
    {
        return $this->orientation === ReportPageLayout::LANDSCAPE;
    }

    public static function fromReport(Report $report, bool $isPdf = false): self
    {
        $reportable = $report->reportable;

        if (! $reportable instanceof Model) {
            throw new LogicException('Report is missing its reportable record.');
        }

        $settings = $report->effectiveSettings();

        return new self(
            reportable: $reportable,
            report: $report,
            periodStart: $report->period_start,
            periodEnd: $report->period_end,
            excludeInternalOnly: $settings['exclude_internal_only'],
            excludeCancelled: $settings['exclude_cancelled'],
            excludeNotYetComplete: $settings['exclude_not_yet_complete'],
            isPdf: $isPdf,
        );
    }

    public function agreement(): Agreement
    {
        if (! $this->reportable instanceof Agreement) {
            throw new LogicException('Agreement reports require an agreement.');
        }

        return $this->reportable;
    }

    /**
     * @return Builder<Activity>
     */
    public function baseActivitiesQuery(
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?bool $excludeInternalOnly = null,
        ?bool $excludeCancelled = null,
        ?bool $excludeNotYetComplete = null,
    ): Builder {
        $from ??= $this->periodStart;
        $to ??= $this->periodEnd;
        $excludeInternalOnly ??= $this->excludeInternalOnly;
        $excludeCancelled ??= $this->excludeCancelled;
        $excludeNotYetComplete ??= $this->excludeNotYetComplete;

        $agreement = $this->agreement();

        return Activity::query()
            ->whereHas('agreements', fn (Builder $query) => $query->whereKey($agreement->id))
            ->when($from !== null, fn (Builder $query) => $query->whereDate('engagement_date', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->whereDate('engagement_date', '<=', $to))
            ->when($excludeInternalOnly, fn (Builder $query) => $query->where('internal_only', false))
            ->when($excludeCancelled, fn (Builder $query) => $query->where('cancelled', false))
            ->when($excludeNotYetComplete, fn (Builder $query) => $query->where('not_yet_complete', false));
    }
}
