<?php

namespace App\Support\Reports;

use App\Enums\ReportFormat;
use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Models\Agreement;
use App\Models\Report;
use App\Models\ReportRequest;
use App\Models\User;
use App\Services\PrivateFileService;
use Illuminate\Support\Str;
use LogicException;

class ReportExportService
{
    public function __construct(
        private ReportPdfRenderer $pdf,
        private PrivateFileService $files,
    ) {}

    public function export(Report $report, User $actor): ReportRequest
    {
        $agreement = ReportContext::fromReport($report)->agreement();
        $binary = $this->pdf->renderPdfBinary($report);
        $directory = config('reports.storage_directory', 'agreement-reports');
        $path = $this->files->storeContents($binary, is_string($directory) ? $directory : 'agreement-reports', 'pdf');
        $filename = Str::slug($report->title ?: $agreement->name).'-'.now()->format('Y-m-d').'.pdf';

        return ReportRequest::query()->create([
            'agreement_id' => $agreement->id,
            'report_id' => $report->id,
            'user_id' => $actor->id,
            'user_name' => $actor->name,
            'user_email' => $actor->email,
            'type' => ReportType::AgreementReport,
            'format' => ReportFormat::Pdf,
            'title' => $report->title,
            'snapshot_json' => [
                'title' => $report->title,
                'period_start' => $report->period_start?->toDateString(),
                'period_end' => $report->period_end?->toDateString(),
                'settings' => $report->effectiveSettings(),
                'blocks' => $report->blocks(),
            ],
            'file_path' => $path,
            'original_filename' => $filename,
        ]);
    }

    public function duplicateFromReport(Report $source, User $actor): Report
    {
        return Report::query()->create([
            'reportable_type' => $source->reportable_type,
            'reportable_id' => $source->reportable_id,
            'title' => $this->copyTitle($source->reportable_type, $source->reportable_id, $source->title),
            'status' => ReportStatus::Draft,
            'period_start' => $source->period_start,
            'period_end' => $source->period_end,
            'settings_json' => $source->settings_json,
            'blocks_json' => $this->withFreshBlockIds($source->blocks()),
            'created_by_user_id' => $actor->id,
            'updated_by_user_id' => $actor->id,
        ]);
    }

    public function duplicateFromExport(ReportRequest $source, User $actor): Report
    {
        $agreement = $source->agreement;

        if (! $agreement instanceof Agreement) {
            throw new LogicException('Exported report is missing its agreement.');
        }

        $snapshot = $source->snapshot_json ?? [];
        $title = $snapshot['title'] ?? null;
        $settings = $snapshot['settings'] ?? null;

        return Report::query()->create([
            'reportable_type' => $agreement->getMorphClass(),
            'reportable_id' => $agreement->getKey(),
            'title' => $this->copyTitle($agreement->getMorphClass(), $agreement->getKey(), is_string($title) && $title !== '' ? $title : $agreement->name),
            'status' => ReportStatus::Draft,
            'period_start' => $this->snapshotDate($snapshot['period_start'] ?? null),
            'period_end' => $this->snapshotDate($snapshot['period_end'] ?? null),
            'settings_json' => is_array($settings) ? $settings : Report::defaultSettings(),
            'blocks_json' => $this->withFreshBlockIds($this->snapshotBlocks($snapshot)),
            'created_by_user_id' => $actor->id,
            'updated_by_user_id' => $actor->id,
        ]);
    }

    /**
     * Number copies the way browsers number downloads: "Title (1)", "Title (2)", using the first unused number.
     */
    private function copyTitle(string $reportableType, mixed $reportableId, string $title): string
    {
        $base = (string) preg_replace('/ \(\d+\)$/', '', $title);
        $taken = Report::query()
            ->where('reportable_type', $reportableType)
            ->where('reportable_id', $reportableId)
            ->pluck('title')
            ->all();

        $number = 1;
        while (in_array("{$base} ({$number})", $taken, true)) {
            $number++;
        }

        return "{$base} ({$number})";
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return list<array{id: string, type: string, config: array<string, mixed>}>
     */
    private function snapshotBlocks(array $snapshot): array
    {
        $blocks = $snapshot['blocks'] ?? [];
        $report = new Report;
        $report->blocks_json = is_array($blocks) ? $blocks : [];

        return $report->blocks();
    }

    private function snapshotDate(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  list<array{id: string, type: string, config: array<string, mixed>}>  $blocks
     * @return list<array{id: string, type: string, config: array<string, mixed>}>
     */
    private function withFreshBlockIds(array $blocks): array
    {
        $copies = [];

        foreach ($blocks as $block) {
            $block['id'] = (string) Str::uuid();
            $copies[] = $block;
        }

        return $copies;
    }
}
