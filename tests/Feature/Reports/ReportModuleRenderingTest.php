<?php

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\AgreementCertificationCandidate;
use App\Models\AgreementDeliverable;
use App\Models\CertificationCandidate;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Report;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Support\ViewErrorBag;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;

beforeEach(function () {
    view()->share('errors', new ViewErrorBag);
});

it('describes the title page, deliverable and grouped bullet modules for an agreement', function () {
    $agreement = Agreement::factory()->create();
    $organization = Organization::factory()->create();
    $registry = app(ReportModuleRegistry::class);

    expect($registry->all()->keys()->all())->toBe([
        'title_page',
        'deliverable',
        'custom_deliverable',
        'certification_progress',
        'contacts_by_provider',
        'strengths',
        'action_items',
        'contact_list',
        'contact_details',
    ]);

    $title = $registry->get('title_page');
    $deliverable = $registry->get('deliverable');
    $strengths = $registry->get('strengths');
    $actions = $registry->get('action_items');

    expect($title->label())->toBe('Title Page');
    expect($title->allowsMultiple())->toBeFalse();
    expect($title->orientation())->toBe('portrait');
    expect($title->icon())->toBe('bi-file-earmark-richtext');
    expect($deliverable->label())->toBe('Deliverable Progress');
    expect($deliverable->allowsMultiple())->toBeTrue();
    expect($deliverable->orientation())->toBe('portrait');
    expect($strengths->label())->toBe('Strengths');
    expect($strengths->description())->toBe('Bullet-point strengths grouped by System and involved programs.');
    expect($strengths->orientation())->toBe('portrait');
    expect($strengths->allowsMultiple())->toBeFalse();
    expect($strengths->icon())->toBe('bi-hand-thumbs-up');
    expect($actions->label())->toBe('Action Items');
    expect($actions->description())->toBe('Bullet-point action items grouped by System and involved programs.');
    expect($actions->orientation())->toBe('portrait');
    expect($actions->allowsMultiple())->toBeFalse();
    expect($actions->icon())->toBe('bi-list-check');

    foreach ([$title, $deliverable, $strengths, $actions] as $module) {
        expect($module->supports($agreement))->toBeTrue();
        expect($module->supports($organization))->toBeFalse();
    }
});

it('renders the title page, deliverable and grouped bullet modules to html and an mpdf document', function () {
    $report = publicationReport();

    $html = app(ReportPdfRenderer::class)->renderHtml($report);
    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report->fresh());

    expect($html)->toContain('Harbor Agreement')
        ->toContain('Technical Assistance &amp; Training Report')
        ->toContain('Riley Staff')
        ->toContain('Harbor Program<span class="section-meta__sep">&nbsp;&nbsp;|&nbsp;&nbsp;</span>Families<span class="section-meta__sep">')
        ->toContain('2 of 4 completions<')
        ->toContain('50%')
        ->toContain('Families are engaged')
        ->toContain('Schedule the next visit')
        ->not->toContain('UConn')
        ->not->toContain('Innovate Impact')
        ->not->toContain('bullet-pair')
        ->not->toContain('<header class="report-banner">');

    expect($binary)->toStartWith('%PDF');

    // mPDF writes text as UTF-16BE, so search each page's content stream for the encoded strings.
    $pdf = new PdfReader(new PdfParser(StreamReader::createByString($binary)));
    $strengths = mb_convert_encoding('Families are engaged', 'UTF-16BE', 'UTF-8');
    $actions = mb_convert_encoding('Schedule the next visit', 'UTF-16BE', 'UTF-8');
    $strengthsPage = null;
    $actionPage = null;
    for ($number = 1; $number <= $pdf->getPageCount(); $number++) {
        $stream = $pdf->getPage($number)->getContentStream();
        $strengthsPage ??= str_contains($stream, $strengths) ? $number : null;
        $actionPage ??= str_contains($stream, $actions) ? $number : null;
    }

    expect($strengthsPage)->not->toBeNull();
    expect($actionPage)->not->toBeNull()->not->toBe($strengthsPage);
});

