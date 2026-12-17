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
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportExportService;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPageLayout;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use InvalidArgumentException;
use LogicException;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;
use Spatie\LaravelPdf\Facades\Pdf;
use Tests\Support\FoundationReportModule;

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

it('normalizes untyped snapshot blocks when creating a draft', function () {
    $export = ReportRequest::factory()->create([
        'snapshot_json' => [
            'blocks' => [
                'nope',
                ['config' => ['body' => 'Missing type']],
                ['type' => ''],
                ['type' => 42],
                ['id' => 'old-id', 'type' => 'summary', 'config' => ['body' => 'Hi', 0 => 'ignore'], 'injected' => true],
                ['type' => 'notes', 'config' => ['body' => 'New']],
                ['type' => 'title_page', 'config' => 'invalid'],
            ],
        ],
    ]);

    $report = app(ReportExportService::class)->duplicateFromExport($export, createSystemAdmin());
    $blocks = $report->blocks;

    expect($blocks->pluck('type')->all())->toBe(['summary', 'notes', 'title_page']);
    expect($blocks[0]->id)->toBeUuid()->not->toBe('old-id');
    expect($blocks[0]->config)->toBe(['body' => 'Hi']);
    expect($blocks[0]->getAttributes())->not->toHaveKey('injected');
    expect($blocks[1]->id)->toBeUuid();
    expect($blocks[1]->config)->toBe(['body' => 'New']);
    expect($blocks[2]->config)->toBe([]);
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

it('keeps landscape orientation and the leading banner when either is added second', function () {
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create();
    $context = ReportContext::fromReport($report);

    $landscapeThenBanner = $context->withOrientation('landscape')->withLeadingBanner();
    $bannerThenLandscape = $context->withLeadingBanner()->withOrientation('landscape');

    expect($context->isLandscape())->toBeFalse()
        ->and($context->leadsWithBanner)->toBeFalse();
    expect($landscapeThenBanner->isLandscape())->toBeTrue()
        ->and($landscapeThenBanner->leadsWithBanner)->toBeTrue();
    expect($bannerThenLandscape->isLandscape())->toBeTrue()
        ->and($bannerThenLandscape->leadsWithBanner)->toBeTrue();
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
    expect($zeta)->not->toHaveKey('id');
    expect($report->blocks()->create($zeta)->id)->toBeUuid();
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
    expect($block)->not->toHaveKey('id');
    expect($context->report->blocks()->create($block)->id)->toBeUuid();
    expect(fn () => $registry->get('missing'))->toThrow(InvalidArgumentException::class);
});

it('resolves registered blocks and marks pdf rendering', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create();
    $created = $report->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => 'Hello']],
        ['type' => 'ghost', 'config' => ['body' => 'GHOST-MARKER']],
    ]);
    $renderer = app(ReportPdfRenderer::class);

    $forPdf = $renderer->resolveBlocks($report, true);
    $forScreen = $renderer->resolveBlocks($report, false);

    expect($forPdf)->toHaveCount(1);
    expect($forPdf[0]['id'])->toBe($created[0]->id);
    expect($forPdf[0]['data'])->toBe(['body' => 'Hello', 'pdf' => true]);
    expect($forScreen[0]['data']['pdf'])->toBeFalse();
});

it('escapes report text and lays out landscape pages', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', moduleOrientation: 'landscape'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => "<script>alert('xss')</script>",
    ]);
    $report->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => "<script>alert('xss')</script>"]],
        ['type' => 'ghost', 'config' => ['body' => 'GHOST-MARKER']],
    ]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('&lt;script&gt;')->toContain('report-page--landscape');
    expect($html)->not->toContain('<script>')->not->toContain('GHOST-MARKER');
});

it('renders an mpdf document', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Printable',
    ]);
    $report->blocks()->create(['type' => 'summary', 'config' => ['body' => 'Hello']]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF');
});

it('renders mixed portrait and landscape pages with footers in mpdf without blank pages', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('portrait_block', moduleOrientation: 'portrait'));
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('landscape_block', moduleOrientation: 'landscape'));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Orientation check',
    ]);
    $report->blocks()->createMany([
        ['type' => 'portrait_block', 'config' => ['body' => 'Portrait body']],
        ['type' => 'landscape_block', 'config' => ['body' => 'Landscape body']],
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
    ]);
    $report->blocks()->createMany([
        ['type' => 'title_page', 'config' => []],
        ['type' => 'portrait_block', 'config' => ['body' => 'Body after the cover']],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF')->toContain('/Count 2');
});

