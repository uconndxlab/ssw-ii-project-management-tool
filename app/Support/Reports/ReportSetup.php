<?php

namespace App\Support\Reports;

use App\Models\Report;
use App\Models\ReportBlock;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;

/**
 * The settings and ordered sections a viewer has accepted. Activity data is always resolved afresh.
 *
 * @phpstan-import-type ResolvedBlock from ReportPdfRenderer
 *
 * @phpstan-type Settings array{version: int, title: string, period_start: string, period_end: string, include_internal_only: bool, include_cancelled: bool, include_not_yet_complete: bool}
 * @phpstan-type Section array{type: string, config: array<string, mixed>, version: int}
 * @phpstan-type Waiting array{sections: list<string>, settings: bool, list: null|array{added: list<string>, removed: list<array{id: string, name: string}>, reordered: bool}}
 */
final readonly class ReportSetup
{
    /**
     * @param  Settings  $settings
     * @param  array<string, Section>  $sections
     */
    private function __construct(
        private int $reportId,
        public array $settings,
        private array $sections,
    ) {}

    public static function fromReport(Report $report): self
    {
        $filters = $report->effectiveSettings();
        $sections = [];
        foreach ($report->blocks as $block) {
            $sections[$block->id] = ['type' => $block->type, 'config' => $block->config, 'version' => $block->version];
        }

        return new self($report->id, [
            'version' => $report->version,
            'title' => $report->title,
            'period_start' => $report->period_start?->toDateString() ?? '',
            'period_end' => $report->period_end?->toDateString() ?? '',
            'include_internal_only' => ! $filters['exclude_internal_only'],
            'include_cancelled' => ! $filters['exclude_cancelled'],
            'include_not_yet_complete' => ! $filters['exclude_not_yet_complete'],
        ], $sections);
    }

    public function encode(): string
    {
        return Crypt::encryptString(json_encode([
            'report_setup' => $this->reportId,
            'settings' => $this->settings,
            'sections' => $this->sections,
        ], JSON_THROW_ON_ERROR));
    }

    public static function decode(Report $report, mixed $input): ?self
    {
        if (! is_string($input)) {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($input), true);
        } catch (DecryptException) {
            return null;
        }

        $settings = $data['settings'] ?? null;
        if (($data['report_setup'] ?? null) !== $report->id
            || ! is_array($data['sections'] ?? null)
            || ! is_array($settings)
            || ! is_int($settings['version'] ?? null)
            || ! is_string($settings['title'] ?? null)
            || ! is_string($settings['period_start'] ?? null)
            || ! is_string($settings['period_end'] ?? null)
            || ! is_bool($settings['include_internal_only'] ?? null)
            || ! is_bool($settings['include_cancelled'] ?? null)
            || ! is_bool($settings['include_not_yet_complete'] ?? null)) {
            return null;
        }

        return new self($report->id, $settings, $data['sections']);
    }

    public function contains(string $id): bool
    {
        return isset($this->sections[$id]);
    }

    /** @param  list<string>  $parts */
    public function taking(self $saved, array $parts): self
    {
        if ($parts === []) {
            return $this;
        }

        if (in_array('all', $parts, true)) {
            return $saved;
        }

        $sections = in_array('list', $parts, true) ? $saved->sections : $this->sections;
        foreach ($sections as $id => $section) {
            $sections[$id] = in_array($id, $parts, true)
                ? ($saved->sections[$id] ?? $section)
                : ($this->sections[$id] ?? $section);
        }

        return new self($this->reportId, in_array('settings', $parts, true) ? $saved->settings : $this->settings, $sections);
    }

    public function sameList(self $saved): bool
    {
        return array_keys($this->sections) === array_keys($saved->sections);
    }

    /** @return list<string> */
    public function outdated(self $saved): array
    {
        $ids = [];
        foreach ($this->sections as $id => $section) {
            if (($saved->sections[$id]['version'] ?? 0) > $section['version']) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  list<ResolvedBlock>  $shown
     * @param  list<ResolvedBlock>  $latest
     * @return Waiting
     */
    public function waiting(self $saved, array $shown, array $latest): array
    {
        $list = null;
        if (! $this->sameList($saved)) {
            $names = [];
            foreach ([...$shown, ...$latest] as $block) {
                $names[$block['id']] = $block['subtitle'] ?: $block['module']->label();
            }
            $added = [];
            foreach (array_diff_key($saved->sections, $this->sections) as $id => $section) {
                $added[] = $names[$id] ?? $section['type'];
            }
            $removed = [];
            foreach (array_diff_key($this->sections, $saved->sections) as $id => $section) {
                $removed[] = ['id' => $id, 'name' => $names[$id] ?? $section['type']];
            }
            $reordered = array_keys(array_intersect_key($this->sections, $saved->sections))
                !== array_keys(array_intersect_key($saved->sections, $this->sections));
            $list = compact('added', 'removed', 'reordered');
        }

        return ['sections' => $this->outdated($saved), 'list' => $list, 'settings' => $this->settings !== $saved->settings];
    }

    /** Detached models for rendering only. Keep live metadata and the agreement from the saved report. */
    public function forDisplay(Report $saved): Report
    {
        $report = (new Report)->setRawAttributes($saved->getAttributes());
        $report->setRelation('reportable', $saved->reportable);
        $report->version = $this->settings['version'];
        $report->title = $this->settings['title'];
        $report->fill([
            'period_start' => $this->settings['period_start'] === '' ? null : $this->settings['period_start'],
            'period_end' => $this->settings['period_end'] === '' ? null : $this->settings['period_end'],
        ]);
        $report->settings_json = [
            'exclude_internal_only' => ! $this->settings['include_internal_only'],
            'exclude_cancelled' => ! $this->settings['include_cancelled'],
            'exclude_not_yet_complete' => ! $this->settings['include_not_yet_complete'],
        ];
        $blocks = [];
        foreach ($this->sections as $id => $section) {
            $blocks[] = (new ReportBlock)->forceFill($section + [
                'id' => $id,
                'position' => count($blocks),
                'report_id' => $this->reportId,
            ]);
        }

        return $report->setRelation('blocks', new Collection($blocks));
    }
}
