<?php

namespace App\Support\Reports\Modules;

use App\Models\Agreement;
use App\Models\Program;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

abstract class GroupedBulletListModule implements ReportModule
{
    use InterpretsReportConfig;

    abstract public function key(): string;

    abstract public function label(): string;

    abstract public function description(): string;

    abstract public function icon(): string;

    abstract public function itemNoun(): string;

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
            'heading' => $this->label(),
            'groups' => [$this->systemGroup()],
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $programs = $this->availablePrograms($context->agreement())->keyBy('id');
        $groups = [];
        $rawGroups = $config['groups'] ?? null;

        if (is_array($rawGroups)) {
            foreach ($rawGroups as $group) {
                if (! is_array($group)) {
                    continue;
                }

                $programId = $this->intOrNull($group['program_id'] ?? null);
                $program = $programId !== null ? $programs->get($programId) : null;
                if (! $program instanceof Program) {
                    $programId = null;
                    $program = null;
                }

                $label = $this->stringValue($group['label'] ?? null);
                if ($label === '') {
                    $name = $program instanceof Program ? trim($program->name) : '';
                    $label = $name !== '' ? $name : ($programId !== null ? 'Program' : 'System');
                }

                $key = $this->stringValue($group['key'] ?? null);
                if ($key === '') {
                    $key = $programId !== null ? 'program-'.$programId : 'system';
                }

                $groups[] = [
                    'key' => $key,
                    'label' => $label,
                    'program_id' => $programId,
                    'items' => $this->cleanLines($group['items'] ?? []),
                ];
            }
        }

        if ($groups === []) {
            $groups[] = $this->systemGroup();
        }

        return [
            'heading' => $this->filledString($config['heading'] ?? null, $this->label()),
            'groups' => $groups,
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $hasItems = false;

        foreach ($config['groups'] as $group) {
            if ($group['items'] !== []) {
                $hasItems = true;
                break;
            }
        }

        return [
            'heading' => $config['heading'],
            'groups' => $config['groups'],
            'item_noun' => $this->itemNoun(),
            'empty_note' => 'Add '.$this->itemNoun().'s for each group.',
            'available_programs' => $this->availablePrograms($context->agreement()),
            'has_any_items' => $hasItems,
            'is_pdf' => $context->isPdf,
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        return $this->filledString($config['heading'] ?? null, $this->label());
    }

    public function printView(): string
    {
        return 'reports.modules.print.grouped-bullets';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.grouped-bullets';
    }

    /**
     * @return array{key: string, label: string, program_id: null, items: list<string>}
     */
    private function systemGroup(): array
    {
        return [
            'key' => 'system',
            'label' => 'System',
            'program_id' => null,
            'items' => [],
        ];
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
