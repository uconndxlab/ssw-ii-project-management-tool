<?php

use App\Enums\ReportFormat;
use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Models\Activity;
use App\Models\Agreement;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportRequest;
use App\Models\User;
use App\Policies\ReportPolicy;
use App\Policies\ReportRequestPolicy;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportExportService;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use InvalidArgumentException;
use LogicException;
use Spatie\LaravelPdf\Facades\Pdf;

beforeEach(function () {
    View::addNamespace('report-fixtures', base_path('tests/Fixtures/reports'));
});

it('stores a draft report on an agreement', function () {
    $author = User::factory()->create();
    $agreement = Agreement::factory()->create();

    $report = Report::factory()->forAgreement($agreement)->create([
        'title' => 'Q1',
        'status' => ReportStatus::Draft,
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'created_by_user_id' => $author->id,
        'updated_by_user_id' => $author->id,
    ]);
    $report->refresh();

    expect($report->status)->toBe(ReportStatus::Draft);
    expect($report->period_start?->toDateString())->toBe('2026-01-01');
    expect($report->period_end?->toDateString())->toBe('2026-03-31');
    expect($report->reportable?->is($agreement))->toBeTrue();
    expect($report->createdBy?->is($author))->toBeTrue();
    expect($agreement->reports()->whereKey($report->id)->exists())->toBeTrue();
});

it('normalizes saved blocks down to id, type, and config', function () {
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'blocks_json' => [
            'nope',
            ['config' => ['body' => 'Missing type']],
            ['id' => 'keep-me', 'type' => 'summary', 'config' => ['body' => 'Hi'], 'injected' => true],
            ['type' => 'notes', 'config' => ['body' => 'New']],
        ],
    ]);

    $blocks = $report->blocks();

    expect($blocks)->toHaveCount(2);
    expect($blocks[0])->toBe([
        'id' => 'keep-me',
        'type' => 'summary',
        'config' => ['body' => 'Hi'],
    ]);
    expect($blocks[1]['type'])->toBe('notes');
    expect($blocks[1]['id'])->toBeUuid();
    expect(array_keys($blocks[1]))->toBe(['id', 'type', 'config']);
});

it('keeps only the known report settings and casts them to bool', function () {
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'settings_json' => [
            'exclude_internal_only' => false,
            'exclude_cancelled' => 1,
            'exclude_not_yet_complete' => 0,
            'drop_tables' => true,
        ],
    ]);
    $defaults = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'settings_json' => null,
    ]);

    expect($report->effectiveSettings())->toBe([
        'exclude_internal_only' => false,
        'exclude_cancelled' => true,
        'exclude_not_yet_complete' => false,
    ]);
    expect($defaults->effectiveSettings())->toBe(Report::defaultSettings());
});

it('uses the earliest and latest completed external activity as the reporting period', function () {
    $agreement = Agreement::factory()->create();
    $other = Agreement::factory()->create();
    Activity::factory()->hasAttached($agreement)->onDate(Carbon::parse('2026-03-01'))->create();
    Activity::factory()->hasAttached($agreement)->onDate(Carbon::parse('2026-04-20'))->create();
    Activity::factory()->internalOnly()->hasAttached($agreement)->onDate(Carbon::parse('2026-01-02'))->create();
    Activity::factory()->cancelled()->hasAttached($agreement)->onDate(Carbon::parse('2026-06-01'))->create();
    Activity::factory()->notYetComplete()->hasAttached($agreement)->onDate(Carbon::parse('2026-02-01'))->create();
    Activity::factory()->hasAttached($other)->onDate(Carbon::parse('2025-12-01'))->create();

    [$start, $end] = Report::defaultReportingPeriodForAgreement($agreement);

    expect($start?->toDateString())->toBe('2026-03-01');
    expect($end?->toDateString())->toBe('2026-04-20');
});

it('falls back to every activity when none are reportable', function () {
    $agreement = Agreement::factory()->create();
    Activity::factory()->internalOnly()->hasAttached($agreement)->onDate(Carbon::parse('2026-01-05'))->create();
    Activity::factory()->cancelled()->hasAttached($agreement)->onDate(Carbon::parse('2026-03-09'))->create();

    [$start, $end] = Report::defaultReportingPeriodForAgreement($agreement);

    expect($start?->toDateString())->toBe('2026-01-05');
    expect($end?->toDateString())->toBe('2026-03-09');
});

