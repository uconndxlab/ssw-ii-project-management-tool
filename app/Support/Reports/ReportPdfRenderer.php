<?php

namespace App\Support\Reports;

use App\Models\Report;
use App\Models\ReportBlock;
use App\Support\Reports\Contracts\ReportModule;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use RuntimeException;
use Spatie\LaravelPdf\Facades\Pdf;

class ReportPdfRenderer
{
    public function __construct(private ReportModuleRegistry $modules) {}

    /**
     * @return list<array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string}>
     */
    public function resolveBlocks(Report $report, bool $isPdf = false): array
    {
        $context = ReportContext::fromReport($report, $isPdf);
        $resolved = [];

        foreach ($report->blocks as $index => $block) {
            $entry = $this->resolveBlockEntry($block, $context, $index === 0);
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
     * @return array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string}|null
     */
    public function resolveBlock(Report $report, ReportBlock $block, bool $isPdf = false): ?array
    {
        $context = ReportContext::fromReport($report, $isPdf);

        return $this->resolveBlockEntry($block, $context, $block->is($report->blocks->first()));
    }

    public function renderHtml(Report $report, bool $isPdf = true): string
    {
        return view('reports.pdf.document', [
            'report' => $report,
            'blocks' => $this->resolveBlocks($report, $isPdf),
        ])->render();
    }

    public function renderPdfBinary(Report $report): string
    {
        $driver = (string) config('reports.pdf_driver', 'mpdf');

        return match ($driver) {
            'mpdf' => $this->renderWithMpdf($report),
            'gotenberg' => $this->renderWithGotenberg($report),
            'cloudflare' => $this->renderWithCloudflare($report),
            default => throw new InvalidArgumentException("Unsupported PDF driver [{$driver}]."),
        };
    }

    private function renderWithMpdf(Report $report): string
    {
        $tempDir = storage_path('framework/cache/mpdf');
        File::ensureDirectoryExists($tempDir);

        $blocks = $this->resolveBlocks($report, true);
        $mpdf = new Mpdf([
            'format' => 'Letter',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 18,
            'margin_footer' => 7,
            'tempDir' => $tempDir,
        ]);

        $footer = '<table style="width:100%;font-family:sans-serif;font-size:8pt;color:#4E4C59;border-top:0.5pt solid #D4DBE3;padding-top:4pt;">'
            .'<tr><td style="text-align:left;">'.e($report->title ?: 'Agreement report').'</td>'
            .'<td style="text-align:right;">Page {PAGENO} of {nbpg}</td></tr></table>';

        $css = 'body { margin: 0; padding: 0; color: #000E2F; background: #ffffff; font-family: sans-serif; font-size: 11pt; line-height: 1.4; }'
            ."\n".view('reports.pdf.shared-styles')->render();
        $mpdf->WriteHTML($css, HTMLParserMode::HEADER_CSS);

        $pages = $blocks === [] ? [null] : $blocks;
        foreach ($pages as $index => $block) {
            $sharesPage = is_array($block) && $block['share_page'] === true;
            if ($index === 0 || ! $sharesPage) {
                $orientation = is_array($block) && $block['orientation'] === 'landscape' ? 'L' : 'P';
                $mpdf->AddPage($orientation);
                // Keep-together moves call AddPage() with no orientation, which falls back to the default.
                $mpdf->DefOrientation = $orientation;
                $isTitle = is_array($block) && $block['type'] === 'title_page';
                $mpdf->SetHTMLFooter($isTitle ? '' : $footer);
            }
            $sectionHtml = view('reports.pdf.section', [
                'block' => $block,
                'report' => $report,
                'isFirst' => $index === 0,
            ])->render();
            $mpdf->WriteHTML($sectionHtml, HTMLParserMode::HTML_BODY);
        }

        $binary = $mpdf->OutputBinaryData();

        if (! is_string($binary) || ! str_starts_with($binary, '%PDF')) {
            throw new RuntimeException('mPDF did not return a PDF.');
        }

        return $binary;
    }

    private function renderWithGotenberg(Report $report): string
    {
        $url = rtrim((string) config('laravel-pdf.gotenberg.url', 'http://localhost:3000'), '/');
        $username = config('laravel-pdf.gotenberg.username');
        $password = config('laravel-pdf.gotenberg.password');

        $response = Http::attach('files', $this->renderHtml($report), 'index.html')
            ->attach('printBackground', 'true')
            ->attach('preferCssPageSize', 'true')
            ->when(
                is_string($username) && $username !== '' && is_string($password) && $password !== '',
                fn (PendingRequest $request): PendingRequest => $request->withBasicAuth($username, $password),
            )
            ->post("{$url}/forms/chromium/convert/html");

        $binary = $response->body();

        if (! $response->successful() || ! str_starts_with($binary, '%PDF')) {
            throw new RuntimeException('Gotenberg did not return a PDF.');
        }

        return $binary;
    }

    private function renderWithCloudflare(Report $report): string
    {
        $encoded = Pdf::html($this->renderHtml($report))
            ->driver('cloudflare')
            ->paperSize(8.5, 11, 'in')
            ->base64();

        $binary = base64_decode($encoded, true);

        if ($binary === false || ! str_starts_with($binary, '%PDF')) {
            throw new RuntimeException('The PDF driver did not return a PDF.');
        }

        return $binary;
    }

    /**
     * @return array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string}|null
     */
    private function resolveBlockEntry(ReportBlock $block, ReportContext $context, bool $isFirst = false): ?array
    {
        if (! $this->modules->has($block->type)) {
            return null;
        }

        if ($isFirst && $block->type !== 'title_page') {
            $context = $context->withLeadingBanner();
        }

        $module = $this->modules->get($block->type);
        $layout = ReportPageLayout::sanitize($module, $block->config);
        $context = $context->withOrientation($layout['orientation'] ?? ReportPageLayout::PORTRAIT);
        $config = $module->sanitizeConfig($block->config, $context);
        $data = $module->resolveData($config, $context);
        $subtitle = isset($data['heading']) && is_string($data['heading']) && $data['heading'] !== ''
            ? $data['heading']
            : $module->outlineSubtitle($config, $context);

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
        ];
    }

    /**
     * @param  array{layout: array{orientation?: string, share_page?: bool}, orientation: string}  $entry
     * @param  array{type: string, orientation: string}|null  $previous
     */
    private function effectiveSharePage(array $entry, ?array $previous): bool
    {
        if ($previous === null || ($entry['layout']['share_page'] ?? false) !== true) {
            return false;
        }

        if ($previous['type'] === 'title_page') {
            return false;
        }

        return $entry['orientation'] === $previous['orientation'];
    }
}
