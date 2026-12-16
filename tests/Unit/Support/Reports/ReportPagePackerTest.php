<?php

use App\Support\Reports\ReportPagePacker;

test('page packer returns no pages for an empty list', function () {
    expect(ReportPagePacker::pack([], 10, 20))->toBe([]);
});

test('page packer fills the shorter first page and then uses the full page', function () {
    expect(ReportPagePacker::pack([6, 6, 6], 10, 20))->toBe([[0], [1, 2]]);
});

test('page packer keeps units together while they fit on the page', function () {
    expect(ReportPagePacker::pack([4, 4, 4, 8], 10, 20))->toBe([[0, 1], [2, 3]]);
});

test('page packer gives a unit taller than a page its own page', function () {
    expect(ReportPagePacker::pack([5, 30, 5, 5], 10, 20))->toBe([[0], [1], [2, 3]]);
});

test('page packer places one oversized-for-the-first-page unit instead of a blank page', function () {
    expect(ReportPagePacker::pack([12, 4], 10, 20))->toBe([[0], [1]]);
});

test('page packer counts wrapped lines from the column width', function () {
    expect(ReportPagePacker::textLines('May 12, 2026', 40, 10))->toBe(1);
    expect(ReportPagePacker::textLines(str_repeat('A', 400), 30, 10))->toBeGreaterThan(1);
    expect(ReportPagePacker::textLines("First line\nSecond line", 80, 10))->toBe(2);
});

test('page packer keeps text on one line at exactly its own width', function () {
    $text = 'Coaching (Harbor Program)';

    expect(ReportPagePacker::textLines($text, ReportPagePacker::textWidth($text, 10), 10))->toBe(1);
});

test('page packer leaves room for the report banner on the first page only', function () {
    [$first, $later] = ReportPagePacker::contentBudgets(20.0);
    [$bannerFirst, $bannerLater] = ReportPagePacker::contentBudgets(20.0, true);

    expect($bannerFirst)->toBe($first - ReportPagePacker::BANNER_MM)
        ->and($bannerLater)->toBe($later);
});

test('page packer sizes a landscape page and leaves the portrait page unchanged', function () {
    [$portraitFirst, $portraitLater] = ReportPagePacker::contentBudgets(20.0);
    [$landscapeFirst, $landscapeLater] = ReportPagePacker::contentBudgets(20.0, false, true);

    expect(ReportPagePacker::contentWidth())->toBe(187.9)
        ->and(ReportPagePacker::contentWidth(true))->toBe(251.4)
        ->and(ReportPagePacker::printableHeight())->toBe(247.4)
        ->and(ReportPagePacker::printableHeight(true))->toBe(183.9);
    expect($portraitFirst)->toBe(247.4 - 20.0 - ReportPagePacker::FIRST_SLACK_MM)
        ->and($portraitLater)->toBe(247.4 - 20.0 - ReportPagePacker::LATER_SLACK_MM);
    expect($landscapeFirst)->toBe(183.9 - 20.0 - ReportPagePacker::FIRST_SLACK_MM)
        ->and($landscapeLater)->toBe(183.9 - 20.0 - ReportPagePacker::LATER_SLACK_MM);
});
