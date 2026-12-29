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
use App\Support\Reports\ReportExportCheck;
use App\Support\Reports\ReportExportService;
use App\Support\Reports\ReportIssue;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPageLayout;
use App\Support\Reports\ReportPdfRenderer;
use App\Support\Reports\ReportPicks;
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
use Mpdf\MpdfException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @phpstan-import-type ResolvedBlock from ReportPdfRenderer
 */
class AgreementReportBuilderController extends Controller
{
    private const SETTINGS_RULES = [
        'title' => ['required', 'string', 'max:255'],
        'period_start' => ['nullable', 'date'],
        'period_end' => ['nullable', 'date', 'after_or_equal:period_start'],
        'settings' => ['sometimes', 'array'],
        'settings.include_internal_only' => ['sometimes', 'boolean'],
        'settings.include_cancelled' => ['sometimes', 'boolean'],
        'settings.include_not_yet_complete' => ['sometimes', 'boolean'],
    ];

    private const SETTINGS_MESSAGES = [
        'title.required' => 'Enter a report title.',
        'period_end.after_or_equal' => 'The period end must be on or after the period start.',
    ];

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

        try {
            $validated = $request->validate(self::SETTINGS_RULES + [
                'sections' => ['sometimes', 'array', 'list'],
                'sections.*' => ['string'],
            ], self::SETTINGS_MESSAGES);
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('agreements.show', $agreement).'#reporting');
        }

        $actor = $this->actor();
        $attributes = $this->reportAttributes($request, $validated);
        $report = DB::transaction(function () use ($agreement, $actor, $attributes, $validated): Report {
            $report = $agreement->reports()->create($attributes + [
                'status' => ReportStatus::Draft,
                'created_by_user_id' => $actor->id,
                'updated_by_user_id' => $actor->id,
            ]);

            $report->blocks()->createMany($this->modules->starterBlocks(
                ReportContext::fromReport($report),
                $validated['sections'] ?? [],
            ));

            return $report;
        });

        return redirect()->route('agreements.report-builder.edit', [$agreement, $report]);
    }

    public function edit(Agreement $agreement, Report $report): View
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('view', $report);

        return view('reports.builder', [
            'agreement' => $agreement,
            'report' => $report,
            'blocks' => $this->renderer->resolveBlocks($report),
            'modules' => $this->modules->forReportable($agreement),
            'settings' => $report->effectiveSettings(),
            'periodLabel' => $report->periodLabel(),
        ]);
    }

    public function update(Request $request, Agreement $agreement, Report $report): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $validated = $request->validate(self::SETTINGS_RULES + [
            'version' => ['required', 'integer'],
            'active_block_id' => ['sometimes', 'string'],
        ], self::SETTINGS_MESSAGES);

        $attributes = $this->reportAttributes($request, $validated);
        $saved = DB::transaction(function () use ($report, $validated, $attributes): bool {
            $locked = $this->lockReport($report);
            if ($locked !== (int) $validated['version']) {
                return false;
            }

            $report->version = $locked + 1;
            $report->fill($attributes);
            $this->touchReport($report);

            return true;
        });
        if (! $saved) {
            return $this->conflict($request, 'The report settings were changed in another tab or by someone else.');
        }

        $resolved = $this->renderer->resolveBlocks($this->withDrafts($request, $report));
        $fragments = $this->fragments($report, $resolved);
        $activeBlock = collect($resolved)->firstWhere('id', '===', $validated['active_block_id'] ?? null);

        return $this->respond($request, [
            'version' => $report->version,
            'title' => $report->title,
            'editor_html' => $activeBlock === null ? null : $this->editorHtml($activeBlock, $report),
            'editor_version' => $activeBlock === null ? null : $report->blocks->firstWhere('id', $activeBlock['id'])?->version,
        ] + $fragments, 'Report settings saved');
    }

    /**
     * Redraws the report with the author's unsaved edits. Saves nothing.
     */
    public function preview(Request $request, Agreement $agreement, Report $report): JsonResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $validated = $request->validate([
            'active_block_id' => ['sometimes', 'string'],
        ]);

        $resolved = $this->renderer->resolveBlocks($this->withDrafts($request, $report));
        $active = $report->blocks->firstWhere('id', $validated['active_block_id'] ?? null);

        return response()->json($this->fragments($report, $resolved) + [
            'editor' => $active === null ? null : $this->editorPayload($agreement, $report, $active, $resolved),
        ]);
    }

    public function ignoreWarning(Request $request, Agreement $agreement, Report $report): JsonResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $validated = $request->validate([
            'key' => ['required', 'string', 'regex:/^[0-9a-f]{40}$/'],
            'ignored' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($report, $validated): void {
            $this->lockReport($report);
            $report->refresh();
            $others = array_diff($report->ignored_warnings ?? [], [$validated['key']]);
            $report->ignored_warnings = array_values($validated['ignored'] ? [...$others, $validated['key']] : $others);
            // Ignoring a warning doesn't edit the report, so its "Edited" date stays.
            Report::withoutTimestamps(fn (): bool => $report->save());
        });

        return response()->json($this->fragments($this->withDrafts($request, $report)));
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

        return $this->respond($request, ['block_id' => $created->id] + $this->fragments($this->withDrafts($request, $report)), 'Section added');
    }

    public function duplicateBlock(Request $request, Agreement $agreement, Report $report, ReportBlock $block): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $copy = DB::transaction(function () use ($request, $agreement, $report, $block): ReportBlock|string {
            $this->lockReport($report);
            $source = $report->blocks()->findOrFail($block->id);
            $module = $this->moduleForAgreement($agreement, $source->type);
            if (! $module->allowsMultiple()) {
                return $module->label().' is already on this report.';
            }

            // The copy matches what's on screen, unsaved edits included.
            $config = $this->withDrafts($request, $report->refresh())->blocks->findOrFail($source->id)->config;
            $refused = $this->backwardsDates($module, $config, ReportContext::fromReport($report));
            if ($refused !== null) {
                return $refused;
            }

            $report->blocks()->where('position', '>', $source->position)->increment('position');
            $copy = $report->blocks()->create([
                'type' => $source->type,
                'config' => $config,
                'position' => $source->position + 1,
            ]);
            $this->touchReport($report);

            return $copy;
        });
        if (is_string($copy)) {
            return $this->invalid($request, 'type', $copy);
        }

        return $this->respond($request, ['block_id' => $copy->id] + $this->fragments($this->withDrafts($request, $report)), 'Section duplicated');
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

        $saved = DB::transaction(function () use ($report, $block, $validated): bool|string {
            // Report first, like every other section change, so a concurrent duplicate or reorder can't deadlock with this save.
            $this->lockReport($report);
            $locked = ReportBlock::query()->whereKey($block->getKey())->lockForUpdate()->value('version');
            if ($locked === null) {
                abort(404);
            }
            if ((int) $locked !== (int) $validated['version']) {
                return false;
            }

            // Read under the lock: the report's own dates may have just changed.
            $context = ReportContext::fromReport($report->refresh());
            $config = $this->postedConfig($block->refresh(), $validated['config'], $context);
            $refused = $this->backwardsDates($this->modules->get($block->type), $config, $context);
            if ($refused !== null) {
                return $refused;
            }

            $block->config = $config;
            $block->version = (int) $locked + 1;
            $block->save();
            $this->touchReport($report);

            return true;
        });
        if (is_string($saved)) {
            return $this->invalid($request, 'config.period', $saved);
        }
        if (! $saved) {
            return $this->conflict($request, 'This section was changed in another tab or by someone else.');
        }

        $resolved = $this->renderer->resolveBlocks($this->withDrafts($request, $report));
        $editor = $this->editorPayload($agreement, $report, $block, $resolved);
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
            'editor_html' => $editor['editor_html'],
        ] + $fragments, 'Section saved');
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

        return $this->respond($request, $this->fragments($this->withDrafts($request, $report)), 'Sections reordered');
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

        return $this->respond($request, $this->fragments($this->withDrafts($request, $report)), 'Section removed');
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

        $blocks = $this->renderer->resolveBlocks($report, true);
        $blocker = ReportExportCheck::rows($report, $blocks)['fix'][0]['issue'] ?? null;
        if ($blocker !== null) {
            return $this->invalid($request, 'blocks', $blocker->title.'. '.$blocker->detail);
        }

        $validated = $request->validate([
            'page_breaks' => ['nullable', 'string', 'max:65536'],
            'revision' => ['nullable', 'string'],
        ]);

        if (isset($validated['revision']) && $validated['revision'] !== $report->revision()) {
            return $this->invalid($request, 'blocks', 'This report changed after you checked it. Look it over and export again.');
        }

        try {
            return $this->attachment($this->exports->export(
                $report,
                $this->actor(),
                $this->decodedPageBreaks($validated['page_breaks'] ?? null),
                $blocks,
            ));
        } catch (MpdfException|RuntimeException $exception) {
            report($exception);

            return $this->invalid($request, 'export', "The PDF couldn't be created. Try exporting again.");
        }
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

    /**
     * @return array<array-key, mixed>
     */
    private function decodedPageBreaks(mixed $json): array
    {
        if (! is_string($json) || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $validated  Input that passed SETTINGS_RULES.
     * @return array{title: string, period_start: ?string, period_end: ?string, settings_json: array<string, bool>}
     */
    private function reportAttributes(Request $request, array $validated): array
    {
        return [
            'title' => $validated['title'],
            'period_start' => $validated['period_start'] ?? null,
            'period_end' => $validated['period_end'] ?? null,
            'settings_json' => [
                'exclude_internal_only' => ! $request->boolean('settings.include_internal_only'),
                'exclude_cancelled' => ! $request->boolean('settings.include_cancelled'),
                'exclude_not_yet_complete' => ! $request->boolean('settings.include_not_yet_complete'),
            ],
        ];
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

    /**
     * @param  array<array-key, mixed>  $posted
     * @return array<string, mixed>
     */
    private function postedConfig(ReportBlock $block, array $posted, ReportContext $context): array
    {
        $module = $this->modules->get($block->type);

        /** @var array<string, mixed> $config */
        $config = array_filter($posted, 'is_string', ARRAY_FILTER_USE_KEY);

        return ReportPicks::keep($module, $module->sanitizeConfig($config, $context), $config, $block->config)
            + ReportPageLayout::sanitize($module, $config);
    }

    /**
     * Why these section dates can't be saved, or null when they can.
     *
     * @param  array<string, mixed>  $saved
     */
    private function backwardsDates(ReportModule $module, array $saved, ReportContext $context): ?string
    {
        $config = $module->sanitizeConfig($saved, $context);
        $issue = array_find(
            $module->issues($saved, $config, $module->resolveData($config, $context), $context),
            fn (ReportIssue $issue): bool => $issue->field === 'period' && $issue->stops,
        );

        return $issue === null ? null : $issue->title.'.';
    }

    /**
     * Reloads the sections and lays the author's unsaved edits over them in memory, so every redraw keeps showing them.
     * `drafts` is JSON: each section's id and its form as a query string.
     */
    private function withDrafts(Request $request, Report $report): Report
    {
        $report->load('blocks');
        $json = $request->input('drafts');
        $drafts = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($drafts)) {
            return $report;
        }

        $context = ReportContext::fromReport($report);
        foreach ($report->blocks as $block) {
            $draft = $drafts[$block->id] ?? null;
            if (! is_string($draft) || ! $this->modules->has($block->type)) {
                continue;
            }

            parse_str($draft, $fields);
            $config = $fields['config'] ?? null;
            $block->config = $this->postedConfig($block, is_array($config) ? $config : [], $context);
        }

        return $report;
    }

    private function touchReport(Report $report): void
    {
        $report->updated_by_user_id = $this->actor()->id;
        $report->touch();
    }

    /**
     * @param  list<ResolvedBlock>|null  $resolved
     * @return array{outline_html: string, canvas_html: string, export_html: string, activity_label: string}
     */
    private function fragments(Report $report, ?array $resolved = null): array
    {
        $blocks = $resolved ?? $this->renderer->resolveBlocks($report);

        return [
            'activity_label' => $report->activityLabel(),
            'outline_html' => view('reports.partials.outline', ['blocks' => $blocks])->render(),
            'export_html' => view('reports.partials.export-check', ['report' => $report, 'blocks' => $blocks])->render(),
            'canvas_html' => view('reports.partials.canvas', [
                'report' => $report,
                'blocks' => $blocks,
                'modules' => $blocks === [] ? $this->modules->forReportable(ReportContext::fromReport($report)->reportable) : [],
            ])->render(),
        ];
    }

    /**
     * @param  list<ResolvedBlock>|null  $resolved
     * @return array{block_id: string, version: int, type: string, label: string, subtitle: ?string, index: int, total: int, prev_block_id: ?string, next_block_id: ?string, nav_items: list<array{id: string, label: string, subtitle: ?string, index: int}>, update_url: string, editor_html: string}
     */
    private function editorPayload(Agreement $agreement, Report $report, ReportBlock $block, ?array $resolved = null): array
    {
        $target = $resolved === null
            ? $this->renderer->resolveBlock($report, $block)
            : collect($resolved)->firstWhere('id', '===', $block->id);
        if ($target === null) {
            abort(404);
        }

        $items = $resolved;
        if ($items === null) {
            $context = ReportContext::fromReport($report);
            $items = [];
            foreach ($report->blocks as $item) {
                if (! $this->modules->has($item->type)) {
                    continue;
                }

                $module = $this->modules->get($item->type);
                $items[] = [
                    'id' => $item->id,
                    'module' => $module,
                    'subtitle' => $item->id === $block->id
                        ? $target['subtitle']
                        : $module->outlineSubtitle($item->config, $context),
                ];
            }
        }

        $index = null;
        $nav = [];
        foreach ($items as $position => $item) {
            if ($item['id'] === $block->id) {
                $index = $position;
            }
            $nav[] = [
                'id' => $item['id'],
                'label' => $item['module']->label(),
                'subtitle' => $item['subtitle'],
                'index' => $position + 1,
            ];
        }

        if ($index === null) {
            abort(404);
        }

        return [
            'block_id' => $target['id'],
            'version' => $block->version,
            'type' => $target['type'],
            'label' => $target['module']->label(),
            'subtitle' => $target['subtitle'],
            'index' => $index + 1,
            'total' => count($nav),
            'prev_block_id' => $nav[$index - 1]['id'] ?? null,
            'next_block_id' => $nav[$index + 1]['id'] ?? null,
            'nav_items' => $nav,
            'update_url' => route('agreements.report-builder.blocks.update', [$agreement, $report, $target['id']]),
            'editor_html' => $this->editorHtml($target, $report),
        ];
    }

    /**
     * @param  ResolvedBlock  $block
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
