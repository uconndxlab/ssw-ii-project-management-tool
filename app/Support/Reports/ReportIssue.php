<?php

namespace App\Support\Reports;

/**
 * Something wrong with a section's saved settings, shown wherever the author can fix it.
 */
final readonly class ReportIssue
{
    /**
     * @param  bool  $stops  Whether the report can't be exported until this is fixed.
     * @param  bool  $replacesPage  Whether the section can't print, so the preview shows a card in place of its page.
     * @param  list<array{field: string, id: int, name: string}>  $picks  Missing picks the author can remove.
     * @param  bool  $refused  Whether the section can't be saved with this.
     */
    public function __construct(
        public string $field,
        public string $title,
        public string $detail = '',
        public bool $stops = false,
        public bool $replacesPage = false,
        public array $picks = [],
        public bool $refused = false,
    ) {}

    /**
     * Names this issue in the report's ignored warnings. The wording is part of it, so a warning comes back when what it says changes.
     *
     * @param  string  $owner  The section's id, or "report".
     */
    public function key(string $owner): string
    {
        return sha1(implode("\n", [$owner, $this->field, $this->title, $this->detail]));
    }
}
