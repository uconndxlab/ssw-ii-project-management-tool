<?php

namespace App\Support\Reports\Modules;

use App\Enums\ProgramScopeMode;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementDeliverable;
use App\Models\ContactFamily;
use App\Models\SubActivity;
use App\Support\ActivityTypeDuration;
use App\Support\Reports\MonthAxis;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use App\Support\TextSort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;

/**
 * COUNTING RULES (decided 2026-12-22; don't change without asking):
 *
 * These apply to every unit: completions, observed hours, allotted hours and allotted days.
 *
 * 1. Only contact-based deliverables are used. User-based ones (joint or individual) are left out, both their
 *    contract and their progress, because they credit each person. That is correct for them: three people on a joint
 *    deliverable count as 3. This table must never change how deliverables count.
 * 2. Contracted is the family, type or sub-activity's own contract, otherwise a dash. Contracts never roll up.
 *    Only contracted families count toward the total and summary.
 * 3. Completed uses the same credit as Deliverable Progress. Each sub-activity (including none) takes its share
 *    of the family contract first, then the type contract, then its own contract. Only when none covers it
 *    do we count logged sessions instead.
 * 4. A type is the sum of all its sub-activities, including none. A family is the sum of all its types, ticked or not.
 * 5. A session counts once per row, even if several contracts at the same level credit it.
 * 6. Every available type and sub-activity is listed, with or without a contract or activity. When a type shows
 *    sub-activities, any progress without a matching sub-activity appears last as "No sub-activity".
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

    public function pickFields(): array
    {
        // One list in the editor holds all three.
        return [
            'activity_family_ids' => ['noun' => 'row', 'model' => ContactFamily::class, 'list' => 'activity_type_ids'],
            'activity_type_ids' => ['noun' => 'row', 'model' => ActivityType::class],
            'sub_activity_ids' => ['noun' => 'row', 'model' => SubActivity::class, 'list' => 'activity_type_ids'],
        ];
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        $issues = [
            ...parent::issues($saved, $config, $data, $context),
            ...$this->periodIssues($config['window_start'], $config['window_end'], ...$this->reportingWindow([], $context)),
        ];
        if ($data['rows'] === [] && ! $this->hasMissingPicks($issues)) {
            $issues[] = new ReportIssue('activity_type_ids', 'No rows selected', 'Only that message will print.');
        }

        return $issues;
    }

    public function defaultConfig(ReportContext $context): array
    {
        $types = $this->selectableTypes($context->agreement());

        return [
            'heading' => '',
            'activity_family_ids' => $types->pluck('contact_family_id')->unique()->values()->all(),
            'activity_type_ids' => $types->modelKeys(),
            'sub_activity_ids' => $types->flatMap(fn (ActivityType $type) => $type->subActivities->modelKeys())->all(),
            'measure' => 'count',
            'show_previous' => true,
            'show_date_range' => true,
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
     * @return array{heading: string, activity_family_ids: list<int>, activity_type_ids: list<int>, sub_activity_ids: list<int>, measure: string, show_previous: bool, show_date_range: bool, window_start: string, window_end: string}
     */
    private function sanitizeSelection(array $config, ReportContext $context, EloquentCollection $types): array
    {
        [$defaultStart, $defaultEnd] = $this->reportingWindow([], $context);
        $start = $this->dateString($config['window_start'] ?? null);
        $end = $this->dateString($config['window_end'] ?? null);
        $subs = $types->flatMap(fn (ActivityType $type) => $type->subActivities);
        $subIds = $this->selectionIds($config['sub_activity_ids'] ?? [], $subs->pluck('id')->all());
        $typeIds = $this->selectionIds($config['activity_type_ids'] ?? [], $types->modelKeys());
        $typeIds = array_values(array_unique([...$typeIds, ...$subs->whereIn('id', $subIds)->pluck('activity_type_id')->all()]));
        $familyIds = $this->selectionIds($config['activity_family_ids'] ?? [], $types->pluck('contact_family_id')->all());
        $parentIds = $types->whereIn('id', $typeIds)->pluck('contact_family_id')->all();

        return [
            'heading' => $this->textOverride($config['heading'] ?? null, self::DEFAULT_HEADING),
            'activity_family_ids' => array_values(array_unique([...$familyIds, ...$parentIds])),
            'activity_type_ids' => $typeIds,
            'sub_activity_ids' => $subIds,
            'measure' => in_array($config['measure'] ?? null, array_keys(self::UNITS), true) ? $config['measure'] : 'count',
            'show_previous' => $this->boolValue($config['show_previous'] ?? true, true),
            'show_date_range' => $this->boolValue($config['show_date_range'] ?? true, true),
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
        $families = array_flip($config['activity_family_ids']);
        $types = array_flip($config['activity_type_ids']);
        $subs = array_flip($config['sub_activity_ids']);
        $selected = $selectable->filter(fn (ActivityType $type): bool => isset($families[$type->contact_family_id]));
        $contracts = $this->contracts($agreement, $selected, $config['measure'], $context, $from, $to, $config['show_previous']);
        $raw = $this->rawProgress($selected->modelKeys(), $config['measure'], $context, $from, $to, $config['show_previous']);
        $leaves = [];
        $amounts = [];
        foreach ($selected as $type) {
            $typeId = $type->id;
            $leaves[$typeId] = $contracts['credit'][$typeId] ?? [];
            if (! isset($contracts['family'][$type->contact_family_id]) && ! isset($contracts['type'][$typeId])) {
                $covered = array_intersect_key(array_flip($type->subActivities->modelKeys()), $contracts['sub']);
                $leaves[$typeId] += array_diff_key($raw[$typeId] ?? [], $covered);
            }
            $amounts[$typeId] = $this->sumProgress($leaves[$typeId]);
        }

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
                $children = $type->subActivities->filter(fn (SubActivity $sub): bool => isset($subs[$sub->id]));
                if ($children->isEmpty()) {
                    continue;
                }

                $progressBySub = $leaves[$type->id];
                foreach ($children as $sub) {
                    $rows[] = $this->row($sub->name, 'sub', $contracts['sub'][$sub->id] ?? null, $progressBySub[$sub->id] ?? $this->sumProgress([]), $zeros);
                }
                $none = $this->sumProgress(array_diff_key($progressBySub, array_flip($type->subActivities->modelKeys())));
                if ($none['total'] !== 0.0) {
                    $rows[] = $this->row('No sub-activity', 'sub', null, $none, $zeros);
                }
            }
        }

        $counted = array_filter($rows, fn (array $row): bool => $row['level'] === 'family' && $row['contracted'] !== null);
        $totals = $this->sumProgress($counted);
        $contracted = $counted === [] ? null : round(array_sum(array_column($counted, 'contracted')), 2);
        $completed = $totals['total'];

        return [
            'heading' => $config['heading'],
            'page_title' => $this->filledString($config['heading'], self::DEFAULT_HEADING),
            'period_label' => $config['show_date_range'] ? $this->rangeLabel($from, $to) : '',
            'axis' => $axis,
            'measure' => $config['measure'],
            'unit_label' => self::UNITS[$config['measure']],
            'rows' => $rows,
            'monthly_totals' => array_replace($zeros, array_intersect_key($totals['months'], $zeros)),
            'grand_total' => $completed,
            'show_previous' => $config['show_previous'],
            'show_previous_column' => $config['show_previous'] && array_sum(array_column($rows, 'previous')) > 0,
            'previous_total' => $totals['previous'],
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
            'available_sub_activities' => $selectable->flatMap(fn (ActivityType $type) => $type->subActivities)
                ->map(fn (SubActivity $sub): array => ['id' => $sub->id, 'name' => $sub->name, 'type' => $sub->activity_type_id])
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

        $available = fn (Builder $query) => $query->where('active', true)
            ->when($agreement->program_scope_mode !== ProgramScopeMode::All, fn (Builder $scoped) => $scoped
                ->where(fn (Builder $match) => $match
                    ->where('program_scope_mode', ProgramScopeMode::All)
                    ->orWhereHas('programs', fn (Builder $programs) => $programs->whereIn('programs.id', $agreement->programs()->select('programs.id')))));

        return ActivityType::query()
            ->whereIn('contact_family_id', $familyIds)
            ->where(fn (Builder $query) => $query->whereKey($named->modelKeys())->orWhere($available))
            ->with([
                'contactFamily',
                'subActivities' => fn (Relation $subs) => $subs->getQuery()
                    ->where(fn (Builder $query) => $query->where($available)
                        ->orWhereIn('id', $agreement->activities()->select('activities.sub_activity_id'))
                        ->orWhereIn('id', $agreement->agreementActivityHistories()->select('sub_activity_id'))
                        ->orWhereIn('id', $agreement->deliverables()->whereNull('retired_at')->select('sub_activity_id')))
                    ->reorder(TextSort::lower('name')),
            ])
            ->get()
            ->sortBy(fn (ActivityType $type): string => mb_strtolower($type->contactFamily?->name.' › '.$type->name))
            ->values();
    }

    /**
     * Each row's own contract and the broadest credit for each type and sub-activity (0 for none).
     *
     * @param  EloquentCollection<int, ActivityType>  $selectable
     * @return array{family: array<int, float>, type: array<int, float>, sub: array<int, float>, credit: array<int, array<int, Progress>>}
     */
    private function contracts(Agreement $agreement, EloquentCollection $selectable, string $measure, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        // shortcut: agreement-wide deliverables aren't shown. They need a row of their own.
        $targets = ['family' => [], 'type' => [], 'sub' => []];
        $credited = [];
        $source = null;
        $deliverables = $agreement->deliverables()->whereNull('retired_at')
            ->where('contribution_basis', 'contact')
            ->with(['activityType', 'subActivity', 'contributions.activity', 'contributions.activityHistory'])
            ->get();

        foreach ($deliverables as $deliverable) {
            $level = match (true) {
                $deliverable->sub_activity_id !== null => 'sub',
                $deliverable->activity_type_id !== null => 'type',
                default => 'family',
            };
            $id = $deliverable->sub_activity_id ?? $deliverable->activity_type_id ?? $deliverable->contact_family_id;
            if ($id === null || $this->contractMeasure($deliverable) !== $measure) {
                continue;
            }

            $targets[$level][$id] = round(($targets[$level][$id] ?? 0.0) + (float) ($deliverable->target_quantity ?? 0), 2);
            // Every deliverable that gets here has the same unit, so any of them can total the merged credit.
            $source = $deliverable;
            foreach ($deliverable->contributions as $contribution) {
                $typeId = (int) ($contribution->activityHistory->activity_type_id ?? $contribution->activity?->activity_type_id);
                $subId = (int) ($contribution->activityHistory ?? $contribution->activity)?->sub_activity_id;
                $session = $contribution->agreement_activity_history_id ?? 'contribution-'.$contribution->id;
                $credited[$level][$typeId][$subId][$session] ??= $contribution;
            }
        }

        $credit = [];
        if ($source === null) {
            return [...$targets, 'credit' => $credit];
        }
        foreach ($selectable as $type) {
            $level = match (true) {
                isset($targets['family'][$type->contact_family_id]) => 'family',
                isset($targets['type'][$type->id]) => 'type',
                default => 'sub',
            };
            foreach ($credited[$level][$type->id] ?? [] as $subId => $entries) {
                $contributions = new EloquentCollection($entries);
                $credit[$type->id][$subId] = $this->deliverables->creditedProgress((clone $source)->setRelation('contributions', $contributions), $context, $from, $to, $includePrevious);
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
     * What was logged for each type and sub-activity, one amount per session. Only used where no contract applies.
     *
     * @param  array<int, int>  $typeIds
     * @return array<int, array<int, Progress>>
     */
    private function rawProgress(array $typeIds, string $measure, ReportContext $context, ?Carbon $from, ?Carbon $to, bool $includePrevious): array
    {
        $raw = [];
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
            ->select(['activity_type_id', 'sub_activity_id', 'activity_date', $column])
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
            $subId = (int) $entry->sub_activity_id;
            $date = Carbon::parse($entry->activity_date);
            $amount = round((float) $entry->{$column}, 2);
            $progress = $raw[$typeId][$subId] ?? $this->sumProgress([]);
            $progress['total'] = round($progress['total'] + $amount, 2);
            if ($from !== null && $date->toDateString() < $from->toDateString()) {
                $progress['previous'] = round($progress['previous'] + $amount, 2);
            } else {
                $month = $date->format('Y-m');
                $progress['months'][$month] = round(($progress['months'][$month] ?? 0.0) + $amount, 2);
            }
            $raw[$typeId][$subId] = $progress;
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
