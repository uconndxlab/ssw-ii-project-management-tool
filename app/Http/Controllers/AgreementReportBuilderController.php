<?php

namespace App\Http\Controllers;

use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Models\Agreement;
use App\Models\Report;
use App\Models\ReportBlock;
use App\Models\ReportRequest;
use App\Services\PrivateFileService;
use App\Support\Reports\AgreementReportListing;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportExportService;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPageLayout;
use App\Support\Reports\ReportPdfRenderer;
use App\Support\TablePagination;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgreementReportBuilderController extends Controller
{
    public function __construct(
        private ReportModuleRegistry $modules,
        private ReportPdfRenderer $renderer,
        private ReportExportService $exports,
        private PrivateFileService $files,
    ) {}

    public function index(Request $request, Agreement $agreement): View|RedirectResponse
    {
        $this->authorize('viewAny', [Report::class, $agreement]);

        $data = AgreementReportListing::data(
            $agreement,
            $request->query('sort'),
            $request->query('direction'),
        );

        if (! $request->header('HX-Request')) {
            return redirect()->to(route('agreements.show', [
                'agreement' => $agreement,
                'report_sort' => $data['reportSort'],
                'report_direction' => $data['reportDirection'],
                'per_page' => $request->has('per_page') ? TablePagination::perPage($request) : null,
                'reports_page' => $request->has('reports_page') ? $request->integer('reports_page') : null,
            ]).'#reporting');
        }

        return view('agreements.partials.reporting-tab', ['agreement' => $agreement] + $data);
    }

    public function store(Request $request, Agreement $agreement): RedirectResponse
    {
        $this->authorize('create', [Report::class, $agreement]);

        [$start, $end] = Report::defaultReportingPeriodForAgreement($agreement);
        $actor = $this->actor();
        $report = DB::transaction(function () use ($agreement, $actor, $start, $end, $request): Report {
            $report = Report::query()->create([
                'reportable_type' => $agreement->getMorphClass(),
                'reportable_id' => $agreement->getKey(),
                'title' => $agreement->name,
                'status' => ReportStatus::Draft,
                'period_start' => $start,
                'period_end' => $end,
                'settings_json' => Report::defaultSettings(),
                'created_by_user_id' => $actor->id,
                'updated_by_user_id' => $actor->id,
            ]);

            if ($request->boolean('starter')) {
                $report->blocks()->createMany($this->modules->starterBlocks(ReportContext::fromReport($report)));
            }

            return $report;
        });

        return redirect()->route('agreements.report-builder.edit', [$agreement, $report, 'setup' => 1]);
    }

    public function edit(Request $request, Agreement $agreement, Report $report): View
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('view', $report);

        $setup = $request->query('setup') === '1';

        return view('reports.builder', [
            'setup' => $setup,
            'starterSections' => $setup && $report->blocks->isEmpty()
                ? $this->modules->starterModules(ReportContext::fromReport($report))
                    ->map(fn (ReportModule $module): array => ['id' => $module->key(), 'name' => $module->label()])
                    ->values()->all()
                : [],
            'agreement' => $agreement,
            'report' => $report,
            'blocks' => $this->renderer->resolveBlocks($report),
            'modules' => $this->modules->forReportable($agreement),
            'settings' => $report->effectiveSettings(),
            'periodLabel' => $this->periodLabel($report),
        ]);
    }

    public function update(Request $request, Agreement $agreement, Report $report): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $validated = $request->validate([
            'version' => ['required', 'integer'],
            'title' => ['required', 'string', 'max:255'],
            'period_start' => ['nullable', 'date'],
            'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
            'active_block_id' => ['sometimes', 'string'],
            'sections' => ['sometimes', 'array', 'list'],
            'sections.*' => ['string'],
            'settings' => ['sometimes', 'array'],
            'settings.include_internal_only' => ['sometimes', 'boolean'],
            'settings.include_cancelled' => ['sometimes', 'boolean'],
            'settings.include_not_yet_complete' => ['sometimes', 'boolean'],
        ], [
            'title.required' => 'Enter a report title.',
            'period_end.after_or_equal' => 'The period end must be on or after the period start.',
        ]);

        $settings = [
            'exclude_internal_only' => ! $request->boolean('settings.include_internal_only'),
            'exclude_cancelled' => ! $request->boolean('settings.include_cancelled'),
            'exclude_not_yet_complete' => ! $request->boolean('settings.include_not_yet_complete'),
        ];

        $saved = DB::transaction(function () use ($report, $validated, $settings): bool {
            $locked = $this->lockReport($report);
            if ($locked !== (int) $validated['version']) {
                return false;
            }

            $report->version = $locked + 1;
            $report->fill([
                'title' => $validated['title'],
                'period_start' => $validated['period_start'] ?? null,
                'period_end' => $validated['period_end'] ?? null,
                'settings_json' => $settings,
            ]);

            if (isset($validated['sections']) && ! $report->blocks()->exists()) {
                $report->blocks()->createMany($this->modules->starterBlocks(
                    ReportContext::fromReport($report),
                    $validated['sections'],
                ));
            }

            $this->touchReport($report);

            return true;
        });
        if (! $saved) {
            return $this->conflict($request, 'The report settings were changed in another tab or by someone else.');
        }

        $resolved = $this->renderer->resolveBlocks($report->load('blocks'));
        $fragments = $this->fragments($report, $resolved);
        $activeBlock = collect($resolved)->firstWhere('id', '===', $validated['active_block_id'] ?? null);

        return $this->respond($request, [
            'version' => $report->version,
            'title' => $fragments['title'],
            'period_label' => $fragments['period_label'],
            'editor_html' => $activeBlock === null ? null : $this->editorHtml($activeBlock, $report),
            'editor_version' => $activeBlock === null ? null : $report->blocks->firstWhere('id', $activeBlock['id'])?->version,
            'outline_html' => $fragments['outline_html'],
            'canvas_html' => $fragments['canvas_html'],
            'saved_at' => now()->toIso8601String(),
        ], 'Report settings saved');
    }

    public function applyStarter(Request $request, Agreement $agreement, Report $report): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        DB::transaction(function () use ($report): void {
            $this->lockReport($report);
            $report->blocks()->delete();
            $report->blocks()->createMany($this->modules->starterBlocks(ReportContext::fromReport($report)));
            $this->touchReport($report);
        });

        $fragments = $this->fragments($report);

        return $this->respond($request, [
            'outline_html' => $fragments['outline_html'],
            'canvas_html' => $fragments['canvas_html'],
            'block_count' => $fragments['block_count'],
        ], 'Standard sections added');
    }

    public function addBlock(Request $request, Agreement $agreement, Report $report): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $validated = $request->validate([
            'type' => ['required', 'string'],
            'after_block_id' => ['nullable', 'string'],
        ]);

        $type = $validated['type'];
        $module = $this->moduleForAgreement($agreement, $type);

        $afterId = $validated['after_block_id'] ?? null;

        /** @var ReportBlock|array{0: string, 1: string} $created */
        $created = DB::transaction(function () use ($report, $type, $module, $afterId): ReportBlock|array {
            $this->lockReport($report);

            if (! $module->allowsMultiple() && $report->blocks()->where('type', $type)->exists()) {
                return ['type', $module->label().' is already on this report.'];
            }

            $after = null;
            if (is_string($afterId) && $afterId !== '') {
                $after = Str::isUuid($afterId) ? $report->blocks()->whereKey($afterId)->first() : null;
                if ($after === null) {
                    return ['after_block_id', 'That section is not on this report.'];
                }
            }

            $attributes = $this->modules->makeBlock($type, ReportContext::fromReport($report));
            if ($after !== null) {
                $report->blocks()->where('position', '>', $after->position)->increment('position');
                $attributes['position'] = $after->position + 1;
            }

            $block = $report->blocks()->create($attributes);
            $this->touchReport($report);

            return $block;
        });
        if (is_array($created)) {
            return $this->invalid($request, ...$created);
        }

        $fragments = $this->fragments($report);

        return $this->respond($request, [
            'block_id' => $created->id,
            'outline_html' => $fragments['outline_html'],
            'canvas_html' => $fragments['canvas_html'],
            'block_count' => $fragments['block_count'],
        ], 'Section added');
    }

    public function editBlock(Agreement $agreement, Report $report, ReportBlock $block): JsonResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        return response()->json($this->editorPayload($agreement, $report, $block));
    }

    public function updateBlock(Request $request, Agreement $agreement, Report $report, ReportBlock $block): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $validated = $request->validate([
            'version' => ['required', 'integer'],
            'config' => ['present', 'array'],
        ], [
            'config.present' => 'Enter the section settings.',
            'config.array' => 'Enter the section settings.',
        ]);

        if (! $this->modules->has($block->type)) {
            abort(404);
        }

        $module = $this->modules->get($block->type);

        /** @var array<string, mixed> $config */
        $config = array_filter($validated['config'], 'is_string', ARRAY_FILTER_USE_KEY);

        $sanitized = $module->sanitizeConfig($config, ReportContext::fromReport($report))
            + ReportPageLayout::sanitize($module, $config);
        $saved = DB::transaction(function () use ($report, $block, $sanitized, $validated): bool {
            $locked = ReportBlock::query()->whereKey($block->getKey())->lockForUpdate()->value('version');
            if ($locked === null) {
                abort(404);
            }
            if ((int) $locked !== (int) $validated['version']) {
                return false;
            }

            $block->config = $sanitized;
            $block->version = (int) $locked + 1;
            $block->save();
            $this->touchReport($report);

            return true;
        });
        if (! $saved) {
            return $this->conflict($request, 'This section was changed in another tab or by someone else.');
        }

        $report->load('blocks');
        $resolved = $this->renderer->resolveBlocks($report);
        $editor = $this->editorPayloadFromResolved($agreement, $report, $block, $resolved);
        $fragments = $this->fragments($report, $resolved);

        return $this->respond($request, [
            'block_id' => $editor['block_id'],
            'version' => $editor['version'],
            'label' => $editor['label'],
            'subtitle' => $editor['subtitle'],
            'index' => $editor['index'],
            'total' => $editor['total'],
            'prev_block_id' => $editor['prev_block_id'],
            'next_block_id' => $editor['next_block_id'],
            'nav_items' => $editor['nav_items'],
            'update_url' => $editor['update_url'],
            'outline_html' => $fragments['outline_html'],
            'canvas_html' => $fragments['canvas_html'],
            'editor_html' => $editor['editor_html'],
            'editor_notice_html' => $editor['editor_notice_html'],
            'saved_at' => now()->toIso8601String(),
        ], 'Section saved');
    }

    public function reorderBlocks(Request $request, Agreement $agreement, Report $report): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $validated = $request->validate([
            'block_ids' => ['present', 'array'],
            'block_ids.*' => ['required', 'string'],
        ], [
            'block_ids.present' => 'The section order does not match this report.',
        ]);

        /** @var list<string> $incoming */
        $incoming = array_values($validated['block_ids']);

        $matches = DB::transaction(function () use ($report, $incoming): bool {
            $this->lockReport($report);
            $existingSorted = $report->blocks()->pluck('id')->all();
            $incomingSorted = $incoming;
            sort($existingSorted);
            sort($incomingSorted);

            if ($incomingSorted !== $existingSorted || count($incoming) !== count(array_unique($incoming))) {
                return false;
            }

            foreach ($incoming as $position => $id) {
                $report->blocks()->whereKey($id)->where('position', '!=', $position)->update(['position' => $position]);
            }

            $this->touchReport($report);

            return true;
        });
        if (! $matches) {
            return $this->invalid($request, 'block_ids', 'The section order does not match this report.');
        }

        $fragments = $this->fragments($report);

        return $this->respond($request, [
            'outline_html' => $fragments['outline_html'],
            'canvas_html' => $fragments['canvas_html'],
        ], 'Sections reordered');
    }

    public function destroyBlock(Request $request, Agreement $agreement, Report $report, ReportBlock $block): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        DB::transaction(function () use ($report, $block): void {
            $this->lockReport($report);
            $block->refresh();
            $block->delete();
            $report->blocks()->where('position', '>', $block->position)->decrement('position');
            $this->touchReport($report);
        });
        $fragments = $this->fragments($report);

        return $this->respond($request, [
            'outline_html' => $fragments['outline_html'],
            'canvas_html' => $fragments['canvas_html'],
            'block_count' => $fragments['block_count'],
        ], 'Section removed');
    }

    public function duplicate(Agreement $agreement, Report $report): RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('duplicate', $report);

        $copy = $this->exports->duplicateFromReport($report, $this->actor());

        return redirect()
            ->route('agreements.report-builder.edit', [$agreement, $copy])
            ->with('success', 'Draft duplicated');
    }

    public function destroy(Agreement $agreement, Report $report): RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('delete', $report);

        $report->delete();

        return redirect()
            ->to(route('agreements.show', $agreement).'#reporting')
            ->with('success', 'Draft deleted');
    }

    public function export(Request $request, Agreement $agreement, Report $report): StreamedResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('export', $report);

        // The renderer and snapshot reuse this loaded list, so a concurrent delete can't export a blank PDF.
        if ($report->blocks->isEmpty()) {
            return $this->invalid($request, 'blocks', 'Add at least one section before exporting.');
        }

        return $this->attachment($this->exports->export($report, $this->actor()));
    }

    public function downloadExport(Agreement $agreement, ReportRequest $reportRequest): StreamedResponse
    {
        abort_unless((int) $reportRequest->agreement_id === (int) $agreement->id, 404);
        $this->authorize('download', $reportRequest);

        return $this->attachment($reportRequest);
    }

    public function copyExport(Agreement $agreement, ReportRequest $reportRequest): RedirectResponse
    {
        abort_unless((int) $reportRequest->agreement_id === (int) $agreement->id, 404);
        $this->authorize('duplicate', $reportRequest);
        $this->authorize('create', [Report::class, $agreement]);
        abort_unless($reportRequest->type === ReportType::AgreementReport, 404);

        $copy = $this->exports->duplicateFromExport($reportRequest, $this->actor());

        return redirect()
            ->route('agreements.report-builder.edit', [$agreement, $copy])
            ->with('success', 'Copied to a new draft');
    }

    private function scopedReport(Agreement $agreement, Report $report): void
    {
        abort_unless(
            $report->reportable_type === $agreement->getMorphClass()
            && (int) $report->reportable_id === (int) $agreement->id,
            404,
        );
    }

    private function moduleForAgreement(Agreement $agreement, string $type): ReportModule
    {
        if (! $this->modules->has($type) || ! $this->modules->get($type)->supports($agreement)) {
            throw ValidationException::withMessages([
                'type' => 'That section is not available for this agreement.',
            ]);
        }

        return $this->modules->get($type);
    }

    /**
     * Serializes settings and section-list changes on one report.
     */
    private function lockReport(Report $report): int
    {
        return (int) Report::query()->whereKey($report->getKey())->lockForUpdate()->value('version');
    }

    private function touchReport(Report $report): void
    {
        $report->updated_by_user_id = $this->actor()->id;
        $report->touch();
    }

    /**
     * @param  list<array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string}>|null  $resolved
     * @return array{title: string, period_label: string, outline_html: string, canvas_html: string, block_count: int}
     */
    private function fragments(Report $report, ?array $resolved = null): array
    {
        if ($resolved === null) {
            $report->load('blocks');
            $blocks = $this->renderer->resolveBlocks($report);
        } else {
            $blocks = $resolved;
        }

        return [
            'title' => $report->title,
            'period_label' => $this->periodLabel($report),
            'outline_html' => view('reports.partials.outline', ['blocks' => $blocks])->render(),
            'canvas_html' => view('reports.partials.canvas', [
                'report' => $report,
                'blocks' => $blocks,
                'modules' => $blocks === [] ? $this->modules->forReportable(ReportContext::fromReport($report)->reportable) : [],
            ])->render(),
            'block_count' => count($blocks),
        ];
    }

    /**
     * @return array{block_id: string, version: int, type: string, label: string, subtitle: ?string, index: int, total: int, prev_block_id: ?string, next_block_id: ?string, nav_items: list<array{id: string, label: string, subtitle: ?string, index: int}>, update_url: string, editor_html: string}
     */
    private function editorPayload(Agreement $agreement, Report $report, ReportBlock $block): array
    {
        $resolved = $this->renderer->resolveBlock($report, $block);
        if ($resolved === null) {
            abort(404);
        }

        $context = ReportContext::fromReport($report);
        $registered = [];
        foreach ($report->blocks as $item) {
            if (! $this->modules->has($item->type)) {
                continue;
            }
            $module = $this->modules->get($item->type);
            $registered[] = [
                'id' => $item->id,
                'label' => $module->label(),
                'subtitle' => $item->id === $block->id
                    ? $resolved['subtitle']
                    : $module->outlineSubtitle($item->config, $context),
            ];
        }

        return $this->assembleEditorPayload($agreement, $report, $resolved, $registered, $block->version);
    }

    /**
     * @param  list<array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string}>  $resolved
     * @return array{block_id: string, version: int, type: string, label: string, subtitle: ?string, index: int, total: int, prev_block_id: ?string, next_block_id: ?string, nav_items: list<array{id: string, label: string, subtitle: ?string, index: int}>, update_url: string, editor_html: string, editor_notice_html: ?string}
     */
    private function editorPayloadFromResolved(Agreement $agreement, Report $report, ReportBlock $block, array $resolved): array
    {
        $target = null;
        $navMeta = [];
        foreach ($resolved as $item) {
            if ($item['id'] === $block->id) {
                $target = $item;
            }
            $navMeta[] = [
                'id' => $item['id'],
                'label' => $item['module']->label(),
                'subtitle' => $item['subtitle'],
            ];
        }

        if ($target === null) {
            abort(404);
        }

        return $this->assembleEditorPayload($agreement, $report, $target, $navMeta, $block->version) + [
            'editor_notice_html' => $target['type'] === 'activity_summary'
                ? view('reports.modules.editor.partials.activity-summary-notice', ['data' => $target['data']])->render()
                : null,
        ];
    }

    /**
     * @param  array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string}  $block
     * @param  list<array{id: string, label: string, subtitle: ?string}>  $navMeta
     * @return array{block_id: string, version: int, type: string, label: string, subtitle: ?string, index: int, total: int, prev_block_id: ?string, next_block_id: ?string, nav_items: list<array{id: string, label: string, subtitle: ?string, index: int}>, update_url: string, editor_html: string}
     */
    private function assembleEditorPayload(Agreement $agreement, Report $report, array $block, array $navMeta, int $version): array
    {
        $index = null;
        $nav = [];
        foreach ($navMeta as $position => $item) {
            if ($item['id'] === $block['id']) {
                $index = $position;
            }
            $nav[] = [
                'id' => $item['id'],
                'label' => $item['label'],
                'subtitle' => $item['subtitle'],
                'index' => $position + 1,
            ];
        }

        if (! is_int($index)) {
            abort(404);
        }

        $previous = $index > 0 ? $navMeta[$index - 1]['id'] : null;
        $following = $navMeta[$index + 1] ?? null;
        $next = is_array($following) ? $following['id'] : null;

        return [
            'block_id' => $block['id'],
            'version' => $version,
            'type' => $block['type'],
            'label' => $block['module']->label(),
            'subtitle' => $block['subtitle'],
            'index' => $index + 1,
            'total' => count($navMeta),
            'prev_block_id' => $previous,
            'next_block_id' => $next,
            'nav_items' => $nav,
            'update_url' => route('agreements.report-builder.blocks.update', [$agreement, $report, $block['id']]),
            'editor_html' => $this->editorHtml($block, $report),
        ];
    }

    /**
     * @param  array{id: string, type: string, module: ReportModule, config: array<string, mixed>, data: array<string, mixed>, orientation: string, layout: array{orientation?: string, share_page?: bool}, share_page: bool, subtitle: ?string}  $block
     */
    private function editorHtml(array $block, Report $report): string
    {
        $views = app(ViewFactory::class);
        $editorView = $block['module']->editorView();

        if (! $views->exists($editorView)) {
            abort(404);
        }

        $html = $views->make($editorView, [
            'block' => $block,
            'report' => $report,
        ])->render();

        if (ReportPageLayout::supports($block['module'])) {
            $html .= $views->make('reports.modules.editor.partials.page-layout', [
                'block' => $block,
            ])->render();
        }

        return $html;
    }

    private function periodLabel(Report $report): string
    {
        $start = $report->period_start?->format('F j, Y');
        $end = $report->period_end?->format('F j, Y');

        if ($start !== null && $end !== null) {
            return $start.' to '.$end;
        }

        return $start ?? $end ?? 'No reporting period';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function respond(Request $request, array $payload, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return back()->with('success', $message);
    }

    private function attachment(ReportRequest $export): StreamedResponse
    {
        $path = $export->file_path;
        abort_unless(is_string($path) && $path !== '' && $this->files->exists($path), 404);

        $disk = $this->files->disk();
        abort_unless($disk instanceof FilesystemAdapter, 404);

        $name = $export->original_filename;
        if (! is_string($name) || $name === '') {
            $name = 'agreement-report.pdf';
        }

        return $disk->download($path, $name, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    private function conflict(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'conflict' => true], 409);
        }

        return back()->with('error', $message);
    }

    private function invalid(Request $request, string $key, string $message): RedirectResponse
    {
        if ($request->expectsJson()) {
            throw ValidationException::withMessages([
                $key => $message,
            ]);
        }

        return back()->with('error', $message);
    }
}
