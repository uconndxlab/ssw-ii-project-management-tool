<?php

namespace App\Support\Reports;

use Dom\HTMLDocument;
use Dom\HTMLElement;
use RuntimeException;

/**
 * Splits one rendered section at the preview's unit breaks.
 *
 * The breaks are unit indexes. This class does not measure; it rebuilds the
 * pages the browser paginator would have built for those indexes.
 */
class ReportPageSplitter
{
    /**
     * @param  list<int>  $breaks
     * @return list<string>
     */
    public function split(string $sectionHtml, array $breaks): array
    {
        $document = $this->document($sectionHtml);
        $body = $document->body;
        $flow = $body?->querySelector('[data-page-flow]');
        if (! $body instanceof HTMLElement || ! $flow instanceof HTMLElement) {
            return [$sectionHtml];
        }

        $top = $this->topLevel($flow);
        $preamble = [];
        $after = [];
        $seenTop = false;
        foreach ($this->elementChildren($body) as $child) {
            if ($child === $top) {
                $seenTop = true;

                continue;
            }
            if ($seenTop) {
                $after[] = $child;
            } else {
                $preamble[] = $child;
            }
        }

        $continued = $this->takeContinuedHtml($flow);
        $items = $this->collectItems($flow);
        $pageCount = count($breaks) + 1;
        $containers = [];
        for ($page = 0; $page < $pageCount; $page++) {
            $containers[] = $this->makeElement($document, 'div');
        }

        foreach ($preamble as $node) {
            $containers[0]->appendChild($node);
        }
        $containers[0]->appendChild($flow);
        for ($page = 1; $page < $pageCount; $page++) {
            $this->appendHtml($containers[$page], $document, $continued);
        }

        $lastPage = 0;
        foreach ($items as $item) {
            if ($item['type'] === 'tail') {
                $this->appendElements($this->host($lastPage, $flow, $containers[$lastPage]), $item['leads']);

                continue;
            }

            if ($item['type'] === 'unit') {
                $lastPage = $this->pageForUnit($item['index'], $breaks);
                $host = $this->host($lastPage, $flow, $containers[$lastPage]);
                $this->appendElements($host, $item['leads']);
                $host->appendChild($item['node']);

                continue;
            }

            if ($item['units'] === []) {
                $host = $this->host($lastPage, $flow, $containers[$lastPage]);
                $this->appendElements($host, $item['leads']);
                $host->appendChild($item['element']);

                continue;
            }

            $chunks = $this->chunks($item['units'], $breaks);
            foreach ($chunks as $chunkIndex => $chunk) {
                $lastPage = $chunk['page'];
                $host = $this->host($lastPage, $flow, $containers[$lastPage]);
                if ($chunkIndex === 0) {
                    $this->appendElements($host, $item['leads']);
                    $keep = [];
                    foreach ($chunk['units'] as $unit) {
                        $keep[spl_object_id($unit['node'])] = true;
                    }
                    foreach ($item['units'] as $unit) {
                        if (! isset($keep[spl_object_id($unit['node'])])) {
                            $unit['node']->remove();
                        }
                    }
                    $host->appendChild($item['element']);

                    continue;
                }

                $shell = $item['element']->cloneNode(false);
                if (! $shell instanceof HTMLElement) {
                    continue;
                }
                foreach ($item['repeats'] as $repeat) {
                    $shell->appendChild($repeat->cloneNode(true));
                }
                $first = $chunk['units'][0]['node'];
                if ($first->hasAttribute('data-continues')) {
                    $shell->appendChild($this->continuedRows($document, $first));
                }
                foreach ($chunk['units'] as $unit) {
                    $shell->appendChild($unit['node']);
                }
                $host->appendChild($shell);
            }
        }

        foreach ($after as $node) {
            $containers[$pageCount - 1]->appendChild($node);
        }

        if (($breaks[0] ?? null) === 0 && $flow->childElementCount === 0) {
            $flow->remove();
        }

        $pages = [];
        foreach ($containers as $index => $container) {
            if ($index > 0) {
                $this->keepOneHeading($container);
            }
            $this->fillCounts($container, $index + 1, $pageCount);
            $pages[] = $container->innerHTML;
        }

        return $pages;
    }

