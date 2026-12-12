<?php

namespace App\Support\Reports\Modules;

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\AgreementDeliverable;
use App\Models\Organization;
use App\Models\Program;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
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

    public function supports(Model $reportable): bool
    {
        return $reportable instanceof Agreement;
    }

    public function defaultConfig(ReportContext $context): array
    {
        return [
            'heading' => 'Contact List',
            'show_model_column' => 'auto',
            'show_organizations' => true,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $showModel = $config['show_model_column'] ?? 'auto';

        return [
            'heading' => $this->filledString($config['heading'] ?? null, 'Contact List'),
            'show_model_column' => in_array($showModel, ['auto', 'always', 'never'], true) ? $showModel : 'auto',
            'show_organizations' => $this->boolValue($config['show_organizations'] ?? true, true),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $agreement = $context->agreement();
        $agreement->loadMissing('programs');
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

        $programIds = $agreement->programs->pluck('id');
        foreach ($activities as $activity) {
            $programIds = $programIds->merge($activity->programs->pluck('id'));
        }
        $involvedProgramCount = $programIds->unique()->count();
        $showModel = match ($config['show_model_column']) {
            'always' => true,
            'never' => false,
            default => $involvedProgramCount > 1,
        };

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
            'heading' => $config['heading'],
            'show_model' => $showModel,
            'show_model_column' => $config['show_model_column'],
            'show_organizations' => $config['show_organizations'],
            'involved_program_count' => $involvedProgramCount,
            'rows' => $rows,
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        return $this->sanitizeConfig($config, $context)['heading'];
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
}
