<?php

namespace App\Support\Reports\Modules;

use App\Models\Agreement;
use App\Models\Program;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class StrengthsActionItemsModule implements ReportModule
{
    use InterpretsReportConfig;

    public function key(): string
    {
        return 'strengths_action_items';
    }

    public function label(): string
    {
        return 'Strengths & Action Items';
    }

    public function description(): string
    {
        return 'Bullet-point strengths and action items grouped by System and involved programs.';
    }

    public function icon(): string
    {
        return 'bi-list-check';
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
            'heading' => 'Strengths & Action Items',
            'groups' => [[
                'key' => 'system',
                'label' => 'System',
                'program_id' => null,
                'strengths' => [],
                'action_items' => [],
            ]],
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $groups = [];
        $rawGroups = $config['groups'] ?? null;

        if (is_array($rawGroups)) {
            foreach ($rawGroups as $group) {
                if (! is_array($group)) {
                    continue;
                }

                $programId = $this->intOrNull($group['program_id'] ?? null);
                $label = $this->stringValue($group['label'] ?? null);
                if ($label === '') {
                    $label = $programId !== null
                        ? (Program::query()->whereKey($programId)->value('name') ?: 'Program')
                        : 'System';
                }

                $key = $this->stringValue($group['key'] ?? null);
                if ($key === '') {
                    $key = $programId !== null ? 'program-'.$programId : 'system';
                }

                $groups[] = [
                    'key' => $key,
                    'label' => $label,
                    'program_id' => $programId,
                    'strengths' => $this->cleanLines($group['strengths'] ?? []),
                    'action_items' => $this->cleanLines($group['action_items'] ?? []),
                ];
            }
        }

        if ($groups === []) {
            $groups[] = [
                'key' => 'system',
                'label' => 'System',
                'program_id' => null,
                'strengths' => [],
                'action_items' => [],
            ];
        }

        return [
            'heading' => $this->filledString($config['heading'] ?? null, 'Strengths & Action Items'),
            'groups' => $groups,
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $hasItems = false;

        foreach ($config['groups'] as $group) {
            if ($group['strengths'] !== [] || $group['action_items'] !== []) {
                $hasItems = true;
                break;
            }
        }

        return [
            'heading' => $config['heading'],
            'groups' => $config['groups'],
            'available_programs' => $this->availablePrograms($context->agreement()),
            'has_any_items' => $hasItems,
            'is_pdf' => $context->isPdf,
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        return $this->sanitizeConfig($config, $context)['heading'];
    }

    public function printView(): string
    {
        return 'reports.modules.print.strengths-action-items';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.strengths-action-items';
    }

    /**
     * @return Collection<int, Program>
     */
    private function availablePrograms(Agreement $agreement): Collection
    {
        $agreement->loadMissing('programs');

        $linked = Program::query()
            ->whereHas('activities', function ($query) use ($agreement): void {
                $query->whereHas('agreements', fn ($agreements) => $agreements->whereKey($agreement->id));
            })
            ->get();

        return $agreement->programs
            ->concat($linked)
            ->unique('id')
            ->sortBy(fn (Program $program): string => mb_strtolower($program->name))
            ->values();
    }
}
