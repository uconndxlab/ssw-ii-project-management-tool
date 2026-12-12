<?php

namespace App\Support\Reports\Modules;

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\ContactFamily;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\MonthAxis;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ImplementationSupportModule implements ReportModule
{
    use InterpretsReportConfig;

    public function key(): string
    {
        return 'implementation_support';
    }

    public function label(): string
    {
        return 'Implementation Support';
    }

    public function description(): string
    {
        return 'Monthly activity completions grouped by contact family and activity type.';
    }

    public function icon(): string
    {
        return 'bi-calendar3-week';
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
            'heading' => 'Implementation Support',
            'contact_family_ids' => [],
            'window_start' => '',
            'window_end' => '',
            'show_activity_types' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        return [
            'heading' => $this->filledString($config['heading'] ?? null, 'Implementation Support'),
            'contact_family_ids' => $this->intList($config['contact_family_ids'] ?? []),
            'window_start' => $this->dateString($config['window_start'] ?? null),
            'window_end' => $this->dateString($config['window_end'] ?? null),
            'show_activity_types' => $this->boolValue($config['show_activity_types'] ?? true, true),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $agreement = $context->agreement();
        [$from, $to] = $this->reportingWindow($config, $context);
        $axis = MonthAxis::build($from, $to);
        /** @var array<string, int> $zeros */
        $zeros = [];
        foreach ($axis['months'] as $month) {
            $zeros[$month['key']] = 0;
        }
        /** @var array<string, int> $monthly */
        $monthly = $zeros;

        $familyIds = $config['contact_family_ids'];
        $activities = $context->baseActivitiesQuery($from, $to)
            ->with(['activityType.contactFamily'])
            ->get()
            ->filter(function (Activity $activity) use ($familyIds): bool {
                $familyId = $activity->activityType?->contact_family_id;
                if ($familyId === null) {
                    return false;
                }

                if ($familyIds === []) {
                    return true;
                }

                return in_array((int) $familyId, $familyIds, true);
            });

        /** @var array<int, array{id: int, name: string, months: array<string, int>, total: int, types: array<int, array{id: int, name: string, months: array<string, int>, total: int}>}> $families */
        $families = [];

        foreach ($activities as $activity) {
            $family = $activity->activityType?->contactFamily;
            $type = $activity->activityType;
            if ($family === null || $type === null) {
                continue;
            }

            $count = max(1, (int) $activity->completion_count);
            $monthKey = $activity->engagement_date->format('Y-m');
            $onAxis = $axis['months'] === [] || array_key_exists($monthKey, $monthly);
            if (! $onAxis) {
                continue;
            }

            $familyRow = $families[$family->id] ?? [
                'id' => $family->id,
                'name' => $family->name,
                'months' => $zeros,
                'total' => 0,
                'types' => [],
            ];
            $typeRow = $familyRow['types'][$type->id] ?? [
                'id' => $type->id,
                'name' => $type->name,
                'months' => $zeros,
                'total' => 0,
            ];

            $familyRow['total'] = $familyRow['total'] + $count;
            $typeRow['total'] = $typeRow['total'] + $count;
            if (array_key_exists($monthKey, $monthly)) {
                $familyMonths = $familyRow['months'];
                $typeMonths = $typeRow['months'];
                $familyMonths[$monthKey] = $familyMonths[$monthKey] + $count;
                $typeMonths[$monthKey] = $typeMonths[$monthKey] + $count;
                $familyRow['months'] = $familyMonths;
                $typeRow['months'] = $typeMonths;
                $monthly[$monthKey] = $monthly[$monthKey] + $count;
            }

            $familyRow['types'][$type->id] = $typeRow;
            $families[$family->id] = $familyRow;
        }

        $rows = [];
        foreach ($families as $family) {
            $types = array_values($family['types']);
            usort($types, fn (array $left, array $right): int => strcasecmp($left['name'], $right['name']));
            $family['types'] = $types;
            $rows[] = $family;
        }

        usort($rows, fn (array $left, array $right): int => strcasecmp($left['name'], $right['name']));

        return [
            'heading' => $config['heading'],
            'period_label' => $this->rangeLabel($from, $to),
            'axis' => $axis,
            'families' => $rows,
            'monthly_totals' => $monthly,
            'grand_total' => array_sum(array_column($rows, 'total')),
            'show_activity_types' => $config['show_activity_types'],
            'available_families' => $this->availableFamilies($agreement),
            'agreement_window_hint' => $this->agreementWindowHint($agreement),
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        return $this->sanitizeConfig($config, $context)['heading'];
    }

    public function printView(): string
    {
        return 'reports.modules.print.implementation-support';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.implementation-support';
    }

    /**
     * @return Collection<int, ContactFamily>
     */
    private function availableFamilies(Agreement $agreement): Collection
    {
        return ContactFamily::query()
            ->whereHas('activityTypes', function ($query) use ($agreement): void {
                $query->whereHas('activities', function ($query) use ($agreement): void {
                    $query->whereHas('agreements', fn ($agreements) => $agreements->whereKey($agreement->id));
                });
            })
            ->get()
            ->sortBy(fn (ContactFamily $family): string => mb_strtolower($family->name))
            ->values();
    }
}