it('keeps the report banner when the first page is not a title page', function () {
    $agreement = Agreement::factory()->create();
    $report = Report::factory()->forAgreement($agreement)->create([
        'title' => 'Body only',
    ]);
    $report->blocks()->create(['type' => 'deliverable', 'config' => []]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('<header class="report-banner">')->toContain('Body only');
});

it('renders drawer fields for the title page, deliverable and grouped bullet modules', function () {
    $report = publicationReport();
    $blocks = app(ReportPdfRenderer::class)->resolveBlocks($report);
    $html = [];

    foreach ($blocks as $block) {
        $html[$block['type']] = view($block['module']->editorView(), [
            'block' => $block,
            'report' => $report,
        ])->render();
    }

    expect($html['title_page'])->toContain('name="config[agreement_title]" value="" placeholder="Harbor Agreement"')
        ->toContain('name="config[people_heading]" value="" placeholder="National Coaches"')
        ->toContain('data-people-warning="No national coaches found for this report.')
        ->toContain('name="config[subtitle]" value="" placeholder="Technical Assistance &amp; Training Report"')
        ->toContain('name="config[people_source]"')
        ->toContain('data-inline-string-list')
        ->toContain('data-name="config[custom_people]"')
        ->toContain('data-inline-string-add')
        ->toContain('Add name')
        ->toContain('name="config[period_start]"')
        ->toContain('name="config[period_end]"')
        ->toContain('Report dates: May 1, 2026 – Jun 30, 2026')
        ->toContain('name="config[period_display]"')
        ->toContain('Full dates')
        ->toContain('Choose people')
        ->toContain('data-people-source')
        ->toContain('data-people-picker')
        ->toContain('name="config[selected_user_ids][]"')
        ->toContain('type="checkbox"')
        ->toContain('Listed after the people above.')
        ->not->toContain('Custom list')
        ->not->toContain('Currently shows')
        ->not->toContain('multiple')
        ->toContain('Show programs')
        ->not->toContain('Show program badges');
    expect($html['deliverable'])->toContain('name="config[deliverable_id]"')
        ->toContain('name="config[heading_override]" value="" placeholder="Coaching"')
        ->toContain('name="config[window_start]" value="2026-05-01"')
        ->toContain('name="config[window_end]" value="2026-06-30"')
        ->toContain('Default: May 1, 2026 – Jun 30, 2026')
        ->toContain('name="config[show_breakdown_rows]"');
    expect($html['strengths'])->toContain('data-grouped-bullets-editor')
        ->toContain('data-inline-string-list')
        ->toContain('data-group-template="system"')
        ->toContain('type="hidden" name="config[groups][0][label]" value="System"')
        ->toContain('aria-label="Remove System"')
        ->not->toContain('Group name')
        ->toContain('Add strength')
        ->toContain('aria-label="Remove Families are engaged"')
        ->toContain('bi-plus-lg')
        ->toContain('value="Families are engaged"')
        ->toContain('data-add-group="system"')
        ->not->toContain('Add action item');
    expect($html['action_items'])->toContain('Add action item')
        ->toContain('Schedule the next visit')
        ->not->toContain('Add strength');
});

it('prints a single empty state when no certificates, candidates or activity types are selected', function (string $type, string $field, string $message) {
    $report = publicationReport(withContactsAndCertification: true);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get($type);

    $config = $module->defaultConfig($context);
    unset($config[$field]);
    $saved = $module->sanitizeConfig($config, $context);
    $data = $module->resolveData($saved, $context);
    $html = view($module->printView(), ['block' => ['data' => $data], 'report' => $report])->render();

    expect($saved[$field])->toBe([]);
    expect($html)->toContain($module->label(), $message)->not->toContain('<table');
    expect($module->sanitizeConfig([$field => [999999]], $context)[$field])->toBe([]);
})->with([
    ['certification_progress', 'certificate_ids', 'No certificates selected.'],
    ['certification_progress', 'candidate_ids', 'No candidates selected.'],
    ['contacts_by_provider', 'activity_type_ids', 'No activity types selected.'],
]);

it('registers the report modules and starts the blocks that fit the agreement', function () {
    $registry = app(ReportModuleRegistry::class);

    expect($registry->all()->keys()->all())->toBe([
        'title_page',
        'deliverable',
        'custom_deliverable',
        'certification_progress',
        'contacts_by_provider',
        'strengths',
        'action_items',
        'contact_list',
        'contact_details',
    ]);

    $agreement = Agreement::factory()->create();
    $program = Program::factory()->create();
    $agreement->programs()->attach($program);
    AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['sort_order' => 2]);
    $sooner = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['sort_order' => 1]);
    AgreementDeliverable::factory()->for($agreement)->retired()->completionByContact()->create(['sort_order' => 0]);
    $candidate = CertificationCandidate::factory()->create();
    AgreementCertificationCandidate::factory()->create([
        'agreement_id' => $agreement->id,
        'certification_candidate_id' => $candidate->id,
    ]);
    $agreement->organizations()->attach(Organization::factory()->create()->id, ['payor_source' => false, 'recipient' => false]);
    Activity::factory()->hasAttached($agreement)->create();

    $blocks = $registry->starterBlocks(ReportContext::fromReport(reportForAgreement($agreement, annualDefaults: true)));

    expect(array_column($blocks, 'type'))->toBe([
        'title_page',
        'deliverable',
        'deliverable',
        'custom_deliverable',
        'certification_progress',
        'contacts_by_provider',
        'strengths',
        'action_items',
        'contact_list',
        'contact_details',
    ]);
    expect($blocks[1]['config']['deliverable_id'])->toBe($sooner->id);

    $bare = Agreement::factory()->create();
    $bareBlocks = $registry->starterBlocks(ReportContext::fromReport(reportForAgreement($bare, annualDefaults: true)));

    expect(array_column($bareBlocks, 'type'))->toBe([
        'title_page',
        'strengths',
        'action_items',
        'contact_list',
        'contact_details',
    ]);
});

