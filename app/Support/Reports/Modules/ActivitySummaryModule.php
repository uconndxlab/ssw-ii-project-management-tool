<?php

namespace App\Support\Reports\Modules;

use App\Models\ActivityType;
use App\Models\Agreement;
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
 * @phpstan-type Progress array{contracted: float, completed: float, previous: float, months: array<string, float>}
 * @phpstan-type ContractItem array{label: string, contracted: float, completed: float, percent: ?float, previous: float, months: array<string, float>}
 */
class ActivitySummaryModule implements ReportModule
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
        return 'activity_summary';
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
        return [
            'heading' => '',
            'activity_type_ids' => $this->selectableTypes($context->agreement())->pluck('id')->all(),
            'group_by' => 'family_type',
            'measure' => 'count',
            'show_previous' => true,
            'window_start' => '',
            'window_end' => '',
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        [$defaultStart, $defaultEnd] = $this->reportingWindow([], $context);
        $start = $this->dateString($config['window_start'] ?? null);
        $end = $this->dateString($config['window_end'] ?? null);

        return [
            'heading' => $this->textOverride($config['heading'] ?? null, self::DEFAULT_HEADING),
            'activity_type_ids' => $this->selectionIds($config['activity_type_ids'] ?? [], $this->selectableTypes($context->agreement())->pluck('id')->all()),
            'group_by' => in_array($config['group_by'] ?? null, ['family', 'activity_type'], true) ? $config['group_by'] : 'family_type',
            'measure' => in_array($config['measure'] ?? null, array_keys(self::UNITS), true) ? $config['measure'] : 'count',
            'show_previous' => $this->boolValue($config['show_previous'] ?? true, true),
            'window_start' => $start === $defaultStart?->toDateString() ? '' : $start,
            'window_end' => $end === $defaultEnd?->toDateString() ? '' : $end,
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $agreement = $context->agreement();
        [$from, $to] = $this->reportingWindow($config, $context);
        $axis = MonthAxis::build($from, $to);
        $zeros = array_fill_keys(array_column($axis['months'], 'key'), 0.0);
        $contracts = $this->contracts($agreement, $config['measure'], $context, $from, $to, $config['show_previous']);
        $selectable = $this->selectableTypes($agreement);
        $ticked = $config['activity_type_ids'];
        $everything = array_diff($selectable->pluck('id')->all(), $ticked) === [];
        $contractRows = [];
        $covered = [];

        if ($everything && $contracts['agreement'] !== []) {
            $contractRows[] = $this->contractRow('Whole agreement', $contracts['agreement']);
            $covered = $ticked;
        } else {
            $families = $contracts['families'];
            asort($families, SORT_STRING | SORT_FLAG_CASE);
            foreach ($families as $familyId => $familyName) {
                $types = $selectable->where('contact_family_id', $familyId);
                $familyTypeIds = $types->pluck('id')->all();
                $wholeFamily = $familyTypeIds === [] ? $everything : array_diff($familyTypeIds, $ticked) === [];
                if ($wholeFamily && isset($contracts['family'][$familyId])) {
                    $contractRows[] = $this->contractRow($familyName, $contracts['family'][$familyId]);
                    array_push($covered, ...$familyTypeIds);

                    continue;
                }

                $items = [];
                foreach ($types as $type) {
                    if (! in_array($type->id, $ticked, true)) {
                        continue;
                    }

                    $progress = $contracts['type'][$type->id] ?? $contracts['sub'][$type->id] ?? null;
                    if ($progress === null) {
                        continue;
                    }

                    $label = $type->name;
                    if (! isset($contracts['type'][$type->id])) {
                        $label .= ' · '.implode(', ', $contracts['sub_names'][$type->id]);
                    }
                    $items[] = $this->contractRow($label, $progress);
                    $covered[] = $type->id;
                }

                if ($items !== []) {
                    $contractRows[] = $this->contractRow($familyName, items: $items);
                }
            }
        }

        $totals = $this->sumProgress($contractRows);
        $contracted = $contractRows === [] ? null : $totals['contracted'];
        $completed = $totals['completed'];
        $groupBy = $config['group_by'];
        $rows = [];
        $rowFamilies = [];
        foreach ($contractRows as $family) {
            $lines = match ($groupBy) {
                'family' => [$family],
                'activity_type' => $family['items'] ?: [$family],
                default => [$family, ...$family['items']],
            };
            foreach ($lines as $line) {
                $rows[] = [
                    'label' => $line['label'],
                    'level' => $line === $family ? 'family' : 'type',
                    'previous' => $line['previous'],
                    'months' => array_replace($zeros, array_intersect_key($line['months'], $zeros)),
                    'total' => $line['completed'],
                    'contracted' => $line['contracted'],
                ];
                $rowFamilies[] = $family['label'];
            }
        }

        if ($groupBy === 'activity_type') {
            $counts = array_count_values(array_column($rows, 'label'));
            foreach ($rows as $index => $row) {
                if ($counts[$row['label']] > 1) {
                    $rows[$index]['label'] .= ' ('.$rowFamilies[$index].')';
                }
            }
            usort($rows, fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));
        }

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
            'show_previous_column' => $config['show_previous'] && $totals['previous'] > 0,
            'previous_total' => $totals['previous'],
            'window_start_label' => $from?->format('M j, Y'),
            'uncontracted_types' => $selectable->whereIn('id', array_diff($ticked, $covered))->pluck('name')->values()->all(),
            'completed' => $completed,
            'contracted' => $contracted,
            'percent' => $contracted !== null && $contracted > 0 ? round($completed / $contracted * 100, 1) : null,
            'contracts' => $contractRows,
            'show_contracted_column' => $contracted !== null,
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
        $total = $this->selectableTypes($context->agreement())->count();
        $count = count($config['activity_type_ids']);

        return ucfirst(self::UNITS[$config['measure']]).' · '.($count === $total ? 'All' : $count.' of '.$total).' types';
    }

    public function printView(): string
    {
        return 'reports.modules.print.activity-summary';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.activity-summary';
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
     * @return array{families: array<int, string>, agreement: list<Progress>, family: array<int, list<Progress>>, type: array<int, list<Progress>>, sub: array<int, list<Progress>>, sub_names: array<int, array<int, string>>}
     */
    private function contracts(Agreement $agreement, string $measure, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        $targets = ['families' => [], 'agreement' => [], 'family' => [], 'type' => [], 'sub' => [], 'sub_names' => []];
        $deliverables = $agreement->deliverables()->whereNull('retired_at')
            ->with(['contactFamily', 'activityType.contactFamily', 'subActivity.activityType.contactFamily', 'contributions.activity', 'contributions.activityHistory'])
            ->get();

        foreach ($deliverables as $deliverable) {
            if ($this->contractMeasure($deliverable) !== $measure) {
                continue;
            }

            $credit = $this->deliverables->creditedProgress($deliverable, $context, $from, $to, $includePrevious);
            $progress = [
                'contracted' => (float) ($deliverable->target_quantity ?? 0),
                'completed' => $credit['total'],
                'previous' => $credit['previous'],
                'months' => $credit['months'],
            ];
            $type = $deliverable->activityType ?? $deliverable->subActivity?->activityType;
            $family = $type->contactFamily ?? $deliverable->contactFamily;
            if ($family === null) {
                $targets['agreement'][] = $progress;

                continue;
            }

            $targets['families'][$family->id] = $family->name;
            if ($type === null) {
                $targets['family'][$family->id][] = $progress;
            } elseif ($deliverable->sub_activity_id === null) {
                $targets['type'][$type->id][] = $progress;
            } else {
                $targets['sub'][$type->id][] = $progress;
                $targets['sub_names'][$type->id][$deliverable->sub_activity_id] = (string) $deliverable->subActivity?->name;
            }
        }

        return $targets;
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
     * @param  list<Progress>  $lines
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
            'contracted' => round(array_sum(array_column($lines, 'contracted')), 2),
            'completed' => round(array_sum(array_column($lines, 'completed')), 2),
            'previous' => round(array_sum(array_column($lines, 'previous')), 2),
            'months' => $months,
        ];
    }

    /**
     * @param  list<Progress>  $deliverables
     * @param  list<ContractItem>  $items
     * @return array{label: string, contracted: float, completed: float, percent: ?float, previous: float, months: array<string, float>, items: list<ContractItem>}
     */
    private function contractRow(string $label, array $deliverables = [], array $items = []): array
    {
        $progress = $this->sumProgress($items ?: $deliverables);
        $target = $progress['contracted'];

        return [
            'label' => $label,
            ...$progress,
            'percent' => $target > 0 ? round($progress['completed'] / $target * 100, 1) : null,
            'items' => $items,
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
