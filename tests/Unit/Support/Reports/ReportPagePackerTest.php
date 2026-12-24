<?php

use App\Support\Reports\ReportPagePacker;

test('page packer reports letter geometry and content width', function () {
    expect(ReportPagePacker::geometry())->toBe([
        'portrait' => ['widthMm' => ReportPagePacker::PAGE_WIDTH_MM, 'printableMm' => ReportPagePacker::PRINTABLE_HEIGHT_MM],
        'landscape' => ['widthMm' => ReportPagePacker::LANDSCAPE_PAGE_WIDTH_MM, 'printableMm' => ReportPagePacker::LANDSCAPE_PRINTABLE_HEIGHT_MM],
        'topMm' => ReportPagePacker::TOP_MARGIN_MM,
        'marginsMm' => ReportPagePacker::TOP_MARGIN_MM + ReportPagePacker::BOTTOM_MARGIN_MM,
    ]);

    expect(ReportPagePacker::contentWidth())->toBe(187.9)
        ->and(ReportPagePacker::contentWidth(true))->toBe(251.4)
        ->and(ReportPagePacker::printableHeight())->toBe(247.4)
        ->and(ReportPagePacker::printableHeight(true))->toBe(183.9);
});

test('page packer converts pixels and estimates text width from the font size', function () {
    expect(ReportPagePacker::px(16))->toBeGreaterThan(0.0);
    expect(ReportPagePacker::textWidth('May 12, 2026', 10))->toBeGreaterThan(0.0)
        ->toBeLessThan(ReportPagePacker::textWidth('May 12, 2026', 12))
        ->toBeLessThan(ReportPagePacker::contentWidth());
});
