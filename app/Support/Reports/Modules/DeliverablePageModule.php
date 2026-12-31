<?php

namespace App\Support\Reports\Modules;

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementDeliverable;
use App\Models\DeliverableContribution;
use App\Models\ReportBlock;
use App\Models\SubActivity;
use App\Support\ActivityTypeDuration;
use App\Support\Reports\MonthAxis;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

class DeliverablePageModule extends BaseReportModule
{
    public function key(): string
    {
        return 'deliverable';
    }

    public function label(): string
    {
        return 'Deliverable Progress';
    }

    public function description(): string
    {
        return 'Contracted target, completion progress, and monthly activity matrix for one deliverable.';
    }

    public function icon(): string
    {
        return 'bi-bar-chart-steps';
    }

    public function allowsMultiple(): bool
    {
        return true;
    }

    public function sharesPageByDefault(): bool
    {
        return true;
    }

    public function defaultConfig(ReportContext $context): array
    {
        $deliverables = $this->activeDeliverables($context->agreement());
        // Cloned so a report still being created doesn't keep an empty section list.
        $used = (clone $context->report)->blocks
            ->where('type', $this->key())
            ->map(fn (ReportBlock $block): ?int => $this->selectedDeliverable($deliverables, $this->intOrNull($block->config['deliverable_id'] ?? null))?->id);

        return [
            'deliverable_id' => ($deliverables->whereNotIn('id', $used)->first() ?? $deliverables->first())?->id,
            'heading_override' => '',
            'window_start' => '',
            'window_end' => '',
            'show_breakdown_rows' => true,
            'show_previous' => true,
            'show_date_range' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        [$defaultStart, $defaultEnd] = $this->reportingWindow([], $context);
        $start = $this->dateString($config['window_start'] ?? null);
        $end = $this->dateString($config['window_end'] ?? null);
        $deliverableId = $this->intOrNull($config['deliverable_id'] ?? null);
        $heading = $this->stringValue($config['heading_override'] ?? null);
        if ($heading !== '') {
            $selected = $this->selectedDeliverable($this->activeDeliverables($context->agreement()), $deliverableId);
            $heading = $this->textOverride($heading, $selected?->reportTitle() ?? $this->label());
        }

        return [
            'deliverable_id' => $deliverableId,
            'heading_override' => $heading,
            'window_start' => $start === $defaultStart?->toDateString() ? '' : $start,
            'window_end' => $end === $defaultEnd?->toDateString() ? '' : $end,
            'show_breakdown_rows' => $this->boolValue($config['show_breakdown_rows'] ?? true, true),
            'show_previous' => $this->boolValue($config['show_previous'] ?? true, true),
            'show_date_range' => $this->boolValue($config['show_date_range'] ?? true, true),
        ];
    }

    /**
     * @return array{id: int, label: string, heading: string}
     */
    private function deliverableOption(AgreementDeliverable $deliverable): array
    {
        return [
            'id' => $deliverable->id,
            'label' => $deliverable->reportLabel(),
            'heading' => $deliverable->reportTitle(),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $agreement = $context->agreement();
        $deliverables = $this->activeDeliverables($agreement);
        $selected = $this->selectedDeliverable($deliverables, $config['deliverable_id']);
        [$from, $to] = $this->reportingWindow($config, $context);
        $axis = MonthAxis::build($from, $to);

        $options = $deliverables->map($this->deliverableOption(...))->values()->all();

        $fallbackTitle = $config['heading_override'] !== '' ? $config['heading_override'] : $this->unselectedHeading($agreement, $config['deliverable_id']);
        $empty = [
            'deliverable_options' => $options,
            'deliverable' => null,
            'heading' => $fallbackTitle,
            'page_title' => $fallbackTitle,
            'context' => [],
            'period_label' => $config['show_date_range'] ? $this->rangeLabel($from, $to) : '',
            'unit' => null,
            'unit_label' => null,
            'target' => 0.0,
            'completed' => 0.0,
            'percent' => null,
            'axis' => $axis,
            'rows' => [],
            'monthly_totals' => $this->zeroMonths($axis),
            'grand_total' => 0.0,
            'previous_total' => 0.0,
            'show_previous_column' => false,
            'show_breakdown_rows' => $config['show_breakdown_rows'],
            'agreement_window_hint' => $this->agreementWindowHint($agreement),
        ];

        if (! $selected instanceof AgreementDeliverable) {
            return $empty;
        }

        $unit = $this->creditUnit($selected);
        $target = (float) ($selected->target_quantity ?? 0);
        /** @var array<string, float> $zeros */
        $zeros = $this->zeroMonths($axis);
        /** @var array<string, float> $monthly */
        $monthly = $zeros;
        /** @var array<string, array{label: string, previous: float, months: array<string, float>, total: float}> $grouped */
        $grouped = [];
        $completed = 0.0;
        $previousTotal = 0.0;

        $contributions = $selected->contributions()
            ->with([
                'activity.activityType',
                'activity.subActivity',
                'activityHistory.activityType',
                'activityHistory.subActivity',
            ])
            ->get();

        foreach ($contributions as $contribution) {
            if (! $this->contributionCounts($contribution, $context, $config['show_previous'] ? null : $from, $to)) {
                continue;
            }

            $amount = round($this->creditAmount($selected, $contribution, $unit), 2);
            $completed = round($completed + $amount, 2);
            $date = $this->contributionDate($contribution);
            if (! $date instanceof Carbon) {
                continue;
            }

            $before = $from !== null && $date->toDateString() < $from->toDateString();
            $monthKey = $date->format('Y-m');
            if (! $before && $axis['months'] !== [] && ! array_key_exists($monthKey, $monthly)) {
                continue;
            }

            $label = $this->rowLabel($contribution);
            if (! isset($grouped[$label])) {
                $grouped[$label] = [
                    'label' => $label,
                    'previous' => 0.0,
                    'months' => $zeros,
                    'total' => 0.0,
                ];
            }

            if ($before) {
                $grouped[$label]['previous'] = round($grouped[$label]['previous'] + $amount, 2);
                $previousTotal = round($previousTotal + $amount, 2);
            } elseif (array_key_exists($monthKey, $monthly)) {
                $grouped[$label]['months'][$monthKey] = round($grouped[$label]['months'][$monthKey] + $amount, 2);
                $monthly[$monthKey] = round($monthly[$monthKey] + $amount, 2);
            }

            $grouped[$label]['total'] = round($grouped[$label]['total'] + $amount, 2);
        }

        $rows = array_values($grouped);
        usort($rows, fn (array $left, array $right): int => strcasecmp($left['label'], $right['label']));
        $grand = round(array_sum(array_column($rows, 'total')), 2);

        $pageTitle = $config['heading_override'] !== '' ? $config['heading_override'] : $selected->reportTitle();

        return [
            'deliverable_options' => $options,
            'deliverable' => $this->deliverableOption($selected),
            'heading' => $config['heading_override'] !== '' ? $config['heading_override'] : $selected->reportLabel(),
            'page_title' => $pageTitle,
            'context' => $selected->reportContext(),
            'period_label' => $config['show_date_range'] ? $this->rangeLabel($from, $to) : '',
            'unit' => $unit,
            'unit_label' => $this->unitLabel($unit),
            'target' => $target,
            'completed' => $completed,
            'percent' => $target > 0 ? round(($completed / $target) * 100, 1) : null,
            'axis' => $axis,
            'rows' => $rows,
            'monthly_totals' => $monthly,
            'grand_total' => $grand,
            'previous_total' => $previousTotal,
            'show_previous_column' => $config['show_previous'] && $previousTotal > 0,
            'show_breakdown_rows' => $config['show_breakdown_rows'],
            'agreement_window_hint' => $this->agreementWindowHint($agreement),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function outlineSubtitle(array $config, ReportContext $context): string
    {
        $config = $this->sanitizeConfig($config, $context);
        if ($config['heading_override'] !== '') {
            return $config['heading_override'];
        }

        $selected = $this->selectedDeliverable(
            $this->activeDeliverables($context->agreement()),
            $config['deliverable_id'],
        );

        return $selected instanceof AgreementDeliverable
            ? $selected->reportLabel()
            : $this->unselectedHeading($context->agreement(), $config['deliverable_id']);
    }

    private function unselectedHeading(Agreement $agreement, ?int $id): string
    {
        return $id === null ? $this->label() : $this->retiredLabel($agreement, $id) ?? 'Removed deliverable';
    }

    protected function viewName(): string
    {
        return 'deliverable';
    }

    /**
     * @return EloquentCollection<int, AgreementDeliverable>
     */
    private function activeDeliverables(Agreement $agreement): EloquentCollection
    {
        $agreement->loadMissing([
            'deliverables.program',
            'deliverables.contactFamily',
            'deliverables.activityType',
            'deliverables.subActivity',
        ]);

        return $agreement->deliverables
            ->whereNull('retired_at')
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();
    }

    /**
     * @param  EloquentCollection<int, AgreementDeliverable>  $deliverables
     */
    private function selectedDeliverable(EloquentCollection $deliverables, ?int $id): ?AgreementDeliverable
    {
        // Only a section that never chose one gets the first: a removed choice must not print another deliverable's numbers.
        $selected = $id === null ? $deliverables->first() : $deliverables->firstWhere('id', $id);

        return $selected instanceof AgreementDeliverable ? $selected : null;
    }

    /**
     * A deliverable with recorded progress is retired rather than deleted, so its name is still known.
     */
    private function retiredLabel(Agreement $agreement, ?int $id): ?string
    {
        $retired = $id === null ? null : $agreement->deliverables->whereNotNull('retired_at')->firstWhere('id', $id);

        return $retired instanceof AgreementDeliverable ? $retired->reportLabel() : null;
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        $agreement = $context->agreement();
        $id = $config['deliverable_id'];
        $period = $this->periodIssues($config['window_start'], $config['window_end'], ...$this->reportingWindow([], $context));
        if ($id === null || $this->activeDeliverables($agreement)->contains('id', $id)) {
            return $period;
        }

        return [...$period, new ReportIssue(
            field: 'deliverable_id',
            title: ($this->retiredLabel($agreement, $id) ?? 'This deliverable').' was removed from the agreement',
            detail: 'Choose another deliverable or remove this section.',
            stops: true,
            replacesPage: true,
        )];
    }

    /**
     * @return array{previous: float, months: array<string, float>, total: float}
     */
    public function creditedProgress(AgreementDeliverable $deliverable, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        $contributions = $deliverable->relationLoaded('contributions')
            ? $deliverable->contributions
            : $deliverable->contributions()->with(['activity', 'activityHistory'])->get();
        $unit = $this->creditUnit($deliverable);
        $previous = 0.0;
        $months = [];
        $total = 0.0;
        foreach ($contributions as $contribution) {
            if (! $this->contributionCounts($contribution, $context, $includePrevious ? null : $from, $to)) {
                continue;
            }

            $date = $this->contributionDate($contribution);
            if ($date === null) {
                continue;
            }

            $amount = round($this->creditAmount($deliverable, $contribution, $unit), 2);
            $total = round($total + $amount, 2);
            if ($from !== null && $date->toDateString() < $from->toDateString()) {
                $previous = round($previous + $amount, 2);
            } else {
                $month = $date->format('Y-m');
                $months[$month] = round(($months[$month] ?? 0.0) + $amount, 2);
            }
        }

        return ['previous' => $previous, 'months' => $months, 'total' => $total];
    }

    private function creditUnit(AgreementDeliverable $deliverable): string
    {
        if ($deliverable->metric_type !== 'time') {
            return 'completions';
        }

        if (($deliverable->time_basis ?? 'observed') === 'allotted'
            && ActivityTypeDuration::resolveAllottedTimeUnitForDeliverable($deliverable) === ActivityTypeDuration::UNIT_DAYS) {
            return 'days';
        }

        return 'hours';
    }

    private function creditAmount(AgreementDeliverable $deliverable, DeliverableContribution $contribution, string $unit): float
    {
        $raw = match (true) {
            $deliverable->metric_type === 'time' && ($deliverable->time_basis ?? 'observed') === 'allotted' && $unit === 'days' => $contribution->credited_allotted_days,
            $deliverable->metric_type === 'time' && ($deliverable->time_basis ?? 'observed') === 'allotted' => $contribution->credited_allotted_hours,
            $deliverable->metric_type === 'time' => $contribution->credited_hours,
            default => $contribution->credited_units,
        };

        return (float) ($raw ?? 0);
    }

    private function unitLabel(string $unit): string
    {
        return match ($unit) {
            'days' => 'Days',
            'hours' => 'Hours',
            default => 'Completions',
        };
    }

    /**
     * Cancelled sessions never count toward progress. "Include cancelled activities" only affects listings.
     */
    private function contributionCounts(DeliverableContribution $contribution, ReportContext $context, ?Carbon $from, ?Carbon $to): bool
    {
        if ($contribution->cancelled) {
            return false;
        }

        if ($context->excludeNotYetComplete && $contribution->not_yet_complete) {
            return false;
        }

        $activity = $contribution->activity;
        if ($context->excludeInternalOnly && $activity instanceof Activity && $activity->internal_only) {
            return false;
        }

        if ($from === null && $to === null) {
            return true;
        }

        $date = $this->contributionDate($contribution);
        if (! $date instanceof Carbon) {
            return false;
        }

        $day = $date->toDateString();
        if ($from !== null && $day < $from->toDateString()) {
            return false;
        }

        if ($to !== null && $day > $to->toDateString()) {
            return false;
        }

        return true;
    }

    private function contributionDate(DeliverableContribution $contribution): ?Carbon
    {
        $activity = $contribution->activity;
        if ($activity instanceof Activity) {
            return $activity->engagement_date;
        }

        $historyDate = $contribution->activityHistory?->activity_date;
        if ($historyDate === null || $historyDate === '') {
            return null;
        }

        return Carbon::parse($historyDate)->startOfDay();
    }

    private function rowLabel(DeliverableContribution $contribution): string
    {
        $activity = $contribution->activity;
        if (! $activity instanceof Activity) {
            return 'Activity';
        }

        $activityType = $activity->activityType;
        $type = $activityType instanceof ActivityType ? $activityType->name : 'Activity';
        $subActivity = $activity->subActivity;
        if (! $subActivity instanceof SubActivity) {
            return $type;
        }

        return $type.' › '.$subActivity->name;
    }

    /**
     * @param  array{months: list<array{key: string, year: int, month: int, label: string}>, years: list<array{year: int, colspan: int}>, truncated: bool}  $axis
     * @return array<string, float>
     */
    private function zeroMonths(array $axis): array
    {
        $months = [];
        foreach ($axis['months'] as $month) {
            $months[$month['key']] = 0.0;
        }

        return $months;
    }
}
