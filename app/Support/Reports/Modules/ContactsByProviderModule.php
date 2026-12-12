<?php

namespace App\Support\Reports\Modules;

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\Organization;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ContactsByProviderModule implements ReportModule
{
    use InterpretsReportConfig;

    public function key(): string
    {
        return 'contacts_by_provider';
    }

    public function label(): string
    {
        return 'Contacts by Provider';
    }

    public function description(): string
    {
        return 'Provider organizations cross-tabulated against selected activity types and cancellations.';
    }

    public function icon(): string
    {
        return 'bi-building';
    }

    public function allowsMultiple(): bool
    {
        return false;
    }

    public function orientation(): string
    {
        return 'landscape';
    }

    public function supports(Model $reportable): bool
    {
        return $reportable instanceof Agreement;
    }

    public function defaultConfig(ReportContext $context): array
    {
        return [
            'heading' => 'Contacts by Provider',
            'activity_type_ids' => $this->orgLinkedActivityTypes($context)
                ->map(fn (ActivityType $type): int => $type->id)
                ->values()
                ->all(),
            'include_cancelled_column' => true,
            'cancelled_column_label' => 'Cancelled',
            'show_end_date_column' => false,
            'end_date_column_sublabel' => 'No longer coaching',
            'organization_end_dates' => [],
            'include_empty_organizations' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        return [
            'heading' => $this->filledString($config['heading'] ?? null, 'Contacts by Provider'),
            'activity_type_ids' => $this->intList($config['activity_type_ids'] ?? []),
            'include_cancelled_column' => $this->boolValue($config['include_cancelled_column'] ?? true, true),
            'cancelled_column_label' => $this->filledString($config['cancelled_column_label'] ?? null, 'Cancelled'),
            'show_end_date_column' => $this->boolValue($config['show_end_date_column'] ?? false, false),
            'end_date_column_sublabel' => $this->filledString($config['end_date_column_sublabel'] ?? null, 'No longer coaching'),
            'organization_end_dates' => $this->organizationEndDates($config['organization_end_dates'] ?? []),
            'include_empty_organizations' => $this->boolValue($config['include_empty_organizations'] ?? true, true),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $agreement = $context->agreement();
        $columns = $this->columns($config['activity_type_ids'], $context);
        $columnIds = $columns->map(fn (ActivityType $type): int => $type->id)->all();
        $activities = $context->baseActivitiesQuery(excludeCancelled: false)
            ->with(['organizations', 'activityType'])
            ->get();

        /** @var Collection<int, Organization> $organizations */
        $organizations = $agreement->organizations->keyBy('id');
        foreach ($activities as $activity) {
            foreach ($activity->organizations as $organization) {
                $organizations->put($organization->id, $organization);
            }
        }
        $organizations = $organizations
            ->sortBy(fn (Organization $organization): string => mb_strtolower($organization->name))
            ->values();

        /** @var array<int, array<int, int>> $counts */
        $counts = [];
        /** @var array<int, int> $cancelledCounts */
        $cancelledCounts = [];
        foreach ($activities as $activity) {
            foreach ($activity->organizations as $organization) {
                if ($activity->cancelled) {
                    $cancelledCounts[$organization->id] = ($cancelledCounts[$organization->id] ?? 0) + 1;

                    continue;
                }

                $typeId = (int) $activity->activity_type_id;
                if (! in_array($typeId, $columnIds, true)) {
                    continue;
                }

                $counts[$organization->id][$typeId] = ($counts[$organization->id][$typeId] ?? 0) + 1;
            }
        }

        /** @var array<int, string> $endDates */
        $endDates = $config['organization_end_dates'];
        /** @var list<array{id: int, name: string, end_date: string}> $organizationOptions */
        $organizationOptions = [];
        /** @var list<array{id: int, name: string, counts: array<int, int>, cancelled: int, end_date: string}> $rows */
        $rows = [];
        /** @var array<int, int> $columnTotals */
        $columnTotals = array_fill_keys($columnIds, 0);
        $cancelledTotal = 0;

        foreach ($organizations as $organization) {
            $endDate = $endDates[$organization->id] ?? '';
            $organizationOptions[] = [
                'id' => $organization->id,
                'name' => $organization->name,
                'end_date' => $endDate,
            ];

            /** @var array<int, int> $rowCounts */
            $rowCounts = [];
            foreach ($columnIds as $columnId) {
                $rowCounts[$columnId] = $counts[$organization->id][$columnId] ?? 0;
            }
            $cancelled = $cancelledCounts[$organization->id] ?? 0;
            $isEmpty = $cancelled === 0 && array_sum($rowCounts) === 0;
            if (! $config['include_empty_organizations'] && $isEmpty) {
                continue;
            }

            foreach ($columnIds as $columnId) {
                $columnTotals[$columnId] += $rowCounts[$columnId];
            }
            $cancelledTotal += $cancelled;
            $rows[] = [
                'id' => $organization->id,
                'name' => $organization->name,
                'counts' => $rowCounts,
                'cancelled' => $cancelled,
                'end_date' => $endDate,
            ];
        }

        return [
            'heading' => $config['heading'],
            'columns' => $columns->map(fn (ActivityType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
            ])->values()->all(),
            'rows' => $rows,
            'column_totals' => $columnTotals,
            'cancelled_total' => $cancelledTotal,
            'include_cancelled_column' => $config['include_cancelled_column'],
            'cancelled_column_label' => $config['cancelled_column_label'],
            'show_end_date_column' => $config['show_end_date_column'],
            'end_date_column_sublabel' => $config['end_date_column_sublabel'],
            'include_empty_organizations' => $config['include_empty_organizations'],
            'available_activity_types' => $this->availableActivityTypes($agreement, $config['activity_type_ids'])
                ->map(fn (ActivityType $type): array => ['id' => $type->id, 'name' => $type->name])
                ->values()
                ->all(),
            'organization_options' => $organizationOptions,
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        return $this->sanitizeConfig($config, $context)['heading'];
    }

    public function printView(): string
    {
        return 'reports.modules.print.contacts-by-provider';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.contacts-by-provider';
    }

    /**
     * @param  list<int>  $selectedIds
     * @return Collection<int, ActivityType>
     */
    private function columns(array $selectedIds, ReportContext $context): Collection
    {
        if ($selectedIds !== []) {
            $selected = ActivityType::query()->whereIn('id', $selectedIds)->get()
                ->sortBy(fn (ActivityType $type): string => mb_strtolower($type->name))
                ->values();
            if ($selected->isNotEmpty()) {
                return $selected;
            }
        }

        return $this->orgLinkedActivityTypes($context);
    }

    /**
     * @return Collection<int, ActivityType>
     */
    private function orgLinkedActivityTypes(ReportContext $context): Collection
    {
        /** @var array<int, ActivityType> $types */
        $types = [];
        $activities = $context->baseActivitiesQuery(excludeCancelled: true)
            ->whereHas('organizations')
            ->with('activityType')
            ->get();

        foreach ($activities as $activity) {
            $type = $activity->activityType;
            if ($type instanceof ActivityType) {
                $types[$type->id] = $type;
            }
        }

        return collect($types)
            ->sortBy(fn (ActivityType $type): string => mb_strtolower($type->name))
            ->values();
    }

    /**
     * @param  list<int>  $selectedIds
     * @return Collection<int, ActivityType>
     */
    private function availableActivityTypes(Agreement $agreement, array $selectedIds): Collection
    {
        $ids = Activity::query()
            ->whereHas('agreements', fn (Builder $query) => $query->whereKey($agreement->id))
            ->whereNotNull('activity_type_id')
            ->distinct()
            ->pluck('activity_type_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->merge($selectedIds)
            ->unique()
            ->values();

        return ActivityType::query()
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (ActivityType $type): string => mb_strtolower($type->name))
            ->values();
    }

    /**
     * @return array<int, string>
     */
    private function organizationEndDates(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $dates = [];
        foreach ($value as $key => $date) {
            if (is_int($key)) {
                $id = $key;
            } elseif (preg_match('/^\d+$/', $key) === 1) {
                $id = (int) $key;
            } else {
                continue;
            }
            if ($id <= 0 || (! is_string($date) && ! is_int($date) && ! is_float($date))) {
                continue;
            }

            $text = trim((string) $date);
            if ($text === '') {
                continue;
            }

            $dates[$id] = $text;
        }

        return $dates;
    }
}