    public function unitCount(string $sectionHtml): int
    {
        $flow = $this->document($sectionHtml)->body?->querySelector('[data-page-flow]');
        if (! $flow instanceof HTMLElement) {
            return 0;
        }

        $this->takeContinuedHtml($flow);

        return array_sum(array_map(fn (array $item): int => match ($item['type']) {
            'unit' => 1,
            'set' => count($item['units']),
            'tail' => 0,
        }, $this->collectItems($flow)));
    }

    /**
     * Breaks the preview is allowed to post for one block: integers, strictly
     * increasing, and each one an index of a real unit. Null means reject them.
     *
     * @return list<int>|null
     */
    public function validateBreaks(mixed $breaks, int $unitCount): ?array
    {
        if (! is_array($breaks) || ! array_is_list($breaks)) {
            return null;
        }

        $validated = [];
        $previous = null;
        foreach ($breaks as $break) {
            if (! is_int($break) || $break < 0 || $break >= $unitCount) {
                return null;
            }
            if ($previous !== null && $break <= $previous) {
                return null;
            }
            $validated[] = $break;
            $previous = $break;
        }

        return $validated;
    }

    /**
     * @param  array<array-key, mixed>  $pageBreaks
     * @return array{new_page: bool, breaks: list<int>}
     */
    public function resolve(string $blockId, array $pageBreaks, int $unitCount, bool $sharePage): array
    {
        $fallback = [
            'new_page' => ! $sharePage,
            'breaks' => [],
        ];

        if (! array_key_exists($blockId, $pageBreaks) || ! is_array($pageBreaks[$blockId])) {
            return $fallback;
        }

        $entry = $pageBreaks[$blockId];
        $newPage = $entry['new_page'] ?? null;
        $breaks = $this->validateBreaks($entry['breaks'] ?? null, $unitCount);
        if (! is_bool($newPage) || $breaks === null) {
            return $fallback;
        }

        if ($newPage === false && ! $sharePage) {
            $newPage = true;
        }

        return [
            'new_page' => $newPage,
            'breaks' => $breaks,
        ];
    }

