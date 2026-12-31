<?php

namespace App\Support\Reports\Modules;

use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\Organization;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use App\Support\Reports\ReportPagePacker;
use Illuminate\Support\Collection;

class ContactsByProviderModule extends BaseReportModule
{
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

    public function pickFields(): array
    {
        return ['activity_type_ids' => ['noun' => 'activity type', 'model' => ActivityType::class]];
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        $issues = parent::issues($saved, $config, $data, $context);
        if ($data['rows'] === [] && ! $this->hasMissingPicks($issues)) {
            $issues[] = new ReportIssue(
                $config['activity_type_ids'] === [] ? 'activity_type_ids' : '',
                rtrim($data['empty_message'], '.'),
                'Only that message will print.',
            );
        }
        // Only the dates shown in the editor, and only while their column prints.
        $mistyped = array_filter(
            $config['show_end_date_column'] ? $data['organization_options'] : [],
            fn (array $organization): bool => $this->mistypedYear($this->configDate($organization['end_date'])),
        );
        if ($mistyped !== []) {
            $issues[] = $this->mistypedYearIssue('organization_end_dates', 'Check '.implode(', ', array_column($mistyped, 'name')).'.');
        }

        return $issues;
    }

    public function defaultConfig(ReportContext $context): array
    {
        return [
            'heading' => '',
            'activity_type_ids' => $this->availableActivityTypes($context->agreement())->pluck('id')->all(),
            'include_cancelled_column' => true,
            'cancelled_column_label' => '',
            'show_end_date_column' => false,
            'end_date_column_sublabel' => '',
            'organization_end_dates' => [],
            'include_empty_organizations' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        return [
            'heading' => $this->textOverride($config['heading'] ?? null, $this->label()),
            'activity_type_ids' => $this->selectionIds(
                $config['activity_type_ids'] ?? [],
                $this->availableActivityTypes($context->agreement())->pluck('id')->all(),
            ),
            'include_cancelled_column' => $this->boolValue($config['include_cancelled_column'] ?? true, true),
            'cancelled_column_label' => $this->textOverride($config['cancelled_column_label'] ?? null, 'Cancelled'),
            'show_end_date_column' => $this->boolValue($config['show_end_date_column'] ?? false, false),
            'end_date_column_sublabel' => $this->textOverride($config['end_date_column_sublabel'] ?? null, 'No longer coaching'),
            'organization_end_dates' => $this->organizationEndDates($config['organization_end_dates'] ?? []),
            'include_empty_organizations' => $this->boolValue($config['include_empty_organizations'] ?? true, true),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $agreement = $context->agreement();
        $availableTypes = $this->availableActivityTypes($agreement);
        $activities = $context->baseActivitiesQuery(excludeCancelled: false)
            ->with('organizations')
            ->get();
        $columns = $availableTypes->whereInStrict('id', $config['activity_type_ids'])->values();
        $columnIds = $columns->map(fn (ActivityType $type): int => $type->id)->all();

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
            if ($config['activity_type_ids'] === []) {
                continue;
            }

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
                'end_date' => $this->configDate($endDate)?->format('M j, Y') ?? '',
            ];
        }

        $columnRows = [];
        foreach ($columns as $type) {
            $columnRows[] = [
                'id' => $type->id,
                'name' => $type->name,
            ];
        }
        $cancelledLabel = $this->filledString($config['cancelled_column_label'], 'Cancelled');

        return [
            'heading' => $this->outlineSubtitle($config, $context),
            'empty_message' => $config['activity_type_ids'] === [] ? 'No activity types selected.' : 'No provider organizations in this report.',
            'columns' => $columnRows,
            'column_bands' => $this->columnBands(
                $columnRows,
                $config['include_cancelled_column'],
                $cancelledLabel,
                $config['show_end_date_column'],
                $context->isLandscape(),
            ),
            'rows' => $rows,
            'column_totals' => $columnTotals,
            'cancelled_total' => $cancelledTotal,
            'include_cancelled_column' => $config['include_cancelled_column'],
            'cancelled_column_label' => $cancelledLabel,
            'show_end_date_column' => $config['show_end_date_column'],
            'end_date_column_sublabel' => $this->filledString($config['end_date_column_sublabel'], 'No longer coaching'),
            'include_empty_organizations' => $config['include_empty_organizations'],
            'available_activity_types' => $availableTypes
                ->map(fn (ActivityType $type): array => ['id' => $type->id, 'name' => $type->name])
                ->values()
                ->all(),
            'organization_options' => $organizationOptions,
        ];
    }

    protected function viewName(): string
    {
        return 'contacts-by-provider';
    }

    /**
     * Count columns split so each band, plus the repeated provider columns, fits the content width.
     *
     * @param  list<array{id: int, name: string}>  $columns
     * @return list<list<array{id: int|null, name: string, cancelled: bool}>>
     */
    private function columnBands(array $columns, bool $includeCancelled, string $cancelledLabel, bool $showEndDate, bool $landscape): array
    {
        /** @var list<array{id: int|null, name: string, cancelled: bool}> $countColumns */
        $countColumns = [];
        foreach ($columns as $column) {
            $countColumns[] = [
                'id' => $column['id'],
                'name' => $column['name'],
                'cancelled' => false,
            ];
        }
        if ($includeCancelled) {
            $countColumns[] = [
                'id' => null,
                'name' => $cancelledLabel,
                'cancelled' => true,
            ];
        }
        if ($countColumns === []) {
            return [];
        }

        $fixed = 34.0 + ($showEndDate ? 24.0 : 0.0);
        $perBand = (int) floor((ReportPagePacker::contentWidth($landscape) - $fixed) / 16.0);

        return array_chunk($countColumns, max(1, $perBand));
    }

    /**
     * @return Collection<int, ActivityType>
     */
    private function availableActivityTypes(Agreement $agreement): Collection
    {
        return once(fn (): Collection => ActivityType::query()
            ->whereIn('id', $agreement->activities()->select('activities.activity_type_id'))
            ->get()
            ->sortBy(fn (ActivityType $type): string => mb_strtolower($type->name))
            ->values());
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
            $id = $this->intOrNull($key);
            $date = $this->dateString($date);
            if ($id !== null && $date !== '') {
                $dates[$id] = $date;
            }
        }

        return $dates;
    }
}
