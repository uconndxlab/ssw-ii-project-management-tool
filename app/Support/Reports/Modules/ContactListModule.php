<?php

namespace App\Support\Reports\Modules;

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\AgreementDeliverable;
use App\Models\Organization;
use App\Models\Program;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportPagePacker;
use Illuminate\Database\Eloquent\Model;

class ContactListModule implements ReportModule
{
    use InterpretsReportConfig;

    public function key(): string
    {
        return 'contact_list';
    }

    public function label(): string
    {
        return 'Contact List';
    }

    public function description(): string
    {
        return 'Chronological table of activities with deliverable, contact type, and optional program model.';
    }

    public function icon(): string
    {
        return 'bi-table';
    }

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

    public function defaultConfig(ReportContext $context): array
    {
        return [
            'heading' => '',
            'show_model_column' => true,
            'show_organizations' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        return [
            'heading' => $this->textOverride($config['heading'] ?? null, $this->label()),
            'show_model_column' => $this->boolValue($config['show_model_column'] ?? true, true),
            'show_organizations' => $this->boolValue($config['show_organizations'] ?? true, true),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $heading = $this->outlineSubtitle($config, $context);
        $agreement = $context->agreement();
        $activities = $context->baseActivitiesQuery()
            ->with([
                'activityType.contactFamily',
                'subActivity',
                'programs',
                'organizations',
                'deliverableContributions.deliverable.activityType',
                'deliverableContributions.deliverable.subActivity',
                'deliverableContributions.deliverable.contactFamily',
                'deliverableContributions.deliverable.program',
            ])
            ->orderBy('engagement_date')
            ->orderBy('id')
            ->get();

        $showModel = $config['show_model_column'];

        $rows = [];
        foreach ($activities as $activity) {
            $rows[] = [
                'date' => $activity->engagement_date->format('M j, Y'),
                'deliverable' => $this->deliverableText($activity, $agreement),
                'contact' => $activity->classificationLabel(),
                'organizations' => $activity->organizations
                    ->sortBy(fn (Organization $organization): string => mb_strtolower($organization->name))
                    ->pluck('name')
                    ->implode(', '),
                'model' => $activity->programs
                    ->sortBy(fn (Program $program): string => mb_strtolower($program->name))
                    ->pluck('name')
                    ->implode(', '),
            ];
        }

        return [
            'heading' => $heading,
            'show_model' => $showModel,
            'show_model_column' => $config['show_model_column'],
            'show_organizations' => $config['show_organizations'],
            'rows' => $rows,
            'pages' => $this->packRows($rows, $heading, $config['show_organizations'], $showModel, $context->leadsWithBanner, $context->isLandscape()),
        ];
    }

    public function printView(): string
    {
        return 'reports.modules.print.contact-list';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.contact-list';
    }

    private function deliverableText(Activity $activity, Agreement $agreement): string
    {
        $labels = [];
        foreach ($activity->deliverableContributions as $contribution) {
            if ((int) $contribution->agreement_id !== (int) $agreement->id) {
                continue;
            }

            $deliverable = $contribution->deliverable;
            if (! $deliverable instanceof AgreementDeliverable) {
                continue;
            }

            $label = $deliverable->reportLabel();
            if ($label !== '' && ! in_array($label, $labels, true)) {
                $labels[] = $label;
            }
        }

        if ($labels !== []) {
            return implode(', ', $labels);
        }

        $family = $activity->activityType?->contactFamily?->name;

        return is_string($family) && $family !== '' ? $family : '—';
    }

    /**
     * @param  list<array{date: string, deliverable: string, contact: string, organizations: string, model: string}>  $rows
     * @return list<list<array{date: string, deliverable: string, contact: string, organizations: string, model: string}>>
     */
    private function packRows(array $rows, string $heading, bool $showOrganizations, bool $showModel, bool $leadsWithBanner, bool $landscape): array
    {
        $widths = $this->naturalInnerWidths($rows, $showOrganizations, $showModel, $landscape)
            ?? $this->columnInnerWidths($showOrganizations, $showModel, $landscape);
        $heights = [];
        foreach ($rows as $row) {
            $heights[] = $this->rowHeight($row, $widths, $showOrganizations, $showModel);
        }

        $chrome = ReportPagePacker::headingHeight($heading, $landscape) + $this->tableHeaderHeight();
        [$first, $later] = ReportPagePacker::contentBudgets($chrome, $leadsWithBanner, $landscape);

        return ReportPagePacker::chunk($rows, $heights, $first, $later);
    }

    /**
     * The table lays out automatically, so when every column's longest cell fits across the page
     * each column gets that width and no row wraps.
     *
     * @param  list<array{date: string, deliverable: string, contact: string, organizations: string, model: string}>  $rows
     * @return array{date: float, deliverable: float, contact: float, organizations: float, model: float}|null
     */
    private function naturalInnerWidths(array $rows, bool $showOrganizations, bool $showModel, bool $landscape): ?array
    {
        $columns = ['date', 'deliverable', 'contact'];
        if ($showOrganizations) {
            $columns[] = 'organizations';
        }
        if ($showModel) {
            $columns[] = 'model';
        }

        $widths = ['date' => 0.0, 'deliverable' => 0.0, 'contact' => 0.0, 'organizations' => 0.0, 'model' => 0.0];
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $value = $row[$column] !== '' ? $row[$column] : '—';
                $widths[$column] = max($widths[$column], ReportPagePacker::textWidth($value, 10));
            }
        }

        $total = 0.0;
        foreach ($columns as $column) {
            $total += $widths[$column] + ReportPagePacker::px(16);
        }

        // 5% slack on top of the already-wide character estimate: an unexpected wrap would overflow the page.
        return $total <= ReportPagePacker::contentWidth($landscape) * 0.95 ? $widths : null;
    }