it('falls back to the agreement start and extension end when it has no activities', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-06-30',
        'extension_end_date' => '2026-09-30',
    ]);

    [$start, $end] = Report::defaultReportingPeriodForAgreement($agreement);

    expect($start?->toDateString())->toBe('2026-01-01');
    expect($end?->toDateString())->toBe('2026-09-30');
});

it('limits the activity query to the agreement, period, and exclusion flags', function () {
    $agreement = Agreement::factory()->create();
    $other = Agreement::factory()->create();
    $report = Report::factory()->forAgreement($agreement)->create([
        'period_start' => '2026-02-01',
        'period_end' => '2026-02-28',
    ]);
    $boundaryStart = Activity::factory()->hasAttached($agreement)->onDate(Carbon::parse('2026-02-01'))->create();
    $shared = Activity::factory()->hasAttached($agreement)->hasAttached($other)->onDate(Carbon::parse('2026-02-10'))->create();
    $boundaryEnd = Activity::factory()->hasAttached($agreement)->onDate(Carbon::parse('2026-02-28'))->create();
    Activity::factory()->hasAttached($other)->onDate(Carbon::parse('2026-02-10'))->create();
    Activity::factory()->internalOnly()->hasAttached($agreement)->onDate(Carbon::parse('2026-02-10'))->create();
    Activity::factory()->cancelled()->hasAttached($agreement)->onDate(Carbon::parse('2026-02-10'))->create();
    Activity::factory()->notYetComplete()->hasAttached($agreement)->onDate(Carbon::parse('2026-02-10'))->create();
    Activity::factory()->hasAttached($agreement)->onDate(Carbon::parse('2026-01-15'))->create();
    Activity::factory()->hasAttached($agreement)->onDate(Carbon::parse('2026-03-02'))->create();

    $ids = ReportContext::fromReport($report)->baseActivitiesQuery()->pluck('id');

    expect($ids->all())->toHaveCount(3)->toContain($boundaryStart->id, $shared->id, $boundaryEnd->id);
});

it('lets a caller widen the activity query past the saved filters', function () {
    $agreement = Agreement::factory()->create();
    $report = Report::factory()->forAgreement($agreement)->create([
        'period_start' => '2026-02-01',
        'period_end' => '2026-02-28',
    ]);
    $internal = Activity::factory()->internalOnly()->hasAttached($agreement)->onDate(Carbon::parse('2026-01-15'))->create();

    $ids = ReportContext::fromReport($report)->baseActivitiesQuery(
        from: Carbon::parse('2026-01-01'),
        to: Carbon::parse('2026-01-31'),
        excludeInternalOnly: false,
        excludeCancelled: false,
        excludeNotYetComplete: false,
    )->pluck('id');

    expect($ids->all())->toBe([$internal->id]);
});

it('refuses to read an agreement from a report about something else', function () {
    $organization = Organization::factory()->create();
    $report = Report::factory()->create([
        'reportable_type' => $organization->getMorphClass(),
        'reportable_id' => $organization->id,
    ]);

    expect(fn () => ReportContext::fromReport($report)->agreement())->toThrow(LogicException::class);
});

it('lets only system admins manage a report', function (string $ability, bool $forReportable) {
    [, $program] = createProjectWithProgram();
    $agreement = Agreement::factory()->hasAttached($program)->create();
    $report = Report::factory()->forAgreement($agreement)->create();
    $admin = createSystemAdmin();
    $editor = createProgramAdmin($program);
    $policy = new ReportPolicy;
    $decide = function (User $user) use ($policy, $ability, $forReportable, $agreement, $report): bool {
        if ($forReportable) {
            return $policy->{$ability}($user, $agreement);
        }

        return $policy->{$ability}($user, $report);
    };

    expect($decide($admin))->toBeTrue();
    expect($decide($editor))->toBeFalse();
})->with([
    'view any' => ['viewAny', true],
    'view' => ['view', false],
    'create' => ['create', true],
    'update' => ['update', false],
    'delete' => ['delete', false],
    'export' => ['export', false],
    'duplicate' => ['duplicate', false],
]);

it('lets only system admins download or duplicate an export', function (string $ability) {
    [, $program] = createProjectWithProgram();
    $agreement = Agreement::factory()->hasAttached($program)->create();
    $request = ReportRequest::factory()->create(['agreement_id' => $agreement->id]);
    $policy = new ReportRequestPolicy;

    expect($policy->{$ability}(createSystemAdmin(), $request))->toBeTrue();
    expect($policy->{$ability}(createProgramAdmin($program), $request))->toBeFalse();
})->with(['download', 'duplicate']);