it('renders the agreement modules to html and an mpdf document', function () {
    $report = publicationReport(withContactsAndCertification: true);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);
    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report->fresh());

    expect($html)->not->toContain('UConn')
        ->not->toContain('Innovate Impact')
        ->toContain('Batch Harbor Agreement')
        ->toContain('BATCH CERTIFICATE')
        ->toContain('Harbor Clinic')
        ->toContain('May 4, 2026')
        ->toContain('Harbor summary line')
        ->toContain('Families are engaged')
        ->toContain('Contact List')
        ->toContain('Contact Details');
    expect($binary)->toStartWith('%PDF');
});

it('renders drawer fields for the certification progress and contact modules', function () {
    $report = publicationReport(withContactsAndCertification: true);
    $html = [];

    foreach (app(ReportPdfRenderer::class)->resolveBlocks($report) as $block) {
        $html[$block['type']] = view($block['module']->editorView(), [
            'block' => $block,
            'report' => $report,
        ])->render();
    }

    expect($html['certification_progress'])->toContain('name="config[year]"')
        ->toContain('Candidates per row', 'All certificates', 'All candidates', 'data-checklist-all checked')
        ->toContain('name="config[heading]" value="" placeholder="Certification Progress"')
        ->toContain('name="config[candidates_per_page]"')
        ->toContain('name="config[certificate_ids][]"')
        ->toContain('name="config[candidate_ids][]"')
        ->toContain('Batch Certificate');
    expect($html['contacts_by_provider'])->toContain('name="config[activity_type_ids][]"')
        ->toContain('All activity types', 'Show cancelled column', 'Show end date column')
        ->toContain('name="config[include_cancelled_column]"')
        ->toContain('name="config[cancelled_column_label]"')
        ->toContain('name="config[show_end_date_column]"')
        ->toContain('name="config[end_date_column_sublabel]"')
        ->toContain('name="config[include_empty_organizations]"')
        ->toContain('name="config[organization_end_dates][');
    expect($html['contact_list'])->toContain('name="config[show_model_column]"')
        ->toContain('Show program model column')
        ->toContain('name="config[show_organizations]"');
    expect($html['contact_details'])->toContain('name="config[attendees_field_id]"')
        ->toContain('All additional logging fields')
        ->toContain('name="config[summary_field_id]"')
        ->toContain('name="config[extra_logging_field_ids][]"')
        ->toContain('name="config[include_internal_staff_in_attendees]"')
        ->toContain('Visit summary');
});