    private function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>');
    }

    private function topLevel(HTMLElement $flow): HTMLElement
    {
        $top = $flow;
        while ($top->parentElement instanceof HTMLElement && $top->parentElement->tagName !== 'BODY') {
            $top = $top->parentElement;
        }

        return $top;
    }

    private function takeContinuedHtml(HTMLElement $flow): string
    {
        $html = '';
        foreach ($this->elementChildren($flow) as $child) {
            if ($child->tagName !== 'TEMPLATE') {
                continue;
            }
            if ($html === '' && $child->hasAttribute('data-page-continued')) {
                $html = $child->innerHTML;
            }
            $child->remove();
        }

        return $html;
    }

    /**
     * @return list<array{type: 'unit', index: int, leads: list<HTMLElement>, node: HTMLElement}|array{type: 'set', leads: list<HTMLElement>, element: HTMLElement, repeats: list<HTMLElement>, units: list<array{index: int, node: HTMLElement}>}|array{type: 'tail', leads: list<HTMLElement>}>
     */
    private function collectItems(HTMLElement $flow): array
    {
        $items = [];
        $leads = [];
        $index = 0;

        foreach ($this->elementChildren($flow) as $child) {
            if ($child->hasAttribute('data-keep-with-next')) {
                $leads[] = $child;

                continue;
            }
            if ($child->hasAttribute('data-page-set')) {
                $repeats = [];
                $units = [];
                foreach ($this->elementChildren($child) as $part) {
                    if ($part->hasAttribute('data-page-repeat')) {
                        $repeats[] = $part;

                        continue;
                    }
                    $units[] = ['index' => $index, 'node' => $part];
                    $index++;
                }
                $items[] = [
                    'type' => 'set',
                    'leads' => $leads,
                    'element' => $child,
                    'repeats' => $repeats,
                    'units' => $units,
                ];
                $leads = [];

                continue;
            }

            $items[] = [
                'type' => 'unit',
                'index' => $index,
                'leads' => $leads,
                'node' => $child,
            ];
            $index++;
            $leads = [];
        }

        if ($leads !== []) {
            $items[] = ['type' => 'tail', 'leads' => $leads];
        }

        foreach ($items as $item) {
            foreach ($item['leads'] as $lead) {
                $lead->remove();
            }
            if ($item['type'] === 'unit') {
                $item['node']->remove();
            } elseif ($item['type'] === 'set') {
                $item['element']->remove();
            }
        }

        return $items;
    }

    /**
     * @param  list<array{index: int, node: HTMLElement}>  $units
     * @param  list<int>  $breaks
     * @return list<array{page: int, units: list<array{index: int, node: HTMLElement}>}>
     */
    private function chunks(array $units, array $breaks): array
    {
        $chunks = [];
        foreach ($units as $unit) {
            $page = $this->pageForUnit($unit['index'], $breaks);
            $last = array_key_last($chunks);
            if ($last === null || $chunks[$last]['page'] !== $page) {
                $chunks[] = ['page' => $page, 'units' => [$unit]];

                continue;
            }
            $chunks[$last]['units'][] = $unit;
        }

        return $chunks;
    }

    /**
     * @param  list<int>  $breaks
     */
    private function pageForUnit(int $index, array $breaks): int
    {
        $page = 0;
        foreach ($breaks as $break) {
            if ($index >= $break) {
                $page++;
            }
        }

        return $page;
    }

    private function host(int $page, HTMLElement $flow, HTMLElement $container): HTMLElement
    {
        return $page === 0 ? $flow : $container;
    }

    /**
     * @param  list<HTMLElement>  $elements
     */
    private function appendElements(HTMLElement $parent, array $elements): void
    {
        foreach ($elements as $element) {
            $parent->appendChild($element);
        }
    }

    private function appendHtml(HTMLElement $parent, HTMLDocument $document, string $html): void
    {
        if (trim($html) === '') {
            return;
        }

        $slot = $this->makeElement($document, 'div');
        $slot->innerHTML = $html;
        while ($slot->firstChild !== null) {
            $parent->appendChild($slot->firstChild);
        }
    }

    /**
     * Names the family, and the type when it was split, again on a page that opens partway through. The preview
     * measures the same rows, so keep this in step with continuedRows() in canvas.js.
     */
    private function continuedRows(HTMLDocument $document, HTMLElement $unit): HTMLElement
    {
        $body = $this->makeElement($document, 'tbody');
        foreach (['matrix-family' => 'data-continues', 'matrix-type matrix-open' => 'data-continues-type'] as $className => $attribute) {
            if (! $unit->hasAttribute($attribute)) {
                continue;
            }
            $note = $this->makeElement($document, 'span');
            $note->className = 'matrix-continued';
            $note->textContent = '(continued)';
            $cell = $this->makeElement($document, 'td');
            $cell->className = 'matrix-label';
            $cell->setAttribute('colspan', (string) $unit->querySelectorAll('tr:first-child > td')->length);
            $cell->append($unit->getAttribute($attribute).' ', $note);
            $row = $this->makeElement($document, 'tr');
            $row->className = $className;
            $row->appendChild($cell);
            $body->appendChild($row);
        }

        return $body;
    }

    /**
     * The continued heading is prepended, then removed when the original heading
     * travelled onto the same page with its first unit.
     */
    private function keepOneHeading(HTMLElement $container): void
    {
        $headings = [];
        foreach ($this->elementChildren($container) as $child) {
            if ($child->classList->contains('module-intro') && $child->querySelector('[data-page-count]') !== null) {
                $headings[] = $child;
            }
        }
        if (count($headings) > 1) {
            $headings[0]->remove();
        }
    }

    private function fillCounts(HTMLElement $container, int $number, int $total): void
    {
        foreach ($container->querySelectorAll('[data-page-count]') as $span) {
            if (! $span instanceof HTMLElement) {
                continue;
            }
            $span->textContent = $number.' of '.$total;
            if ($total > 1) {
                $span->classList->remove('is-pending');
            } else {
                $span->classList->add('is-pending');
            }
        }
    }

    private function makeElement(HTMLDocument $document, string $tag): HTMLElement
    {
        $element = $document->createElement($tag);
        if ($element instanceof HTMLElement) {
            return $element;
        }

        throw new RuntimeException('The HTML parser did not return an element.');
    }

    /**
     * @return list<HTMLElement>
     */
    private function elementChildren(HTMLElement $element): array
    {
        $children = [];
        $child = $element->firstElementChild;
        while ($child instanceof HTMLElement) {
            $children[] = $child;
            $next = $child->nextElementSibling;
            $child = $next instanceof HTMLElement ? $next : null;
        }

        return $children;
    }
}
