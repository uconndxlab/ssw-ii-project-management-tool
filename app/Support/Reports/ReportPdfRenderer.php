<?php

namespace App\Support\Reports;

use App\Models\Report;
use App\Models\ReportBlock;
use App\Support\Reports\Contracts\ReportModule;
use Illuminate\Support\Facades\File;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use RuntimeException;

/**
 * @phpstan-type ResolvedBlock array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string, issues: list<ReportIssue>, ignored: list<ReportIssue>}
 */
class ReportPdfRenderer
{
    public function __construct(
        private ReportModuleRegistry $modules,
        private ReportPageSplitter $pages,
    ) {}

    /**
     * @param  array<string, ResolvedBlock>  $known  Sections already resolved with the same config and settings, by id.
     * @return list<ResolvedBlock>
     */
    public function resolveBlocks(Report $report, bool $isPdf = false, array $known = []): array
    {
        $context = ReportContext::fromReport($report, $isPdf);
        $resolved = [];

        foreach ($report->blocks as $block) {
            $entry = $known[$block->id] ?? $this->resolveBlockEntry($block, $context);
            if ($entry === null) {
                continue;
            }

            $previous = $resolved === [] ? null : $resolved[array_key_last($resolved)];
            $entry['share_page'] = $this->effectiveSharePage($entry, $previous);
            $resolved[] = $entry;
        }

        return $resolved;
    }

    /**
     * @return ResolvedBlock|null
     */
    public function resolveBlock(Report $report, ReportBlock $block, bool $isPdf = false): ?array
    {
        $context = ReportContext::fromReport($report, $isPdf);

        return $this->resolveBlockEntry($block, $context);
    }

    /**
     * The body HTML mPDF writes for this report, page by page, joined.
     *
     * @param  array<array-key, mixed>  $pageBreaks
     */
    public function renderHtml(Report $report, array $pageBreaks = []): string
    {
        return implode('', array_column($this->pages($report, $pageBreaks), 'html'));
    }

