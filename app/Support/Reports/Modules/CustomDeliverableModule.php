<?php

namespace App\Support\Reports\Modules;

use App\Enums\ProgramScopeMode;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementDeliverable;
use App\Support\ActivityTypeDuration;
use App\Support\Reports\MonthAxis;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * COUNTING RULES (decided 2026-12-22; don't change without asking):
 *
 * These apply to every unit: completions, observed hours, allotted hours and allotted days.
 *
 * 1. Only contact-based deliverables are used. User-based ones (joint or individual) are left out, both their
 *    contract and their progress, because they credit each person. That is correct for them: three people on a joint
 *    deliverable count as 3. This table must never change how deliverables count.
 * 2. Contracted is the row's own contract, otherwise N/A. A family shows only a family contract and a type only a
 *    type contract. Contracts never roll up from one level to another.
 * 3. Completed comes from the deliverables' own credited progress, the same numbers Deliverable Progress shows.
 *    Logged sessions only fill in activity types that no contract covers, since those have no deliverable to read.
 * 4. A family is the sum of all its activity types, ticked or not, so the rows add up. Its types therefore show their
 *    share of the family contract's progress when there is one, otherwise the progress of their own contract.
 * 5. A session counts once per row, even if several of the agreement's contracts credit it.
 * 6. Every activity type available to the agreement is listed, with or without a contract or activity.
 * 7. Cancelled sessions never count as completed or as progress. "Include cancelled activities" only affects listings.
 *
 * @phpstan-type Progress array{total: float, previous: float, months: array<string, float>}
 */
class CustomDeliverableModule extends BaseReportModule
{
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
        $contracts = $this->contracts($agreement, $selectable, $config['measure'], $context, $from, $to, $config['show_previous']);
        $families = array_flip($config['activity_family_ids']);
        $types = array_flip($config['activity_type_ids']);
        $selected = $selectable->filter(fn (ActivityType $type): bool => isset($families[$type->contact_family_id]));
        $amounts = array_replace(
            $this->rawProgress($selected->modelKeys(), $config['measure'], $context, $from, $to, $config['show_previous']),
            $contracts['credit'],
        );

        $rows = [];
        foreach ($selected->groupBy('contact_family_id') as $familyId => $members) {
            // A family is always the sum of its activity types, so the rows add up.
            $progress = $this->sumProgress(array_intersect_key($amounts, array_flip($members->modelKeys())));
            $rows[] = $this->row((string) $members->first()?->contactFamily?->name, 'family', $contracts['family'][$familyId] ?? null, $progress, $zeros);

            foreach ($members as $type) {
                if (! isset($types[$type->id])) {
                    continue;
                }

                $rows[] = $this->row($type->name, 'type', $contracts['type'][$type->id] ?? null, $amounts[$type->id], $zeros);
            }
        }

        $topLevel = array_filter($rows, fn (array $row): bool => $row['level'] === 'family');
        $counted = array_filter($topLevel, fn (array $row): bool => $row['contracted'] !== null);
        $totals = $this->sumProgress($counted);
        $contracted = $counted === [] ? null : round(array_sum(array_column($counted, 'contracted')), 2);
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
        return $this->filledString($config['heading'] ?? null, self::DEFAULT_HEADING);
    }

    protected function viewName(): string
    {
        return 'custom-deliverable';
    }

    /**
     * Every activity type available to the agreement in the families it uses or has a deliverable for, sorted by family.
     *
     * @return EloquentCollection<int, ActivityType>
     */
    private function selectableTypes(Agreement $agreement): EloquentCollection
    {
        $named = ActivityType::query()
            ->whereIn('id', $agreement->activities()->select('activities.activity_type_id'))
            ->orWhereIn('id', $agreement->deliverables()->whereNull('retired_at')->select('activity_type_id'))
            ->get(['id', 'contact_family_id']);
        $familyIds = $agreement->deliverables()->whereNull('retired_at')->pluck('contact_family_id')
            ->merge($named->pluck('contact_family_id'))->filter()->unique();

        return ActivityType::query()
            ->whereIn('contact_family_id', $familyIds)
            ->where(fn (Builder $query) => $query
                ->whereKey($named->modelKeys())
                ->orWhere(fn (Builder $available) => $available->active()
                    ->when($agreement->program_scope_mode !== ProgramScopeMode::All, fn (Builder $scoped) => $scoped
                        ->where(fn (Builder $match) => $match
                            ->where('program_scope_mode', ProgramScopeMode::All)
                            ->orWhereHas('programs', fn (Builder $programs) => $programs->whereIn('programs.id', $agreement->programs()->select('programs.id')))))))
            ->with('contactFamily')
            ->get()
            ->sortBy(fn (ActivityType $type): string => mb_strtolower($type->contactFamily?->name.' › '.$type->name))
            ->values();
    }

    /**
     * Each row's own contact-based contract, and the credited progress of every type a contract covers. See rules 1 to 5 above.
     *
     * @param  EloquentCollection<int, ActivityType>  $selectable
     * @return array{family: array<int, float>, type: array<int, float>, credit: array<int, Progress>}
     */
    private function contracts(Agreement $agreement, EloquentCollection $selectable, string $measure, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        // shortcut: agreement-wide and sub-activity deliverables aren't shown; they need a row of their own.
        $targets = ['family' => [], 'type' => []];
        $credited = ['family' => [], 'type' => []];
        $source = null;
        $deliverables = $agreement->deliverables()->whereNull('retired_at')->whereNull('sub_activity_id')
            ->where('contribution_basis', 'contact')
            ->with(['activityType', 'contributions.activity', 'contributions.activityHistory'])
            ->get();

        foreach ($deliverables as $deliverable) {
            $level = $deliverable->activity_type_id === null ? 'family' : 'type';
            $id = $deliverable->activity_type_id ?? $deliverable->contact_family_id;
            if ($id === null || $this->contractMeasure($deliverable) !== $measure) {
                continue;
            }

            $targets[$level][$id] = round(($targets[$level][$id] ?? 0.0) + (float) ($deliverable->target_quantity ?? 0), 2);
            // Every deliverable that gets here has the same unit, so any of them can total the merged credit.
            $source = $deliverable;
            foreach ($deliverable->contributions as $contribution) {
                $typeId = (int) ($contribution->activityHistory->activity_type_id ?? $contribution->activity?->activity_type_id);
                $session = $contribution->agreement_activity_history_id ?? 'contribution-'.$contribution->id;
                $credited[$level][$typeId][$session] ??= $contribution;
            }
        }

        $credit = [];
        foreach ($selectable as $type) {
            $level = isset($targets['family'][$type->contact_family_id]) ? 'family' : 'type';
            if ($source !== null && ($level === 'family' || isset($targets['type'][$type->id]))) {
                $contributions = new EloquentCollection($credited[$level][$type->id] ?? []);
                $credit[$type->id] = $this->deliverables->creditedProgress((clone $source)->setRelation('contributions', $contributions), $context, $from, $to, $includePrevious);
            }
        }

        return [...$targets, 'credit' => $credit];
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
            'total' => round(array_sum(array_column($lines, 'total')), 2),
            'previous' => round(array_sum(array_column($lines, 'previous')), 2),
            'months' => $months,
        ];
    }

    /**
     * What was logged for each activity type, one amount per session. Only used for types no contract covers.
     *
     * @param  array<int, int>  $typeIds
     * @return array<int, Progress>
     */
    private function rawProgress(array $typeIds, string $measure, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        $raw = array_fill_keys($typeIds, $this->sumProgress([]));
        if ($typeIds === []) {
            return $raw;
        }

        [$kind, $column] = match ($measure) {
            'observed_hours' => ['time', 'activity_hours'],
            'allotted_hours' => ['allotted_time', 'allotted_hours'],
            'allotted_days' => ['allotted_time', 'allotted_days'],
            default => ['completion', 'completion_units'],
        };
        $history = AgreementActivityHistory::query()
            ->select(['activity_type_id', 'activity_date', $column])
            ->where('agreement_id', $context->agreement()->id)
            ->whereNull('contributor_user_id')
            ->whereNotNull('activity_date')
            ->where('contribution_kind', $kind)
            ->whereIn('activity_type_id', $typeIds)
            ->when(! $includePrevious && $from !== null, fn (Builder $query) => $query->whereDate('activity_date', '>=', $from))
            ->when($to !== null, fn (Builder $query) => $query->whereDate('activity_date', '<=', $to))
            ->where('cancelled', false)
            ->when($context->excludeNotYetComplete || $measure === 'count', fn (Builder $query) => $query->where('not_yet_complete', false))
            ->when($context->excludeInternalOnly, fn (Builder $query) => $query->whereDoesntHave('activity', fn (Builder $activity) => $activity->where('internal_only', true)))
            ->cursor();

        foreach ($history as $entry) {
            $typeId = (int) $entry->activity_type_id;
            $date = Carbon::parse($entry->activity_date);
            $amount = round((float) $entry->{$column}, 2);
            $progress = $raw[$typeId];
            $progress['total'] = round($progress['total'] + $amount, 2);
            if ($from !== null && $date->toDateString() < $from->toDateString()) {
                $progress['previous'] = round($progress['previous'] + $amount, 2);
            } else {
                $month = $date->format('Y-m');
                $progress['months'][$month] = round(($progress['months'][$month] ?? 0.0) + $amount, 2);
            }
            $raw[$typeId] = $progress;
        }

        return $raw;
    }

    /**
     * @param  Progress  $progress
     * @param  array<string, float>  $zeros
     * @return array{label: string, level: string, contracted: ?float, total: float, percent: ?float, previous: float, months: array<string, float>}
     */
    private function row(string $label, string $level, ?float $target, array $progress, array $zeros): array
    {
        return [
            'label' => $label,
            'level' => $level,
            'contracted' => $target,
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