it('checks report access through the gate', function () {
    [, $program] = createProjectWithProgram();
    $agreement = Agreement::factory()->hasAttached($program)->create();
    $report = Report::factory()->forAgreement($agreement)->create();
    $request = ReportRequest::factory()->create(['agreement_id' => $agreement->id]);
    $admin = createSystemAdmin();
    $editor = createProgramAdmin($program);

    expect($editor->can('viewAny', [Report::class, $agreement]))->toBeFalse();
    expect($editor->can('export', $report))->toBeFalse();
    expect($editor->can('download', $request))->toBeFalse();
    expect($admin->can('viewAny', [Report::class, $agreement]))->toBeTrue();
    expect($admin->can('export', $report))->toBeTrue();
    expect($admin->can('download', $request))->toBeTrue();
});

it('builds starter blocks in registration order for modules that fit the record', function () {
    $registry = app(ReportModuleRegistry::class);
    $registry->register(new FoundationReportModule('zeta'));
    $registry->register(new FoundationReportModule('alpha', supportsAgreements: false));
    $registry->register(new FoundationReportModule('notes'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create();

    $blocks = $registry->starterBlocks(ReportContext::fromReport($report));

    expect(array_column($blocks, 'type'))->toBe([
        'title_page',
        'strengths',
        'action_items',
        'contact_list',
        'contact_details',
        'zeta',
        'notes',
    ]);
    $zeta = collect($blocks)->firstWhere('type', 'zeta');
    expect($zeta['id'])->toBeUuid();
    expect($zeta['config'])->toBe(['body' => 'Summary']);
    expect(app(ReportModuleRegistry::class)->has('zeta'))->toBeTrue();
});

it('sanitizes a new block and rejects an unknown module', function () {
    $registry = app(ReportModuleRegistry::class);
    $registry->register(new FoundationReportModule('summary'));
    $context = ReportContext::fromReport(Report::factory()->forAgreement(Agreement::factory()->create())->create());

    $block = $registry->makeBlock('summary', $context, ['body' => 'Hello', 'admin' => true]);

    expect($block['type'])->toBe('summary');
    expect($block['config'])->toBe(['body' => 'Hello']);
    expect($block['id'])->toBeUuid();
    expect(fn () => $registry->get('missing'))->toThrow(InvalidArgumentException::class);
});

it('resolves registered blocks and marks pdf rendering', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'blocks_json' => [
            ['id' => 'block-1', 'type' => 'summary', 'config' => ['body' => 'Hello']],
            ['id' => 'ghost', 'type' => 'ghost', 'config' => ['body' => 'GHOST-MARKER']],
        ],
    ]);
    $renderer = app(ReportPdfRenderer::class);

    $forPdf = $renderer->resolveBlocks($report, true);
    $forScreen = $renderer->resolveBlocks($report, false);

    expect($forPdf)->toHaveCount(1);
    expect($forPdf[0]['id'])->toBe('block-1');
    expect($forPdf[0]['data'])->toBe(['body' => 'Hello', 'pdf' => true]);
    expect($forScreen[0]['data']['pdf'])->toBeFalse();
});

it('escapes report text and lays out landscape pages', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', moduleOrientation: 'landscape'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => "<script>alert('xss')</script>",
        'blocks_json' => [
            ['id' => 'block-1', 'type' => 'summary', 'config' => ['body' => "<script>alert('xss')</script>"]],
            ['id' => 'ghost', 'type' => 'ghost', 'config' => ['body' => 'GHOST-MARKER']],
        ],
    ]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('&lt;script&gt;')->toContain('report-page--landscape');
    expect($html)->not->toContain('<script>')->not->toContain('GHOST-MARKER');
});

it('renders an mpdf document', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Printable',
        'blocks_json' => [
            ['id' => 'block-1', 'type' => 'summary', 'config' => ['body' => 'Hello']],
        ],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF');
});

it('renders mixed portrait and landscape pages with footers in mpdf without blank pages', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('portrait_block', moduleOrientation: 'portrait'));
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('landscape_block', moduleOrientation: 'landscape'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Orientation check',
        'blocks_json' => [
            ['id' => 'block-p', 'type' => 'portrait_block', 'config' => ['body' => 'Portrait body']],
            ['id' => 'block-l', 'type' => 'landscape_block', 'config' => ['body' => 'Landscape body']],
        ],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF')
        ->toContain('/MediaBox [0 0 612.000 792.000]')
        ->toContain('/MediaBox [0 0 792.000 612.000]')
        ->toContain('/Count 2');
});