    /**
     * @param  array<array-key, mixed>  $pageBreaks
     * @param  list<ResolvedBlock>|null  $blocks  Sections already resolved for the PDF, so they aren't worked out twice.
     */
    public function renderPdfBinary(Report $report, array $pageBreaks = [], ?array $blocks = null): string
    {
        $tempDir = storage_path('framework/cache/mpdf');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'format' => 'Letter',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 18,
            'margin_footer' => 7,
            'tempDir' => $tempDir,
        ]);

        $footer = '<table style="width:100%;font-family:sans-serif;font-size:8pt;color:#5D6675;border-top:0.5pt solid #D4DBE3;padding-top:4pt;">'
            .'<tr><td style="text-align:left;">'.e($report->title ?: 'Agreement report').'</td>'
            .'<td style="text-align:right;">Page {PAGENO} of {nbpg}</td></tr></table>';

        $css = 'body { margin: 0; padding: 0; color: #000E2F; background: #ffffff; font-family: sans-serif; font-size: 11pt; line-height: 1.4; }'
            ."\n".view('reports.pdf.shared-styles')->render();
        $mpdf->WriteHTML($css, HTMLParserMode::HEADER_CSS);

        foreach ($this->pages($report, $pageBreaks, $blocks) as $page) {
            if ($page['new_sheet']) {
                $mpdf->AddPage($page['orientation']);
                // A later AddPage() with no orientation falls back to this default.
                $mpdf->DefOrientation = $page['orientation'];
                $mpdf->SetHTMLFooter($page['footer'] ? $footer : '');
            }
            $mpdf->WriteHTML($page['html'], HTMLParserMode::HTML_BODY);
        }

        $binary = $mpdf->OutputBinaryData();

        if (! is_string($binary) || ! str_starts_with($binary, '%PDF')) {
            throw new RuntimeException('mPDF did not return a PDF.');
        }

        return $binary;
    }

    /**
     * @param  array<array-key, mixed>  $pageBreaks
     * @param  list<ResolvedBlock>|null  $blocks
     * @return list<array{html: string, new_sheet: bool, orientation: string, footer: bool}>
     */
    private function pages(Report $report, array $pageBreaks, ?array $blocks = null): array
    {
        $blocks ??= $this->resolveBlocks($report, true);
        $pages = [];
        foreach ($blocks === [] ? [null] : $blocks as $index => $block) {
            array_push($pages, ...$this->blockPages($report, $block, $index === 0, $pageBreaks));
        }

        return $pages;
    }

    /**
     * @param  ResolvedBlock|null  $block
     * @param  array<array-key, mixed>  $pageBreaks
     * @return list<array{html: string, new_sheet: bool, orientation: string, footer: bool}>
     */
    private function blockPages(Report $report, ?array $block, bool $isFirst, array $pageBreaks): array
    {
        $sectionHtml = view('reports.pdf.section', [
            'block' => $block,
            'report' => $report,
            'isFirst' => $isFirst,
        ])->render();
        $sharePage = is_array($block) && $block['share_page'] === true;
        $resolved = $this->pages->resolve(
            is_array($block) ? $block['id'] : '',
            $pageBreaks,
            $this->pages->unitCount($sectionHtml),
            $sharePage,
        );
        $parts = $this->pages->split($sectionHtml, $resolved['breaks']);
        $orientation = is_array($block) && $block['orientation'] === 'landscape' ? 'L' : 'P';
        $footer = ! (is_array($block) && $block['type'] === 'title_page');
        $pages = [];

        foreach ($parts as $pageIndex => $html) {
            $newSheet = $pageIndex > 0 || $isFirst || $resolved['new_page'];
            if (! $newSheet) {
                $html = '<div class="report-shared-section">'.$html.'</div>';
            }
            $pages[] = [
                'html' => $html,
                'new_sheet' => $newSheet,
                'orientation' => $orientation,
                'footer' => $footer,
            ];
        }

        return $pages;
    }

    /**
     * @return ResolvedBlock|null
     */
    private function resolveBlockEntry(ReportBlock $block, ReportContext $context): ?array
    {
        if (! $this->modules->has($block->type)) {
            return null;
        }

        $module = $this->modules->get($block->type);
        $layout = ReportPageLayout::sanitize($module, $block->config);
        $context = $context->withOrientation($layout['orientation'] ?? ReportPageLayout::PORTRAIT);
        $config = $module->sanitizeConfig($block->config, $context);
        $data = $module->resolveData($config, $context);
        $subtitle = isset($data['heading']) && is_string($data['heading']) && $data['heading'] !== ''
            ? $data['heading']
            : $module->outlineSubtitle($config, $context);
        [$ignored, $issues] = collect($module->issues($block->config, $config, $data, $context))
            ->partition(fn (ReportIssue $issue): bool => ! $issue->stops && in_array($issue->key($block->id), $context->report->ignored_warnings ?? [], true));

        return [
            'id' => $block->id,
            'type' => $block->type,
            'module' => $module,
            'config' => $config,
            'data' => $data,
            'layout' => $layout,
            'orientation' => $layout['orientation'] ?? ReportPageLayout::PORTRAIT,
            'share_page' => false,
            'subtitle' => $subtitle,
            'issues' => array_values($issues->all()),
            'ignored' => array_values($ignored->all()),
        ];
    }

    /**
     * @param  array{layout: array{orientation?: string, share_page?: bool}, orientation: string, issues: list<ReportIssue>}  $entry
     * @param  array{type: string, orientation: string, issues: list<ReportIssue>}|null  $previous
     */
    private function effectiveSharePage(array $entry, ?array $previous): bool
    {
        if ($previous === null || ($entry['layout']['share_page'] ?? false) !== true) {
            return false;
        }

        // A section with no page can't share one.
        if (array_any([...$entry['issues'], ...$previous['issues']], fn (ReportIssue $issue): bool => $issue->replacesPage)) {
            return false;
        }

        if ($previous['type'] === 'title_page') {
            return false;
        }

        return $entry['orientation'] === $previous['orientation'];
    }
}
