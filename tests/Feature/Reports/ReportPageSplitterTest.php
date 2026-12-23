<?php

use App\Support\Reports\ReportPageSplitter;

it('splits a block at the preview breaks and repeats the table header', function () {
    $splitter = app(ReportPageSplitter::class);
    $html = flowedSection();

    expect($splitter->unitCount($html))->toBe(3);

    $pages = $splitter->split($html, [2]);

    expect($pages)->toHaveCount(2);
    expect($pages[0])->toContain('Banner')
        ->toContain('>Contacts <')
        ->toContain('id="intro"')
        ->toContain('Ada')
        ->toContain('Bea')
        ->toContain('1 of 2')
        ->not->toContain('Cy')
        ->not->toContain('(continued)')
        ->not->toContain('is-pending')
        ->not->toContain('<template')
        ->not->toContain('report-shared-section');
    expect($pages[1])->toContain('Contacts (continued)')
        ->toContain('<thead')
        ->toContain('<colgroup')
        ->toContain('Cy')
        ->toContain('2 of 2')
        ->not->toContain('Ada')
        ->not->toContain('id="intro"')
        ->not->toContain('is-pending')
        ->not->toContain('<template');
});

it('repeats the group name only when a page opens partway through the group', function () {
    $html = <<<'HTML'
    <div class="report-flow" data-page-flow>
        <table data-page-set>
            <thead data-page-repeat><tr><th>Name</th><th>Total</th></tr></thead>
            <tbody><tr><td>R&amp;D</td><td>3</td></tr></tbody>
            <tbody data-continues="R&amp;D"><tr><td>Call</td><td>1</td></tr><tr><td>Plan</td><td>1</td></tr></tbody>
            <tbody data-continues="R&amp;D"><tr><td>Visit</td><td>2</td></tr></tbody>
            <tbody><tr><td>Training</td><td>0</td></tr></tbody>
        </table>
    </div>
    HTML;
    $row = '<tbody><tr class="matrix-family"><td class="matrix-label" colspan="2">R&amp;D <span class="matrix-continued">(continued)</span></td></tr></tbody><tbody data-continues="R&amp;D"><tr><td>Call</td>';

    [$first, $second, $third] = app(ReportPageSplitter::class)->split($html, [1, 3]);

    expect($first)->not->toContain('(continued)');
    expect($second)->toContain('</thead>'.$row);
    expect(substr_count($second, '(continued)'))->toBe(1);
    expect($third)->toContain('Training')->not->toContain('(continued)');
});

it('repeats the family and the type on their own rows when a page opens partway through a type', function () {
    $html = <<<'HTML'
    <div class="report-flow" data-page-flow>
        <table data-page-set>
            <tbody><tr><td>Coaching</td></tr></tbody>
            <tbody data-keep-with-previous data-continues="Coaching"><tr><td>Call</td></tr></tbody>
            <tbody data-keep-with-previous data-continues="Coaching" data-continues-type="Call"><tr><td>Planning</td></tr></tbody>
            <tbody data-keep-with-previous data-continues="Coaching" data-continues-type="Call"><tr><td>Debrief</td></tr></tbody>
        </table>
    </div>
    HTML;

    $pages = app(ReportPageSplitter::class)->split($html, [3]);

    expect($pages[0])->toContain('Planning')->not->toContain('(continued)');
    expect($pages[1])->toContain(
        '<tr class="matrix-family"><td class="matrix-label" colspan="1">Coaching <span class="matrix-continued">(continued)</span></td></tr>'
        .'<tr class="matrix-type matrix-open"><td class="matrix-label" colspan="1">Call <span class="matrix-continued">(continued)</span></td></tr>'
        .'</tbody><tbody data-keep-with-previous="" data-continues="Coaching" data-continues-type="Call"><tr><td>Debrief',
    );
});