    /**
     * @return array{date: float, deliverable: float, contact: float, organizations: float, model: float}
     */
    private function columnInnerWidths(bool $showOrganizations, bool $showModel, bool $landscape): array
    {
        $date = 30.0;
        $others = 2 + ($showOrganizations ? 1 : 0) + ($showModel ? 1 : 0);
        $shared = ((ReportPagePacker::contentWidth($landscape) - $date) / $others) - ReportPagePacker::px(16);

        return [
            'date' => $date - ReportPagePacker::px(16),
            'deliverable' => $shared,
            'contact' => $shared,
            'organizations' => $shared,
            'model' => $shared,
        ];
    }

    /**
     * @param  array{date: string, deliverable: string, contact: string, organizations: string, model: string}  $row
     * @param  array{date: float, deliverable: float, contact: float, organizations: float, model: float}  $widths
     */
    private function rowHeight(array $row, array $widths, bool $showOrganizations, bool $showModel): float
    {
        $lines = max(
            ReportPagePacker::textLines($row['date'], $widths['date'], 10),
            ReportPagePacker::textLines($row['deliverable'], $widths['deliverable'], 10),
            ReportPagePacker::textLines($row['contact'], $widths['contact'], 10),
        );
        if ($showOrganizations) {
            $organizations = $row['organizations'] !== '' ? $row['organizations'] : '—';
            $lines = max($lines, ReportPagePacker::textLines($organizations, $widths['organizations'], 10));
        }
        if ($showModel) {
            $model = $row['model'] !== '' ? $row['model'] : '—';
            $lines = max($lines, ReportPagePacker::textLines($model, $widths['model'], 10));
        }

        // mPDF sets table cells at about 1.2 line height (a 1-line row measures 7.8mm); 1.25 keeps a little slack.
        return ReportPagePacker::linesHeight($lines, 10, ReportPagePacker::px(13), 1.25);
    }

    private function tableHeaderHeight(): float
    {
        return ReportPagePacker::linesHeight(1, 9, ReportPagePacker::px(13), 1.25);
    }
}
