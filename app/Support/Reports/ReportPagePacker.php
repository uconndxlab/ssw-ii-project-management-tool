<?php

namespace App\Support\Reports;

/**
 * Page geometry and width helpers shared by the PDF and the builder preview.
 */
class ReportPagePacker
{
    public const PAGE_WIDTH_MM = 215.9;

    public const LANDSCAPE_PAGE_WIDTH_MM = 279.4;

    public const TOP_MARGIN_MM = 14.0;

    public const BOTTOM_MARGIN_MM = 18.0;

    /** Letter height minus the 14mm top and 18mm bottom margins. */
    public const PRINTABLE_HEIGHT_MM = 247.4;

    /** Letter width minus the 14mm side margins. */
    public const CONTENT_WIDTH_MM = self::PAGE_WIDTH_MM - 2 * 14.0;

    /** Landscape letter height minus the 14mm top and 18mm bottom margins. */
    public const LANDSCAPE_PRINTABLE_HEIGHT_MM = self::PAGE_WIDTH_MM - self::TOP_MARGIN_MM - self::BOTTOM_MARGIN_MM;

    /** Landscape letter width minus the 14mm side margins. */
    public const LANDSCAPE_CONTENT_WIDTH_MM = 251.4;

    /**
     * Left/right padding in px of each print table's cells, by table class. shared-styles prints these, and cellWidth() subtracts them.
     *
     * @var array<string, int>
     */
    public const CELL_PADDING_X = [
        'matrix' => 6,
        'report-table' => 8,
        'provider-matrix' => 3,
        'cert-matrix' => 4,
        'detail-card' => 8,
    ];

    private const MM_PER_PT = 0.352778;

    private const MM_PER_PX = 0.264583;

    /** A little wider than DejaVu Sans so wrapped lines are over-counted. */
    private const CHAR_EM = 0.5;

    /**
     * @return array{
     *     portrait: array{widthMm: float, printableMm: float},
     *     landscape: array{widthMm: float, printableMm: float},
     *     topMm: float,
     *     marginsMm: float
     * }
     */
    public static function geometry(): array
    {
        return [
            'portrait' => ['widthMm' => self::PAGE_WIDTH_MM, 'printableMm' => self::PRINTABLE_HEIGHT_MM],
            'landscape' => ['widthMm' => self::LANDSCAPE_PAGE_WIDTH_MM, 'printableMm' => self::LANDSCAPE_PRINTABLE_HEIGHT_MM],
            'topMm' => self::TOP_MARGIN_MM,
            'marginsMm' => self::TOP_MARGIN_MM + self::BOTTOM_MARGIN_MM,
        ];
    }

    public static function contentWidth(bool $landscape = false): float
    {
        return $landscape ? self::LANDSCAPE_CONTENT_WIDTH_MM : self::CONTENT_WIDTH_MM;
    }

    public static function printableHeight(bool $landscape = false): float
    {
        return $landscape ? self::LANDSCAPE_PRINTABLE_HEIGHT_MM : self::PRINTABLE_HEIGHT_MM;
    }

    public static function px(float $pixels): float
    {
        return $pixels * self::MM_PER_PX;
    }

    /**
     * A cell's CSS width in millimetres for a column that is $outerMm wide including its horizontal padding.
     * mPDF reads cell widths without padding (the preview matches with content-box cells); widths plus padding that overrun the table make mPDF drop every width.
     */
    public static function cellWidth(float $outerMm, string $tableClass): string
    {
        return number_format($outerMm - self::px(2 * self::CELL_PADDING_X[$tableClass]), 2, '.', '');
    }

    /**
     * Estimated one-line width of the text, a little wider than the PDF font.
     */
    public static function textWidth(string $text, float $fontPt): float
    {
        return mb_strlen(trim($text)) * $fontPt * self::MM_PER_PT * self::CHAR_EM;
    }
}
