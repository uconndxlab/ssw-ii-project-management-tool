<?php

namespace App\Support\Reports;

/**
 * Packs estimated block heights into pages shared by the PDF and the builder preview.
 *
 * Budgets are content height in millimetres and already exclude the repeated heading.
 * The first page uses the shorter budget. A unit taller than the full page budget
 * takes a page by itself and is not split. An empty page still accepts its first
 * unit, so the packer never emits a blank page.
 */
class ReportPagePacker
{
    /** Letter height minus the 14mm top and 18mm bottom margins. */
    public const PRINTABLE_HEIGHT_MM = 247.4;

    /** Letter width minus the 14mm side margins. */
    public const CONTENT_WIDTH_MM = 187.9;

    /** Landscape letter height minus the 14mm top and 18mm bottom margins. */
    public const LANDSCAPE_PRINTABLE_HEIGHT_MM = 183.9;

    /** Landscape letter width minus the 14mm side margins. */
    public const LANDSCAPE_CONTENT_WIDTH_MM = 251.4;

    /** Row and heading estimates already run a few millimetres high, so a small slack still leaves about 12mm spare on a real page. */
    public const FIRST_SLACK_MM = 4.0;

    public const LATER_SLACK_MM = 4.0;

    /** The PDF report banner (kicker, title, period) above a first section that is not a title page; measured about 27mm. */
    public const BANNER_MM = 30.0;

    private const MM_PER_PT = 0.352778;

    private const MM_PER_PX = 0.264583;

    /** A little wider than DejaVu Sans so wrapped lines are over-counted. */
    private const CHAR_EM = 0.5;

    private const LINE_EM = 1.5;

    /** Summed character widths drift by float rounding; text that exactly fits must not count as wrapped. */
    private const FIT_TOLERANCE_MM = 0.001;

    /**
     * @param  list<float|int>  $heights
     * @return list<list<int>>
     */
    public static function pack(array $heights, float $firstPageBudget, float $pageBudget): array
    {
        if ($heights === []) {
            return [];
        }

        $pageBudget = max(0.0, $pageBudget);
        $budget = max(0.0, $firstPageBudget);
        $pages = [];
        $current = [];
        $used = 0.0;
        $index = 0;

        foreach ($heights as $height) {
            $height = max(0.0, (float) $height);

            if ($pageBudget <= 0.0 || $height > $pageBudget) {
                if ($current !== []) {
                    $pages[] = $current;
                    $current = [];
                    $used = 0.0;
                }

                $pages[] = [$index];
                $budget = $pageBudget;
                $used = 0.0;
                $index++;

                continue;
            }

            if ($current !== [] && ($used + $height) > $budget) {
                $pages[] = $current;
                $current = [];
                $used = 0.0;
                $budget = $pageBudget;
            }

            $current[] = $index;
            $used += $height;
            $index++;
        }

        if ($current !== []) {
            $pages[] = $current;
        }

        return $pages;
    }

    /**
     * @template T
     *
     * @param  list<T>  $units
     * @param  list<float|int>  $heights
     * @return list<list<T>>
     */
    public static function chunk(array $units, array $heights, float $firstPageBudget, float $pageBudget): array
    {
        $pages = [];

        foreach (self::pack($heights, $firstPageBudget, $pageBudget) as $indexes) {
            $page = [];
            foreach ($indexes as $index) {
                $page[] = $units[$index];
            }
            $pages[] = $page;
        }

        return $pages;
    }

    public static function contentWidth(bool $landscape = false): float
    {
        return $landscape ? self::LANDSCAPE_CONTENT_WIDTH_MM : self::CONTENT_WIDTH_MM;
    }

    public static function printableHeight(bool $landscape = false): float
    {
        return $landscape ? self::LANDSCAPE_PRINTABLE_HEIGHT_MM : self::PRINTABLE_HEIGHT_MM;
    }

    /**
     * @return array{0: float, 1: float}
     */
    public static function contentBudgets(float $chromeMm, bool $leadsWithBanner = false, bool $landscape = false): array
    {
        $banner = $leadsWithBanner ? self::BANNER_MM : 0.0;
        $height = self::printableHeight($landscape);

        return [
            max(20.0, $height - $chromeMm - self::FIRST_SLACK_MM - $banner),
            max(20.0, $height - $chromeMm - self::LATER_SLACK_MM),
        ];
    }

    public static function px(float $pixels): float
    {
        return $pixels * self::MM_PER_PX;
    }

    public static function textLines(string $text, float $widthMm, float $fontPt): int
    {
        $text = trim($text);
        if ($text === '') {
            return 1;
        }

        $paragraphs = preg_split("/\R/u", $text) ?: [$text];
        $lines = 0;
        foreach ($paragraphs as $paragraph) {
            $lines += self::wrapLines(trim($paragraph), $widthMm, $fontPt);
        }

        return max(1, $lines);
    }

    public static function linesHeight(int $lines, float $fontPt, float $paddingMm, float $lineEm = self::LINE_EM): float
    {
        return (max(1, $lines) * $fontPt * self::MM_PER_PT * $lineEm) + $paddingMm;
    }

    /**
     * Estimated one-line width of the text, a little wider than the PDF font.
     */
    public static function textWidth(string $text, float $fontPt): float
    {
        return mb_strlen(trim($text)) * $fontPt * self::MM_PER_PT * self::CHAR_EM;
    }

    /**
     * Height of the shared section heading, using the longer continued form.
     */
    public static function headingHeight(string $heading, bool $landscape = false): float
    {
        $text = trim($heading) === '' ? 'Section' : trim($heading);
        $lines = self::textLines($text.' (continued) 0 of 00', self::contentWidth($landscape) - self::px(4), 15);

        return self::linesHeight($lines, 15, self::px(29)) + 2.0;
    }

    private static function wrapLines(string $text, float $widthMm, float $fontPt): int
    {
        if ($text === '') {
            return 1;
        }

        $charMm = max(0.1, $fontPt * self::MM_PER_PT * self::CHAR_EM);
        if ($widthMm < $charMm) {
            return max(1, mb_strlen($text));
        }

        $words = preg_split('/\s+/u', $text) ?: [$text];
        $lines = 1;
        $used = 0.0;

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }

            $wordWidth = mb_strlen($word) * $charMm;
            if ($wordWidth > $widthMm + self::FIT_TOLERANCE_MM) {
                if ($used > 0) {
                    $lines++;
                }

                $lines += (int) ceil($wordWidth / $widthMm) - 1;
                $used = fmod($wordWidth, $widthMm);

                continue;
            }

            $gap = $used > 0 ? $charMm : 0.0;
            if ($used + $gap + $wordWidth > $widthMm + self::FIT_TOLERANCE_MM) {
                $lines++;
                $used = $wordWidth;

                continue;
            }

            $used += $gap + $wordWidth;
        }

        return max(1, $lines);
    }
}
