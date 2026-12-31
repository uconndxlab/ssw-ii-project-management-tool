<?php

namespace App\Support\Reports\Modules;

use App\Models\Agreement;
use App\Models\Program;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use Illuminate\Support\Collection;

abstract class GroupedBulletListModule extends BaseReportModule
{
    abstract public function key(): string;

    abstract public function label(): string;

    abstract public function description(): string;

    abstract public function icon(): string;

    abstract public function itemNoun(): string;

    public function defaultConfig(ReportContext $context): array
    {
        return [
            'heading' => '',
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
            'heading' => $this->textOverride($config['heading'] ?? null, $this->label()),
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
            'heading' => $this->outlineSubtitle($config, $context),
            'groups' => $config['groups'],
            'item_noun' => $this->itemNoun(),
            'empty_note' => 'Add '.$this->itemNoun().'s for each group.',
            'available_programs' => $this->availablePrograms($context->agreement()),
            'has_any_items' => $hasItems,
            'is_pdf' => $context->isPdf,
        ];
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        $programs = $data['available_programs']->pluck('id')->all();
        $issues = [];
        foreach ($config['groups'] as $group) {
            // The key keeps the program's id after sanitizeConfig drops the link.
            if (preg_match('/^program-(\d+)$/', $group['key'], $match) === 1 && ! in_array((int) $match[1], $programs, true)) {
                $issues[] = new ReportIssue('groups.'.$group['key'], $group['label'].' is no longer on this agreement', 'Remove its list from the section.', stops: true);
            }
        }
        if (! $data['has_any_items']) {
            $issues[] = new ReportIssue('groups', 'Nothing is listed', 'Only the heading will print.');
        }

        return $issues;
    }

    protected function viewName(): string
    {
        return 'grouped-bullets';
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