it('counts the title page and leaves the footer off that page', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('portrait_block'));
    $agreement = Agreement::factory()->create(['name' => 'Footer Agreement']);
    $report = Report::factory()->forAgreement($agreement)->create([
        'title' => 'Footer check',
        'blocks_json' => [
            ['id' => 'block-title', 'type' => 'title_page', 'config' => []],
            ['id' => 'block-body', 'type' => 'portrait_block', 'config' => ['body' => 'Body after the cover']],
        ],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF')->toContain('/Count 2');
});

it('renders a pdf through the cloudflare driver with letter paper size for css page size support', function () {
    Pdf::fake();
    config(['reports.pdf_driver' => 'cloudflare']);
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Driver check',
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF');
    Pdf::assertSee('Driver check');
});

it('renders a pdf through gotenberg with preferCssPageSize enabled', function () {
    Http::fake([
        '*/forms/chromium/convert/html' => Http::response('%PDF-1.4 fake', 200),
    ]);
    config(['reports.pdf_driver' => 'gotenberg', 'laravel-pdf.gotenberg.url' => 'http://gotenberg.test:3000']);
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Gotenberg check',
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF');
    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'http://gotenberg.test:3000/forms/chromium/convert/html'
            && str_contains($request->body(), 'name="preferCssPageSize"')
            && str_contains($request->body(), 'Gotenberg check');
    });
});

it('rejects an unknown pdf driver', function () {
    config(['reports.pdf_driver' => 'nope']);
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create();

    expect(fn () => app(ReportPdfRenderer::class)->renderPdfBinary($report))
        ->toThrow(InvalidArgumentException::class);
});

it('stores an immutable pdf snapshot that survives the draft', function () {
    Storage::fake();
    $this->travelTo('2026-12-11 15:00:00');
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary'));
    $agreement = Agreement::factory()->create(['name' => 'Texas Agreement']);
    $actor = createSystemAdmin();
    $report = Report::factory()->forAgreement($agreement)->create([
        'title' => 'Texas Summary',
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'settings_json' => [
            'exclude_internal_only' => false,
            'exclude_cancelled' => true,
            'exclude_not_yet_complete' => true,
        ],
        'blocks_json' => [
            ['id' => 'block-1', 'type' => 'summary', 'config' => ['body' => 'Frozen']],
        ],
        'created_by_user_id' => $actor->id,
        'updated_by_user_id' => $actor->id,
    ]);

    $request = app(ReportExportService::class)->export($report, $actor);
    $report->update([
        'title' => 'Changed',
        'blocks_json' => [],
        'settings_json' => Report::defaultSettings(),
    ]);
    $request->refresh();

    expect($request->type)->toBe(ReportType::AgreementReport);
    expect($request->format)->toBe(ReportFormat::Pdf);
    expect($request->title)->toBe('Texas Summary');
    expect($request->user_name)->toBe($actor->name);
    expect($request->user_email)->toBe($actor->email);
    expect($request->original_filename)->toBe('texas-summary-2026-12-11.pdf');
    expect($request->snapshot_json)->toBe([
        'title' => 'Texas Summary',
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'settings' => [
            'exclude_internal_only' => false,
            'exclude_cancelled' => true,
            'exclude_not_yet_complete' => true,
        ],
        'blocks' => [
            ['id' => 'block-1', 'type' => 'summary', 'config' => ['body' => 'Frozen']],
        ],
    ]);
    expect($request->file_path)->toStartWith('agreement-reports/')->toEndWith('.pdf');
    Storage::assertExists($request->file_path);
    expect(Storage::get($request->file_path))->toStartWith('%PDF');

    $report->delete();
    $request->refresh();

    expect($request->report_id)->toBeNull();
    expect($request->snapshot_json['title'] ?? null)->toBe('Texas Summary');
    Storage::assertExists($request->file_path);
});