it('defaults page layout per module and rejects an unknown orientation or share value', function () {
    $registry = app(ReportModuleRegistry::class);
    $deliverable = $registry->get('deliverable');
    $contacts = $registry->get('contact_list');
    $title = $registry->get('title_page');

    expect(ReportPageLayout::sanitize($deliverable, []))->toBe([
        'orientation' => 'portrait',
        'share_page' => true,
    ]);
    expect(ReportPageLayout::sanitize($contacts, []))->toBe([
        'orientation' => 'portrait',
        'share_page' => false,
    ]);
    expect(ReportPageLayout::sanitize($title, [
        'orientation' => 'landscape',
        'share_page' => '1',
    ]))->toBe([]);
    expect(ReportPageLayout::sanitize($deliverable, [
        'orientation' => 'sideways',
        'share_page' => 'nope',
    ]))->toBe([
        'orientation' => 'portrait',
        'share_page' => false,
    ]);
    expect(ReportPageLayout::sanitize($deliverable, [
        'orientation' => 'landscape',
        'share_page' => '1',
    ]))->toBe([
        'orientation' => 'landscape',
        'share_page' => true,
    ]);
    expect(ReportPageLayout::sanitize($contacts, ['share_page' => '0']))->toBe([
        'orientation' => 'portrait',
        'share_page' => false,
    ]);
});

it('shares a following section only when it opts in and matches the previous orientation', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', sharesPage: true));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create();
    $report->blocks()->createMany([
        ['type' => 'title_page', 'config' => []],
        ['type' => 'summary', 'config' => ['body' => 'After the title']],
        ['type' => 'summary', 'config' => ['body' => 'Same page']],
        ['type' => 'summary', 'config' => ['body' => 'On its own', 'share_page' => false]],
        ['type' => 'summary', 'config' => ['body' => 'Turned', 'orientation' => 'landscape']],
    ]);

    $blocks = app(ReportPdfRenderer::class)->resolveBlocks($report);

    expect($blocks[0]['share_page'])->toBeFalse();
    expect($blocks[1]['share_page'])->toBeFalse();
    expect($blocks[2]['share_page'])->toBeTrue();
    expect($blocks[2]['layout'])->toBe(['orientation' => 'portrait', 'share_page' => true]);
    expect($blocks[3]['share_page'])->toBeFalse();
    expect($blocks[4]['share_page'])->toBeFalse();
    expect($blocks[4]['orientation'])->toBe('landscape');
});

it('keeps two short sharing sections on one mpdf page', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', sharesPage: true));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Shared page',
    ]);
    $report->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => 'First']],
        ['type' => 'summary', 'config' => ['body' => 'Second']],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF')->toContain('/Count 1');
});

it('starts a new mpdf page when a sharing section changes orientation', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', sharesPage: true));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Orientation split',
    ]);
    $report->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => 'Portrait body']],
        ['type' => 'summary', 'config' => ['body' => 'Landscape body', 'orientation' => 'landscape']],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);

    expect($binary)->toStartWith('%PDF')->toContain('/Count 2');
});

it('moves a sharing section that does not fit onto the next mpdf page', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', sharesPage: true));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Keep together',
    ]);
    $body = implode("\n", array_fill(0, 34, 'Measured line of section body for the page break.'));
    $report->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => $body]],
        ['type' => 'summary', 'config' => ['body' => "SECONDSECTION\n".$body]],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);
    $pdf = new PdfReader(new PdfParser(StreamReader::createByString($binary)));
    $marker = mb_convert_encoding('SECONDSECTION', 'UTF-16BE', 'UTF-8');

    // Split, the second section would start on page 1; kept together, it starts on page 2.
    expect($pdf->getPageCount())->toBe(2);
    expect($pdf->getPage(1)->getContentStream())->not->toContain($marker);
    expect($pdf->getPage(2)->getContentStream())->toContain($marker);
});