it('keeps a lead element with the unit that follows it', function () {
    $html = <<<'HTML'
    <div class="report-flow" data-page-flow>
        <p id="unit-0">Zero</p>
        <p id="lead" data-keep-with-next>Lead</p>
        <p id="unit-1">One</p>
        <template data-page-continued><div class="module-intro"><h2>More (continued) <span class="section-page-count is-pending" data-page-count>00 of 00</span></h2></div></template>
    </div>
    HTML;

    $pages = app(ReportPageSplitter::class)->split($html, [1]);

    expect($pages)->toHaveCount(2);
    expect($pages[0])->toContain('Zero')->not->toContain('id="lead"')->not->toContain('One');
    expect($pages[1])->toContain('id="lead"')->toContain('One')->toContain('(continued)')->not->toContain('Zero');
});

it('gives break 0 a banner-only first page and keeps the original heading on the next', function () {
    $pages = app(ReportPageSplitter::class)->split(flowedSection(), [0]);

    expect($pages)->toHaveCount(2);
    expect($pages[0])->toContain('Banner')
        ->not->toContain('Contacts')
        ->not->toContain('Ada')
        ->not->toContain('report-flow');
    expect($pages[1])->toContain('>Contacts <')
        ->toContain('Ada')
        ->toContain('Cy')
        ->toContain('2 of 2')
        ->not->toContain('(continued)');
});

it('leaves the page count hidden when the block is a single page', function () {
    $pages = app(ReportPageSplitter::class)->split(flowedSection(), []);

    expect($pages)->toHaveCount(1);
    expect($pages[0])->toContain('1 of 1')
        ->toContain('is-pending')
        ->toContain('Ada')
        ->toContain('Cy')
        ->not->toContain('<template')
        ->not->toContain('(continued)');
});

it('leaves a section without a flow unchanged', function () {
    $html = '<section class="cover"><h1>Title</h1></section>';

    expect(app(ReportPageSplitter::class)->split($html, []))->toBe([$html]);
    expect(app(ReportPageSplitter::class)->unitCount($html))->toBe(0);
});

it('rejects breaks that are not a strictly increasing list of unit indexes', function () {
    $splitter = app(ReportPageSplitter::class);

    expect($splitter->validateBreaks([0, 2], 4))->toBe([0, 2]);
    expect($splitter->validateBreaks(['1', 2], 4))->toBeNull();
    expect($splitter->validateBreaks([2, 1], 4))->toBeNull();
    expect($splitter->validateBreaks([4], 4))->toBeNull();
    expect($splitter->validateBreaks([-1], 4))->toBeNull();
    expect($splitter->validateBreaks([1, 1], 4))->toBeNull();

    expect($splitter->resolve('block', ['block' => ['new_page' => false, 'breaks' => [9]]], 3, true))->toBe([
        'new_page' => false,
        'breaks' => [],
    ]);
    expect($splitter->resolve('block', ['block' => ['new_page' => false, 'breaks' => [1]]], 3, false))->toBe([
        'new_page' => true,
        'breaks' => [1],
    ]);
    expect($splitter->resolve('missing', [], 3, true))->toBe([
        'new_page' => false,
        'breaks' => [],
    ]);
});

function flowedSection(): string
{
    return <<<'HTML'
    <header class="report-banner"><h1>Banner</h1></header>
    <div class="report-shared-section">
        <div class="report-flow" data-page-flow>
            <div class="module-intro" data-keep-with-next>
                <h2 class="section-header">Contacts <span class="section-page-count is-pending" data-page-count>00 of 00</span></h2>
            </div>
            <p id="intro" data-keep-with-next>Intro</p>
            <table class="report-table" data-page-set>
                <colgroup data-page-repeat><col></colgroup>
                <thead data-page-repeat><tr><th>Name</th></tr></thead>
                <tbody id="row-0"><tr><td>Ada</td></tr></tbody>
                <tbody id="row-1"><tr><td>Bea</td></tr></tbody>
                <tbody id="row-2"><tr><td>Cy</td></tr></tbody>
            </table>
            <template data-page-continued>
                <div class="module-intro">
                    <h2 class="section-header">Contacts (continued) <span class="section-page-count is-pending" data-page-count>00 of 00</span></h2>
                </div>
            </template>
        </div>
    </div>
    HTML;
}
