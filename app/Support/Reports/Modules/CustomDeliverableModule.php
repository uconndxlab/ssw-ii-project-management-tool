<?php

namespace App\Support\Reports\Modules;

use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementDeliverable;
use App\Models\SubActivity;
use App\Support\ActivityTypeDuration;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\MonthAxis;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @phpstan-type Progress array{contracted: ?float, total: float, previous: float, months: array<string, float>}
 */
class CustomDeliverableModule implements ReportModule
{
    use InterpretsReportConfig;

    public function __construct(private DeliverablePageModule $deliverables = new DeliverablePageModule) {}

    public const DEFAULT_HEADING = 'Deliverable Summary';

    private const UNITS = [
        'count' => 'completions',
        'observed_hours' => 'observed hours',
        'allotted_hours' => 'allotted hours',
        'allotted_days' => 'allotted days',
    ];

    public function key(): string
    {
        return 'custom_deliverable';
    }

    public function label(): string
    {
        return 'Custom Deliverable Table';
    }

    public function description(): string
    {
        return 'Deliverable progress for the activity families and types you pick, by month.';
    }

    public function icon(): string
    {
        return 'bi-table';
    }

    public function allowsMultiple(): bool
    {
        return true;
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

    public function defaultConfig(ReportContext $context): array
    {
        $types = $this->selectableTypes($context->agreement());

        return [
            'heading' => '',
            'activity_family_ids' => $types->pluck('contact_family_id')->unique()->values()->all(),
            'activity_type_ids' => $types->modelKeys(),
            'measure' => 'count',
            'show_previous' => true,
            'window_start' => '',
            'window_end' => '',
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        return $this->sanitizeSelection($config, $context, $this->selectableTypes($context->agreement()));
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  EloquentCollection<int, ActivityType>  $types
     * @return array{heading: string, activity_family_ids: list<int>, activity_type_ids: list<int>, measure: string, show_previous: bool, window_start: string, window_end: string}
     */
    private function sanitizeSelection(array $config, ReportContext $context, EloquentCollection $types): array
    {
        [$defaultStart, $defaultEnd] = $this->reportingWindow([], $context);
        $start = $this->dateString($config['window_start'] ?? null);
        $end = $this->dateString($config['window_end'] ?? null);
        $typeIds = $this->selectionIds($config['activity_type_ids'] ?? [], $types->modelKeys());
        $familyIds = $this->selectionIds($config['activity_family_ids'] ?? [], $types->pluck('contact_family_id')->all());
        $parentIds = $types->whereIn('id', $typeIds)->pluck('contact_family_id')->all();

        return [
            'heading' => $this->textOverride($config['heading'] ?? null, self::DEFAULT_HEADING),
            'activity_family_ids' => array_values(array_unique([...$familyIds, ...$parentIds])),
            'activity_type_ids' => $typeIds,
            'measure' => in_array($config['measure'] ?? null, array_keys(self::UNITS), true) ? $config['measure'] : 'count',
            'show_previous' => $this->boolValue($config['show_previous'] ?? true, true),
            'window_start' => $start === $defaultStart?->toDateString() ? '' : $start,
            'window_end' => $end === $defaultEnd?->toDateString() ? '' : $end,
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $agreement = $context->agreement();
        $selectable = $this->selectableTypes($agreement);
        $config = $this->sanitizeSelection($config, $context, $selectable);
        [$from, $to] = $this->reportingWindow($config, $context);
        $axis = MonthAxis::build($from, $to);
        $zeros = array_fill_keys(array_column($axis['months'], 'key'), 0.0);
        $contracts = $this->contracts($agreement, $config['measure'], $context, $from, $to, $config['show_previous']);
        $families = array_flip($config['activity_family_ids']);
        $types = array_flip($config['activity_type_ids']);
        $raw = $this->rawProgress(
            array_keys(array_diff_key($families, $contracts['family'])),
            array_keys(array_diff_key($types, $contracts['type'])),
            $config['measure'],
            $context,
            $from,
            $to,
            $config['show_previous'],
        );

        $rows = [];
        foreach ($selectable->groupBy('contact_family_id') as $familyId => $members) {
            if (! isset($families[$familyId])) {
                continue;
            }

            $progress = $contracts['family'][$familyId] ?? $raw['family'][$familyId];
            $rows[] = $this->row((string) $members->first()?->contactFamily?->name, 'family', $progress, $zeros);

            foreach ($members as $type) {
                if (! isset($types[$type->id])) {
                    continue;
                }

                $label = $type->name;
                if (isset($contracts['sub_names'][$type->id])) {
                    $label .= ' · '.implode(', ', $contracts['sub_names'][$type->id]);
                }
                $progress = $contracts['type'][$type->id] ?? $raw['type'][$type->id];
                $rows[] = $this->row($label, 'type', $progress, $zeros);
            }
        }

        $topLevel = array_filter($rows, fn (array $row): bool => $row['level'] === 'family');
        $counted = array_filter($topLevel, fn (array $row): bool => $row['contracted'] !== null);
        $totals = $this->sumProgress($counted);
        $contracted = $totals['contracted'];
        $completed = $totals['total'];

        return [
            'heading' => $config['heading'],
            'page_title' => $this->filledString($config['heading'], self::DEFAULT_HEADING),
            'period_label' => $this->rangeLabel($from, $to),
            'axis' => $axis,
            'measure' => $config['measure'],
            'unit_label' => self::UNITS[$config['measure']],
            'rows' => $rows,
            'monthly_totals' => array_replace($zeros, array_intersect_key($totals['months'], $zeros)),
            'grand_total' => $completed,
            'show_previous' => $config['show_previous'],
            'show_previous_column' => $config['show_previous'] && array_sum(array_column($rows, 'previous')) > 0,
            'previous_total' => $totals['previous'],
            'window_start_label' => $from?->format('M j, Y'),
            'has_uncontracted_rows' => count($topLevel) !== count($counted),
            'completed' => $completed,
            'contracted' => $contracted,
            'percent' => $contracted > 0 ? round($completed / $contracted * 100, 1) : null,
            'show_contracted_column' => $rows !== [],
            'activity_families' => $selectable
                ->map(fn (ActivityType $type): array => ['id' => (string) $type->contact_family_id, 'name' => (string) $type->contactFamily?->name])
                ->unique('id')->values()->all(),
            'available_activity_types' => $selectable
                ->map(fn (ActivityType $type): array => ['id' => $type->id, 'name' => $type->name, 'group' => (string) $type->contact_family_id])
                ->all(),
            'agreement_window_hint' => $this->agreementWindowHint($agreement),
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): string
    {
        $config = $this->sanitizeConfig($config, $context);
        $count = count($config['activity_family_ids']) + count($config['activity_type_ids']);

        return ucfirst(self::UNITS[$config['measure']]).' · '.($count ?: 'No').' rows';
    }

    public function printView(): string
    {
        return 'reports.modules.print.custom-deliverable';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.custom-deliverable';
    }

    /**
     * Activity types this section can show: those with activity on the agreement plus those a deliverable names, sorted by family.
     *
     * @return EloquentCollection<int, ActivityType>
     */
    private function selectableTypes(Agreement $agreement): EloquentCollection
    {
        return ActivityType::query()
            ->whereNotNull('contact_family_id')
            ->where(fn (Builder $query) => $query
                ->whereIn('id', $agreement->activities()->select('activities.activity_type_id'))
                ->orWhereIn('id', $agreement->deliverables()->whereNull('retired_at')->select('activity_type_id'))
                ->orWhereIn('id', SubActivity::query()->select('activity_type_id')
                    ->whereIn('id', $agreement->deliverables()->whereNull('retired_at')->select('sub_activity_id'))))
            ->with('contactFamily')
            ->get()
            ->sortBy(fn (ActivityType $type): string => mb_strtolower($type->contactFamily?->name.' › '.$type->name))
            ->values();
    }

    /**
     * @return array{family: array<int, Progress>, type: array<int, Progress>, sub_names: array<int, array<int, string>>}
     */
    private function contracts(Agreement $agreement, string $measure, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        // shortcut: agreement-wide deliverables (none exist today) aren't shown; add a "Whole agreement" row if one is ever created.
        $families = [];
        $children = [];
        $types = [];
        $subs = [];
        $subNames = [];
        $deliverables = $agreement->deliverables()->whereNull('retired_at')
            ->with(['activityType', 'subActivity.activityType', 'contributions.activity', 'contributions.activityHistory'])
            ->get();

        foreach ($deliverables as $deliverable) {
            if ($this->contractMeasure($deliverable) !== $measure) {
                continue;
            }

            $type = $deliverable->activityType ?? $deliverable->subActivity?->activityType;
            $familyId = $type->contact_family_id ?? $deliverable->contact_family_id;
            if ($familyId === null) {
                continue;
            }

            $credit = $this->deliverables->creditedProgress($deliverable, $context, $from, $to, $includePrevious);
            $progress = [
                'contracted' => (float) ($deliverable->target_quantity ?? 0),
                'total' => $credit['total'],
                'previous' => $credit['previous'],
                'months' => $credit['months'],
            ];
            if ($type === null) {
                $families[$familyId][] = $progress;

                continue;
            }

            $children[$familyId][] = $progress;
            if ($deliverable->sub_activity_id === null) {
                $types[$type->id][] = $progress;
            } else {
                $subs[$type->id][] = $progress;
                $subNames[$type->id][$deliverable->sub_activity_id] = (string) $deliverable->subActivity?->name;
            }
        }

        return [
            'family' => array_map($this->sumProgress(...), $families + $children),
            'type' => array_map($this->sumProgress(...), $types + $subs),
            'sub_names' => array_diff_key($subNames, $types),
        ];
    }

    private function contractMeasure(AgreementDeliverable $deliverable): ?string
    {
        return match (true) {
            $deliverable->metric_type !== 'time' => 'count',
            ($deliverable->time_basis ?? 'observed') === 'observed' => 'observed_hours',
            $deliverable->time_basis !== 'allotted' => null,
            ActivityTypeDuration::resolveAllottedTimeUnitForDeliverable($deliverable) === ActivityTypeDuration::UNIT_DAYS => 'allotted_days',
            default => 'allotted_hours',
        };
    }

    /**
     * @param  array<int, Progress>  $lines
     * @return Progress
     */
    private function sumProgress(array $lines): array
    {
        $months = [];
        foreach ($lines as $line) {
            foreach ($line['months'] as $month => $amount) {
                $months[$month] = round(($months[$month] ?? 0.0) + $amount, 2);
            }
        }

        return [
            'contracted' => $lines === [] ? null : round(array_sum(array_column($lines, 'contracted')), 2),
            'total' => round(array_sum(array_column($lines, 'total')), 2),
            'previous' => round(array_sum(array_column($lines, 'previous')), 2),
            'months' => $months,
        ];
    }

    /**
     * @param  list<int>  $familyIds
     * @param  list<int>  $typeIds
     * @return array{family: array<int, Progress>, type: array<int, Progress>}
     */
    private function rawProgress(array $familyIds, array $typeIds, string $measure, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        $empty = $this->sumProgress([]);
        $raw = ['family' => array_fill_keys($familyIds, $empty), 'type' => array_fill_keys($typeIds, $empty)];
        if ($familyIds === [] && $typeIds === []) {
            return $raw;
        }

        [$kind, $column] = match ($measure) {
            'observed_hours' => ['time', 'activity_hours'],
            'allotted_hours' => ['allotted_time', 'allotted_hours'],
            'allotted_days' => ['allotted_time', 'allotted_days'],
            default => ['completion', 'completion_units'],
        };
        $history = AgreementActivityHistory::query()
            ->select(['contact_family_id', 'activity_type_id', 'activity_date', $column])
            ->where('agreement_id', $context->agreement()->id)
            ->whereNull('contributor_user_id')
            ->whereNotNull('activity_date')
            ->where('contribution_kind', $kind)
            ->where(fn (Builder $query) => $query->whereIn('contact_family_id', $familyIds)->orWhereIn('activity_type_id', $typeIds))
            ->when(! $includePrevious && $from !== null, fn (Builder $query) => $query->whereDate('activity_date', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->whereDate('activity_date', '<=', $to))
            ->when($context->excludeCancelled, fn (Builder $query) => $query->where('cancelled', false))
            ->when($context->excludeNotYetComplete || $measure === 'count', fn (Builder $query) => $query->where('not_yet_complete', false))
            ->when($context->excludeInternalOnly, fn (Builder $query) => $query->whereDoesntHave('activity', fn (Builder $activity) => $activity->where('internal_only', true)))
            ->cursor();

        foreach ($history as $entry) {
            $date = Carbon::parse($entry->activity_date);
            $amount = round((float) $entry->{$column}, 2);
            foreach (['family' => $entry->contact_family_id, 'type' => $entry->activity_type_id] as $level => $id) {
                if ($id === null || ! isset($raw[$level][$id])) {
                    continue;
                }

                $progress = $raw[$level][$id];
                $progress['total'] = round($progress['total'] + $amount, 2);
                if ($from !== null && $date->toDateString() < $from->toDateString()) {
                    $progress['previous'] = round($progress['previous'] + $amount, 2);
                } else {
                    $month = $date->format('Y-m');
                    $progress['months'][$month] = round(($progress['months'][$month] ?? 0.0) + $amount, 2);
                }
                $raw[$level][$id] = $progress;
            }
        }

        return $raw;
    }

    /**
     * @param  Progress  $progress
     * @param  array<string, float>  $zeros
     * @return array{label: string, level: string, contracted: ?float, total: float, percent: ?float, previous: float, months: array<string, float>}
     */
    private function row(string $label, string $level, array $progress, array $zeros): array
    {
        $target = $progress['contracted'];

        return [
            'label' => $label,
            'level' => $level,
            ...$progress,
            'months' => array_replace($zeros, array_intersect_key($progress['months'], $zeros)),
            'percent' => $target > 0 ? round($progress['total'] / $target * 100, 1) : null,
        ];
    }

    /**
     * Prints a credited amount at the 2 decimals it is stored with, so printed cells always add up to their totals.
     */
    public static function figure(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