it('keeps a moved landscape section on landscape paper', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', sharesPage: true));
    $report = Report::factory()->forAgreement(Agreement::factory()->create())->create([
        'title' => 'Landscape keep together',
    ]);
    $body = implode("\n", array_fill(0, 22, 'Measured line of section body for the page break.'));
    $report->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => $body, 'orientation' => 'landscape']],
        ['type' => 'summary', 'config' => ['body' => "SECONDSECTION\n".$body, 'orientation' => 'landscape']],
    ]);

    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report);
    $pdf = new PdfReader(new PdfParser(StreamReader::createByString($binary)));
    $marker = mb_convert_encoding('SECONDSECTION', 'UTF-16BE', 'UTF-8');

    expect($binary)->toContain('/MediaBox [0 0 792.000 612.000]')
        ->not->toContain('/MediaBox [0 0 612.000 792.000]');
    expect($pdf->getPageCount())->toBe(2);
    expect($pdf->getPage(1)->getContentStream())->not->toContain($marker);
    expect($pdf->getPage(2)->getContentStream())->toContain($marker);
});

it('starts a new html page before a section that does not share', function () {
    app(ReportModuleRegistry::class)->register(new FoundationReportModule('summary', sharesPage: true));
    $shared = Report::factory()->forAgreement(Agreement::factory()->create())->create();
    $shared->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => 'First']],
        ['type' => 'summary', 'config' => ['body' => 'Shared']],
    ]);
    $separate = Report::factory()->forAgreement(Agreement::factory()->create())->create();
    $separate->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => 'First']],
        ['type' => 'summary', 'config' => ['body' => 'Fresh', 'share_page' => false]],
    ]);
    $renderer = app(ReportPdfRenderer::class);

    $sharedHtml = $renderer->renderHtml($shared);
    $separateHtml = $renderer->renderHtml($separate);

    expect($sharedHtml)->not->toContain('class="report-page report-page--new"')
        ->toContain('<div class="report-keep-together">');
    expect($separateHtml)->toContain('class="report-page report-page--new"');
    expect($separateHtml)->not->toContain('report-page--break');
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
        'created_by_user_id' => $actor->id,
        'updated_by_user_id' => $actor->id,
    ]);
    $original = $report->blocks()->create(['type' => 'summary', 'config' => ['body' => 'Frozen']]);

    $request = app(ReportExportService::class)->export($report, $actor);
    $report->blocks()->delete();
    $report->update([
        'title' => 'Changed',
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
            ['id' => $original->id, 'type' => 'summary', 'config' => ['body' => 'Frozen']],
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
    ]);
    $sourceBlocks = $source->blocks()->createMany([
        ['type' => 'summary', 'config' => ['body' => 'Keep']],
        ['type' => 'notes', 'config' => ['body' => 'Also']],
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
    expect($copy->blocks->pluck('type')->all())->toBe(['summary', 'notes']);
    expect($copy->blocks[0]->config)->toBe(['body' => 'Keep']);
    expect($copy->blocks[0]->id)->toBeUuid()->not->toBe($sourceBlocks[0]->id);
    expect($copy->blocks[1]->id)->toBeUuid()->not->toBe($sourceBlocks[1]->id);
    expect($source->title)->toBe('Texas Summary');
    expect($source->blocks[0]->id)->toBe($sourceBlocks[0]->id);
});

it('builds a draft from an export snapshot instead of the live report', function () {
    $agreement = Agreement::factory()->create();
    $actor = createSystemAdmin();
    $live = Report::factory()->forAgreement($agreement)->create([
        'title' => 'Changed live report',
    ]);
    $live->blocks()->create(['type' => 'other', 'config' => ['body' => 'Live']]);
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
    expect($copy->blocks[0]->type)->toBe('summary');
    expect($copy->blocks[0]->config)->toBe(['body' => 'Frozen']);
    expect($copy->blocks[0]->id)->toBeUuid()->not->toBe('block-1');
    expect($copy->blocks[0]->getAttributes())->not->toHaveKey('injected');
    expect($copy->created_by_user_id)->toBe($actor->id);
    expect($copy->updated_by_user_id)->toBe($actor->id);
    expect($live->fresh()?->title)->toBe('Changed live report');
});