it('copies a draft onto a new report with fresh block ids', function () {
    $agreement = Agreement::factory()->create();
    $actor = createSystemAdmin();
    $source = Report::factory()->forAgreement($agreement)->create([
        'title' => 'Texas Summary',
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'settings_json' => ['exclude_cancelled' => false],
        'blocks_json' => [
            ['id' => 'block-1', 'type' => 'summary', 'config' => ['body' => 'Keep']],
            ['id' => 'block-2', 'type' => 'notes', 'config' => ['body' => 'Also']],
        ],
    ]);

    $copy = app(ReportExportService::class)->duplicateFromReport($source, $actor);
    $source->refresh();

    expect($copy->id)->not->toBe($source->id);
    expect($copy->title)->toBe('Texas Summary (1)');
    expect(app(ReportExportService::class)->duplicateFromReport($copy, $actor)->title)->toBe('Texas Summary (2)');
    expect($copy->status)->toBe(ReportStatus::Draft);
    expect($copy->reportable_id)->toBe($agreement->id);
    expect($copy->period_start?->toDateString())->toBe('2026-01-01');
    expect($copy->period_end?->toDateString())->toBe('2026-03-31');
    expect($copy->settings_json)->toBe(['exclude_cancelled' => false]);
    expect($copy->created_by_user_id)->toBe($actor->id);
    expect($copy->updated_by_user_id)->toBe($actor->id);
    expect(array_column($copy->blocks(), 'type'))->toBe(['summary', 'notes']);
    expect($copy->blocks()[0]['config'])->toBe(['body' => 'Keep']);
    expect($copy->blocks()[0]['id'])->toBeUuid()->not->toBe('block-1');
    expect($copy->blocks()[1]['id'])->toBeUuid()->not->toBe('block-2');
    expect($source->title)->toBe('Texas Summary');
    expect($source->blocks()[0]['id'])->toBe('block-1');
});

it('builds a draft from an export snapshot instead of the live report', function () {
    $agreement = Agreement::factory()->create();
    $actor = createSystemAdmin();
    $live = Report::factory()->forAgreement($agreement)->create([
        'title' => 'Changed live report',
        'blocks_json' => [
            ['id' => 'live-block', 'type' => 'other', 'config' => ['body' => 'Live']],
        ],
    ]);
    $request = ReportRequest::factory()->create([
        'agreement_id' => $agreement->id,
        'report_id' => $live->id,
        'snapshot_json' => [
            'title' => 'Quarterly',
            'period_start' => '2026-01-01',
            'period_end' => '2026-03-31',
            'settings' => [
                'exclude_internal_only' => false,
                'exclude_cancelled' => true,
                'exclude_not_yet_complete' => true,
                'injected' => true,
            ],
            'blocks' => [
                ['id' => 'block-1', 'type' => 'summary', 'config' => ['body' => 'Frozen'], 'injected' => true],
            ],
        ],
    ]);

    $copy = app(ReportExportService::class)->duplicateFromExport($request, $actor);

    expect($copy->title)->toBe('Quarterly (1)');
    expect($copy->status)->toBe(ReportStatus::Draft);
    expect($copy->reportable?->is($agreement))->toBeTrue();
    expect($copy->period_start?->toDateString())->toBe('2026-01-01');
    expect($copy->period_end?->toDateString())->toBe('2026-03-31');
    expect($copy->effectiveSettings())->toBe([
        'exclude_internal_only' => false,
        'exclude_cancelled' => true,
        'exclude_not_yet_complete' => true,
    ]);
    expect($copy->blocks()[0]['type'])->toBe('summary');
    expect($copy->blocks()[0]['config'])->toBe(['body' => 'Frozen']);
    expect($copy->blocks()[0]['id'])->toBeUuid()->not->toBe('block-1');
    expect(array_keys($copy->blocks()[0]))->toBe(['id', 'type', 'config']);
    expect($copy->created_by_user_id)->toBe($actor->id);
    expect($copy->updated_by_user_id)->toBe($actor->id);
    expect($live->fresh()?->title)->toBe('Changed live report');
});

final class FoundationReportModule implements ReportModule
{
    public function __construct(
        private readonly string $moduleKey,
        private readonly bool $supportsAgreements = true,
        private readonly string $moduleOrientation = 'portrait',
    ) {}

    public function key(): string
    {
        return $this->moduleKey;
    }

    public function label(): string
    {
        return 'Summary';
    }

    public function description(): string
    {
        return 'Stub module';
    }

    public function icon(): string
    {
        return 'document';
    }

    public function allowsMultiple(): bool
    {
        return false;
    }

    public function orientation(): string
    {
        return $this->moduleOrientation;
    }

    public function supports(Model $reportable): bool
    {
        return $this->supportsAgreements && $reportable instanceof Agreement;
    }

    public function defaultConfig(ReportContext $context): array
    {
        return ['body' => 'Summary'];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $body = $config['body'] ?? null;

        return [
            'body' => is_string($body) ? $body : 'Summary',
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $body = $config['body'] ?? null;

        return [
            'body' => is_string($body) ? $body : 'Summary',
            'pdf' => $context->isPdf,
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        return null;
    }

    public function printView(): string
    {
        return 'report-fixtures::stub-module';
    }

    public function editorView(): string
    {
        return 'report-fixtures::stub-module';
    }
}
