<?php

use App\Models\ReportRequest;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

it('repeats the heading and numbers every page of a long section, then drops surplus pages after an edit', function () {
    $items = array_map(fn (int $i) => "Milestone {$i}", range(1, 120));
    [$agreement, $report, $block] = builderReport(['strengths', bulletConfig($items, 'Progress')]);
    $page = openBuilder($agreement, $report)
        ->assertSeeIn('[data-report-canvas]', 'Progress (continued)')
        ->assertScript('document.querySelectorAll("[data-page-footer]").length >= 3');
    $footers = $page->script('Array.from(document.querySelectorAll("[data-page-footer] > span:last-child"), node => node.textContent)');
    $total = count($footers);

    expect($footers)->toBe(array_map(fn (int $number) => "Page {$number} of {$total}", range(1, $total)));
    $page->assertSeeIn('[data-page-total]', (string) $total)
        ->assertCount('[data-page-count]', $total)
        ->assertScript('Array.from(document.querySelectorAll("[data-page-count]")).slice(1).every(node => node.parentElement.textContent.includes("Progress (continued)"))');

    openSection($page, $block)
        ->click('[data-remove-group]')
        ->assertCount('[data-page-footer]', 1)
        ->assertSeeIn('[data-page-footer]', 'Page 1 of 1')
        ->assertSeeIn('[data-page-total]', '1')
        ->assertDontSeeIn('[data-report-canvas]', 'Progress (continued)');
});

it('sends the on-screen bullet boundaries to the PDF exporter', function () {
    Storage::fake();
    $items = array_map(fn (int $i) => "Visit {$i}", range(1, 120));
    [$agreement, $report, $block] = builderReport(['action_items', bulletConfig($items)]);
    $page = openBuilder($agreement, $report)
        ->assertScript('document.querySelectorAll("[data-page-footer]").length >= 3')
        ->click('[data-export-button]')
        ->assertEnabled('[data-export-submit]');
    $pages = $page->script(<<<'JS'
        Array.from(document.querySelectorAll('[data-report-canvas] article[data-open-block]'),
            sheet => Array.from(sheet.querySelectorAll('[data-page-set] li'), item => item.textContent.trim()))
        JS);
    $sent = null;
    Route::matched(function (RouteMatched $event) use (&$sent) {
        $sent = $event->request->input('page_breaks') ?? $sent;
    });
    $page->click('[data-export-submit]')->assertSeeIn('[data-builder-activity]', '1 export, last');
    $breaks = [];
    $offset = 0;
    foreach (array_slice($pages, 0, -1) as $itemsOnPage) {
        $offset += count($itemsOnPage);
        $breaks[] = $offset;
    }

    expect(array_merge(...$pages))->toBe($items)
        ->and(json_decode($sent, true, flags: JSON_THROW_ON_ERROR)[$block->id])->toMatchArray(['new_page' => true, 'breaks' => $breaks]);
    Storage::assertExists(ReportRequest::query()->sole()->file_path);
});

it('shares a portrait page until the second section turns landscape', function () {
    [$agreement, $report, $first, $second] = builderReport(
        ['strengths', bulletConfig(['One'])],
        ['action_items', bulletConfig(['Two'])],
    );
    $host = "[data-canvas-block=\"{$first->id}\"]";
    $other = "[data-canvas-block=\"{$second->id}\"]";

    openSection(openBuilder($agreement, $report), $second)
        ->assertCount('[data-page-footer]', 2)
        ->click('input[type="checkbox"][name="config[share_page]"]')
        ->assertCount('[data-page-footer]', 1)
        ->assertSeeIn("{$host} {$other}", 'Two')
        ->click('input[name="config[orientation]"][value="landscape"]')
        ->assertCount('[data-page-footer]', 2)
        ->assertDontSeeIn($host, 'Two')
        ->assertSeeIn($other, 'Two')
        ->assertScript("function() { const page = document.querySelector('{$other} article'); return page.offsetWidth > page.offsetHeight; }");
});

it('zooms the paper, fits it again and restores the current page after invalid input', function () {
    [$agreement, $report] = builderReport(['strengths', bulletConfig(['One'])], ['action_items', bulletConfig(['Two'])]);
    $page = openBuilder($agreement, $report)->assertSeeIn('[data-page-total]', '2');
    $width = 'document.querySelector("article[data-open-block]").getBoundingClientRect().width';
    $fit = $page->script($width);

    $page->click('[data-zoom-label]')
        ->click('[data-zoom-level="100"]')
        ->click('[data-zoom-in]')
        ->assertSeeIn('[data-zoom-label]', '125%');
    $enlarged = $page->script($width);

    $page->click('[data-zoom-out]')
        ->assertSeeIn('[data-zoom-label]', '100%')
        ->assertScript("{$width} < {$enlarged}")
        ->assertNotPresent('.tooltip')
        ->click('[data-zoom-label]')
        ->click('[data-zoom-level="fit"]')
        ->assertAttribute('[data-zoom-level="fit"]', 'aria-checked', 'true')
        ->assertScript("Math.abs({$width} - {$fit}) / {$fit} < 0.01")
        ->fill('[data-page-input]', '2')
        ->keys('[data-page-input]', 'Enter')
        ->assertScript('document.querySelectorAll("article[data-open-block]")[0].getBoundingClientRect().bottom < innerHeight / 2')
        ->fill('[data-page-input]', 'oops')
        ->keys('[data-page-input]', 'Enter')
        ->assertValue('[data-page-input]', '2');
});

it('edits a section in the phone drawer and returns to the updated page', function () {
    [$agreement, $report, $block] = builderReport(['strengths', bulletConfig(['Old text'])]);
    $page = openBuilder($agreement, $report)->resize(390, 844)->assertMissing('[data-zoom-label]');

    openSection($page, $block)
        ->type('[data-inline-string-input]', 'Updated on mobile')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved')
        ->click('#report-block-drawer button[data-form-drawer-close]')
        ->assertMissing('#report-block-drawer')
        ->assertSeeIn('[data-report-canvas]', 'Updated on mobile');

    expect($block->fresh()->config['groups'][0]['items'])->toBe(['Updated on mobile']);
});
