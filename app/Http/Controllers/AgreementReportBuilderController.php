<?php

namespace App\Http\Controllers;

use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Models\Activity;
use App\Models\ActivityActionLog;
use App\Models\Agreement;
use App\Models\Report;
use App\Models\ReportBlock;
use App\Models\ReportRequest;
use App\Services\PrivateFileService;
use App\Support\Reports\AgreementReportListing;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\Modules\BaseReportModule;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportExportCheck;
use App\Support\Reports\ReportExportService;
use App\Support\Reports\ReportIssue;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPageLayout;
use App\Support\Reports\ReportPdfRenderer;
use App\Support\Reports\ReportPicks;
use App\Support\Reports\ReportSetup;
use App\Support\TablePagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
    private const YEAR_RULES = [
        'after:'.(BaseReportModule::FIRST_YEAR - 1).'-12-31',
        'before:'.(BaseReportModule::LAST_YEAR + 1).'-01-01',
    ];

    private const SETTINGS_RULES = [
        'title' => ['required', 'string', 'max:255'],
        'period_start' => ['nullable', 'date', ...self::YEAR_RULES],
        'period_end' => ['nullable', 'date', ...self::YEAR_RULES, 'after_or_equal:period_start'],
        'settings' => ['sometimes', 'array'],
        'settings.include_internal_only' => ['sometimes', 'boolean'],
        'settings.include_cancelled' => ['sometimes', 'boolean'],
        'settings.include_not_yet_complete' => ['sometimes', 'boolean'],
    ];

    private const SETTINGS_MESSAGES = [
        'title.required' => 'Enter a report title.',
        'after' => BaseReportModule::YEAR_LIMIT.'.',
        'before' => BaseReportModule::YEAR_LIMIT.'.',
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

        $log = (int) ActivityActionLog::query()->max('id');
        $blocks = $this->renderer->resolveBlocks($report);
        $setup = ReportSetup::fromReport($report);
        $live = $this->live($setup, $setup, $report, $blocks, $report, $blocks, [], $log);
        unset($live['outline_html'], $live['export_html']);

        return view('reports.builder', [
            'agreement' => $agreement,
            'report' => $report,
            'blocks' => $blocks,
            'live' => [
                'user' => $this->actor()->id,
                'setup' => $setup->encode(),
                'versions' => $report->blocks->pluck('version', 'id'),
            ] + $live,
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

        $fragments = $this->fragments($request, $report, ['settings'], $validated['active_block_id'] ?? null);
        $editor = $fragments['editor'] ?? null;
        unset($fragments['editor']);

        return $this->respond($request, [
            'version' => $report->version,
            'title' => $report->title,
            'editor_html' => $editor['editor_html'] ?? null,
            'editor_version' => $editor['version'] ?? null,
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
            'refresh' => ['sometimes', 'array', 'list'],
            'refresh.*' => ['string'],
            'known' => ['sometimes', 'string'],
        ]);

        return response()->json($this->fragments(
            $request, $report, $validated['refresh'] ?? [], $validated['active_block_id'] ?? null, $validated['known'] ?? null,
        ));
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
            $others = array_diff($report->ignored_warnings ?? [], [$validated['key']]);
            $report->ignored_warnings = array_values($validated['ignored'] ? [...$others, $validated['key']] : $others);
            // Ignoring a warning doesn't edit the report, so its "Edited" date stays.
            Report::withoutTimestamps(fn (): bool => $report->save());
        });

        return response()->json($this->fragments($request, $report));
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
        $created = DB::transaction(function () use ($request, $report, $type, $module, $afterId): ReportBlock|array {
            $setup = $this->lockList($request, $report);

            if (! $module->allowsMultiple() && $report->blocks->contains('type', $type)) {
                return ['type', $module->label().' is already on this report.'];
            }

            $after = null;
            if (is_string($afterId) && $afterId !== '') {
                $after = $report->blocks->find($afterId);
                if ($after === null) {
                    return ['after_block_id', 'That section is not on this report.'];
                }
            }

            // The defaults go by what's on screen, unsaved edits included.
            $shown = $setup->forDisplay($report);
            $this->applyDrafts($shown, $this->drafts($request));
            $attributes = $this->modules->makeBlock($type, ReportContext::fromReport($shown));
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

        return $this->respond($request, ['block_id' => $created->id] + $this->fragments($request, $report, ['list']), 'Section added');
    }

    public function duplicateBlock(Request $request, Agreement $agreement, Report $report, string $block): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $copy = DB::transaction(function () use ($request, $agreement, $report, $block): ReportBlock|string {
            $setup = $this->lockList($request, $report);
            $source = $report->blocks->findOrFail($block);
            $module = $this->moduleForAgreement($agreement, $source->type);
            if (! $module->allowsMultiple()) {
                return $module->label().' is already on this report.';
            }

            // The copy matches what's on screen, unsaved edits included.
            $shown = $setup->forDisplay($report);
            $this->applyDrafts($shown, $this->drafts($request));
            $config = $shown->blocks->findOrFail($source->id)->config;
            $refused = $this->refusedIssue($module, $config, ReportContext::fromReport($report));
            if ($refused !== null) {
                return $refused->title.'.';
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

        return $this->respond($request, ['block_id' => $copy->id] + $this->fragments($request, $report, ['list']), 'Section duplicated');
    }

    public function editBlock(Request $request, Agreement $agreement, Report $report, string $block): JsonResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        $setup = ReportSetup::decode($report, $request->input('setup')) ?? ReportSetup::fromReport($report);
        $shown = $setup->forDisplay($report);

        return response()->json($this->editorPayload($agreement, $shown, $shown->blocks->findOrFail($block)));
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

        $setup = ReportSetup::decode($report, $request->input('setup'));
        if (! $this->modules->has($block->type) || $setup?->contains($block->id) === false) {
            abort(404);
        }

        $saved = DB::transaction(function () use ($report, $block, $validated): bool|ReportIssue {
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
            $context = ReportContext::fromReport($report);
            $config = $this->postedConfig($block->refresh(), $validated['config'], $context);
            $refused = $this->refusedIssue($this->modules->get($block->type), $config, $context);
            if ($refused !== null) {
                return $refused;
            }

            $block->config = $config;
            $block->version = (int) $locked + 1;
            $block->save();
            $this->touchReport($report);

            return true;
        });
        if ($saved instanceof ReportIssue) {
            return $this->invalid($request, 'config.'.$saved->field, $saved->title.'.');
        }
        if (! $saved) {
            return $this->conflict($request, 'This section was changed in another tab or by someone else.');
        }

        $fragments = $this->fragments($request, $report, [$block->id], $block->id);
        $editor = $fragments['editor'];
        unset($fragments['editor']);

        return $this->respond($request, $editor + $fragments, 'Section saved');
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

        $matches = DB::transaction(function () use ($request, $report, $incoming): bool {
            $this->lockList($request, $report);
            $existingSorted = $report->blocks->modelKeys();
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

        return $this->respond($request, $this->fragments($request, $report, ['list']), 'Sections reordered');
    }

    public function destroyBlock(Request $request, Agreement $agreement, Report $report, string $block): JsonResponse|RedirectResponse
    {
        $this->scopedReport($agreement, $report);
        $this->authorize('update', $report);

        DB::transaction(function () use ($request, $report, $block): void {
            $this->lockList($request, $report);
            $target = $report->blocks->findOrFail($block);
            $target->delete();
            $report->blocks()->where('position', '>', $target->position)->decrement('position');
            $this->touchReport($report);
        });

        return $this->respond($request, $this->fragments($request, $report, ['list']), 'Section removed');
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

        // 303, so a script that follows the redirect opens the agreement instead of repeating the DELETE on it.
        return redirect()
            ->to(route('agreements.show', $agreement).'#reporting', 303)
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
        $locked = Report::query()->whereKey($report->getKey())->lockForUpdate()->firstOrFail();
        $report->setRawAttributes($locked->getAttributes(), true);

        return $report->version;
    }

    private function lockList(Request $request, Report $report): ReportSetup
    {
        $this->lockReport($report);
        $saved = ReportSetup::fromReport($report->load('blocks'));
        $setup = ReportSetup::decode($report, $request->input('setup')) ?? $saved;
        if (! $setup->sameList($saved)) {
            abort(response()->json([
                'message' => 'The section list changed. Refresh it first.',
                'conflict' => true,
                'list' => true,
            ], 409));
        }

        return $setup;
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
     * Why these section settings can't be saved, or null when they can.
     *
     * @param  array<string, mixed>  $saved
     */
    private function refusedIssue(ReportModule $module, array $saved, ReportContext $context): ?ReportIssue
    {
        $config = $module->sanitizeConfig($saved, $context);

        return array_find(
            $module->issues($saved, $config, $module->resolveData($config, $context), $context),
            fn (ReportIssue $issue): bool => $issue->refused,
        );
    }

    /** @return array<array-key, string> Section ids and their forms as query strings. */
    private function drafts(Request $request): array
    {
        $json = $request->input('drafts');
        $drafts = is_string($json) ? json_decode($json, true) : null;

        return is_array($drafts) ? array_filter($drafts, is_string(...)) : [];
    }

    /**
     * @param  array<array-key, string>  $drafts
     * @return array<string, ReportBlock> Originals for fingerprints, only where a draft was applied.
     */
    private function applyDrafts(Report $report, array $drafts): array
    {
        $originals = [];

        $context = ReportContext::fromReport($report);
        foreach ($report->blocks as $block) {
            $draft = $drafts[$block->id] ?? null;
            if ($draft === null || ! $this->modules->has($block->type)) {
                continue;
            }

            parse_str($draft, $fields);
            $config = $fields['config'] ?? null;
            $originals[$block->id] = clone $block;
            $block->config = $this->postedConfig($block, is_array($config) ? $config : [], $context);
        }

        return $originals;
    }

    private function touchReport(Report $report): void
    {
        $report->updated_by_user_id = $this->actor()->id;
        $report->touch();
        // Capture our own write before another editor can change the same section or list.
        $report->load('blocks');
    }

    /**
     * @param  list<string>  $take
     * @return array<string, mixed>
     */
    private function fragments(Request $request, Report $report, array $take = [], ?string $activeId = null, ?string $known = null): array
    {
        $log = (int) ActivityActionLog::query()->max('id');
        $saved = ReportSetup::fromReport($report);
        $viewer = ReportSetup::decode($report, $request->input('setup')) ?? $saved;
        $setup = $viewer->taking($saved, $take);
        $shown = $setup->forDisplay($report);
        $drafts = $this->drafts($request);
        $originals = $this->applyDrafts($shown, $drafts);
        $blocks = $this->renderer->resolveBlocks($shown);

        $latest = $blocks;
        if ($shown->revision() !== $report->revision() || $setup->settings !== $saved->settings) {
            $export = $saved->forDisplay($report);
            $outdated = array_flip($setup->outdated($saved));
            $this->applyDrafts($export, array_diff_key($drafts, $outdated));
            // Settings such as the period change every section. Otherwise only the outdated and added ones differ.
            $resolved = $setup->settings === $saved->settings ? array_diff_key(array_column($blocks, null, 'id'), $outdated) : [];
            $latest = $this->renderer->resolveBlocks($export, known: $resolved);
        }

        $live = $this->live($setup, $saved, $shown, $blocks, $report, $latest, $originals, $log);
        if ($known === $live['stamp']) {
            return ['unchanged' => true, 'stamp' => $known, 'log' => $log];
        }

        $active = $activeId === null ? null : $shown->blocks->find($activeId);
        $agreement = ReportContext::fromReport($shown)->agreement();

        $fragments = $live + [
            'setup' => $setup->encode(),
            'changes' => $this->changes($agreement, $request->integer('log', $log), $log),
            'activity_label' => $report->activityLabel(),
            'canvas_html' => view('reports.partials.canvas', [
                'report' => $shown,
                'blocks' => $blocks,
                'modules' => $blocks === [] ? $this->modules->forReportable($agreement) : [],
            ])->render(),
        ];
        if ($active !== null || $request->routeIs('agreements.report-builder.preview')) {
            $fragments['editor'] = $active === null ? null : $this->editorPayload($agreement, $shown, $active, $blocks);
        }

        return $fragments;
    }

    /**
     * @param  list<ResolvedBlock>  $blocks
     * @param  list<ResolvedBlock>  $latest
     * @param  array<string, ReportBlock>  $originals
     * @return array<string, mixed>
     */
    private function live(ReportSetup $setup, ReportSetup $saved, Report $shown, array $blocks, Report $report, array $latest, array $originals, int $log): array
    {
        $fingerprints = [];
        $canvas = [];
        foreach ($blocks as $block) {
            $id = $block['id'];
            $print = $this->fingerprint($shown, $block);
            $canvas[] = [$id, $print, $block['orientation'], $block['share_page']];
            $original = isset($originals[$id]) ? $this->renderer->resolveBlock($shown, $originals[$id]) : null;
            $fingerprints[$id] = $original === null ? $print : $this->fingerprint($shown, $original);
        }

        $data = [
            'outline_html' => view('reports.partials.outline', ['blocks' => $blocks])->render(),
            'export_html' => view('reports.partials.export-check', ['report' => $report, 'blocks' => $latest])->render(),
            'settings' => $setup->settings,
            'waiting' => $setup->waiting($saved, $blocks, $latest),
            'fingerprints' => (object) $fingerprints,
        ];

        // The printed sections plus layout, settings and outline cover the canvas without rendering it again on a poll.
        return $data + ['log' => $log, 'stamp' => hash('sha256', json_encode([$data, $canvas], JSON_THROW_ON_ERROR))];
    }

    /** @param  ResolvedBlock  $block */
    private function fingerprint(Report $report, array $block): string
    {
        $views = app(ViewFactory::class);
        $printView = $block['module']->printView();
        abort_unless($views->exists($printView), 404);

        $html = $views->make($printView, ['block' => $block, 'report' => $report])->render();
        foreach ($block['issues'] as $issue) {
            if ($issue->replacesPage) {
                $html .= "\n".$issue->title."\n".$issue->detail;
            }
        }

        return hash('sha256', $html);
    }

    /** @return list<string> */
    private function changes(Agreement $agreement, int $since, int $log): array
    {
        if ($since >= $log) {
            return [];
        }

        $activities = Activity::query()
            ->whereHas('agreements', fn (Builder $query) => $query->whereKey($agreement->id))
            ->whereIn('id', ActivityActionLog::query()->select('activity_id')->whereBetween('id', [$since + 1, $log]))
            ->with(['activityType', 'subActivity'])
            ->orderBy('id')
            ->get();

        $changes = [];
        foreach ($activities as $activity) {
            $date = $activity->engagement_date;
            $changes[] = $activity->classificationLabel().', '.$date->format($date->isCurrentYear() ? 'M j' : 'M j, Y').' was updated';
        }

        return $changes;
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
