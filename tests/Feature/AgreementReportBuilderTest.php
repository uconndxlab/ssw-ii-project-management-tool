<?php

use App\Enums\ReportFormat;
use App\Enums\ReportType;
use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementDeliverable;
use App\Models\ContactFamily;
use App\Models\Report;
use App\Models\ReportBlock;
use App\Models\ReportRequest;
use App\Models\SubActivity;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPageSplitter;
use App\Support\Reports\ReportPdfRenderer;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mpdf\MpdfException;

beforeEach(function () {
    $this->agreement = Agreement::factory()->create([
        'name' => 'Texas Agreement',
        'start_date' => '2026-01-01',
        'end_date' => '2026-06-30',
    ]);
    $this->admin = createSystemAdmin();
    $this->report = Report::factory()->forAgreement($this->agreement)->create([
        'title' => 'Texas Summary',
        'period_start' => '2026-01-01',
        'period_end' => '2026-03-31',
        'created_by_user_id' => $this->admin->id,
        'updated_by_user_id' => $this->admin->id,
    ]);
    $this->titleBlock = ReportBlock::factory()->for($this->report)->create();
});

it('sends guests to sign in', function () {
    $this->get(route('agreements.report-builder.edit', [$this->agreement, $this->report]))
        ->assertRedirect(route('login'));
});

it('refuses report builder routes to a program admin', function (string $method, string $name) {
    [, $program] = createProjectWithProgram();
    $agreement = Agreement::factory()->hasAttached($program)->create();
    $report = Report::factory()->forAgreement($agreement)->create();
    $block = ReportBlock::factory()->for($report)->create();
    $export = ReportRequest::factory()->create([
        'agreement_id' => $agreement->id,
        'type' => ReportType::AgreementReport,
        'format' => ReportFormat::Pdf,
        'file_path' => 'agreement-reports/x.pdf',
    ]);
    $url = match ($name) {
        'agreements.report-builder.index', 'agreements.report-builder.store' => route($name, $agreement),
        'agreements.reports.download', 'agreements.reports.copy' => route($name, [$agreement, $export]),
        'agreements.report-builder.blocks.edit',
        'agreements.report-builder.blocks.duplicate',
        'agreements.report-builder.blocks.update',
        'agreements.report-builder.blocks.destroy' => route($name, [$agreement, $report, $block]),
        default => route($name, [$agreement, $report]),
    };

    $data = match ($method) {
        'PATCH' => ['version' => $report->refresh()->version],
        'PUT' => ['version' => $block->refresh()->version],
        default => [],
    };

    $this->actingAs(createProgramAdmin($program))->call($method, $url, $data)->assertForbidden();
})->with([
    ['GET', 'agreements.report-builder.index'],
    ['POST', 'agreements.report-builder.store'],
    ['GET', 'agreements.report-builder.edit'],
    ['PATCH', 'agreements.report-builder.update'],
    ['POST', 'agreements.report-builder.preview'],
    ['POST', 'agreements.report-builder.blocks.store'],
    ['POST', 'agreements.report-builder.blocks.duplicate'],
    ['GET', 'agreements.report-builder.blocks.edit'],
    ['POST', 'agreements.report-builder.blocks.edit'],
    ['PUT', 'agreements.report-builder.blocks.update'],
    ['POST', 'agreements.report-builder.blocks.reorder'],
    ['DELETE', 'agreements.report-builder.blocks.destroy'],
    ['POST', 'agreements.report-builder.duplicate'],
    ['DELETE', 'agreements.report-builder.destroy'],
    ['POST', 'agreements.report-builder.export'],
    ['GET', 'agreements.reports.download'],
    ['POST', 'agreements.reports.copy'],
]);

it('offers the agreement defaults without creating a report on the reporting tab', function () {
    Activity::factory()->hasAttached($this->agreement)->create();

    $html = $this->actingAs($this->admin)
        ->get(route('agreements.show', $this->agreement))
        ->assertOk()
        ->assertSee('data-bs-target="#report-new-modal"', false)
        ->assertSee('action="'.route('agreements.report-builder.store', $this->agreement).'"', false)
        ->assertSee('Start building')
        ->assertSee('All sections')
        ->getContent();

    $this->assertDatabaseCount('reports', 1);
    $modal = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('report-new-modal');
    expect($modal->hasAttribute('data-open-on-load'))->toBeFalse();
    expect($modal->querySelector('[name="title"]')->getAttribute('value'))->toBe('Texas Agreement');
    expect($modal->querySelector('[name="period_start"]')->getAttribute('value'))->toBe('2026-01-01');
    expect($modal->querySelector('[name="period_end"]')->getAttribute('value'))->toBe('2026-06-30');
    expect($modal->querySelectorAll('[role="switch"]:not([checked])'))->toHaveCount(3);

    $sections = [];
    foreach ($modal->querySelectorAll('[name="sections[]"]') as $option) {
        $sections[$option->getAttribute('value')] = $option->hasAttribute('checked');
    }
    expect($sections)->toBe([
        'title_page' => true,
        'custom_deliverable' => false,
        'strengths' => true,
        'action_items' => true,
        'contact_list' => true,
        'contact_details' => true,
    ]);
});

it('starts a blank draft when no sections are checked', function () {
    $response = $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.store', $this->agreement), ['title' => 'Blank report']);

    $draft = $this->agreement->reports()->whereKeyNot($this->report->id)->sole();
    $url = route('agreements.report-builder.edit', [$this->agreement, $draft]);
    $response->assertRedirect($url);
    expect($draft->blocks)->toBeEmpty();
    expect($draft->created_by_user_id)->toBe($this->admin->id);

    $this->get($url)
        ->assertOk()
        ->assertDontSee('data-open-on-load', false)
        ->assertDontSee('name="sections[]"', false)
        ->assertSee('This report is empty')
        ->assertSee('Add sections one at a time.')
        ->assertSee('Add a section')
        ->assertSee('data-export-button disabled', false);
});

it('creates only the selected sections in registry order and opens the builder', function () {
    $response = $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.store', $this->agreement), [
            'title' => 'Winter report',
            'period_start' => '2026-02-01',
            'period_end' => '2026-02-28',
            'sections' => ['contact_list', 'strengths'],
            'settings' => [
                'include_internal_only' => '1',
                'include_cancelled' => '0',
                'include_not_yet_complete' => '1',
            ],
        ]);

    $draft = $this->agreement->reports()->whereKeyNot($this->report->id)->sole();
    $response->assertRedirect(route('agreements.report-builder.edit', [$this->agreement, $draft]));
    expect($draft->title)->toBe('Winter report');
    expect($draft->period_start?->toDateString())->toBe('2026-02-01');
    expect($draft->period_end?->toDateString())->toBe('2026-02-28');
    expect($draft->effectiveSettings())->toBe([
        'exclude_internal_only' => false,
        'exclude_cancelled' => true,
        'exclude_not_yet_complete' => false,
    ]);
    expect($draft->blocks->pluck('type')->all())->toBe(['strengths', 'contact_list']);
});

it('reopens the new report modal with the submitted values and no draft for an invalid period', function () {
    $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.store', $this->agreement), [
            'title' => 'Winter report',
            'period_start' => '2026-03-01',
            'period_end' => '2026-02-28',
        ])
        ->assertRedirect(route('agreements.show', $this->agreement).'#reporting')
        ->assertSessionHasErrors(['period_end' => 'The period end must be on or after the period start.']);

    $this->assertDatabaseCount('reports', 1);
    $this->get(route('agreements.show', $this->agreement))
        ->assertOk()
        ->assertSee('data-open-on-load', false)
        ->assertSee('The period end must be on or after the period start.')
        ->assertSee('value="Winter report"', false)
        ->assertSee('0 of 5');
});

it('keeps the ticked sections and switches when the new report modal reopens', function () {
    $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.store', $this->agreement), [
            'title' => 'Winter report',
            'period_start' => '2026-03-01',
            'period_end' => '2026-02-28',
            'sections' => ['strengths'],
            'settings' => ['include_cancelled' => '1'],
        ])
        ->assertSessionHasErrors('period_end');

    $html = $this->get(route('agreements.show', $this->agreement))->assertOk()->getContent();
    $modal = HTMLDocument::createFromString($html, LIBXML_NOERROR)->getElementById('report-new-modal');
    $checked = [];
    foreach ($modal->querySelectorAll('[name="sections[]"]') as $option) {
        if ($option->hasAttribute('checked')) {
            $checked[] = $option->getAttribute('value');
        }
    }
    expect($checked)->toBe(['strengths']);
    expect($modal->querySelector('[role="switch"][name="settings[include_cancelled]"]')->hasAttribute('checked'))->toBeTrue();
    expect($modal->querySelector('[role="switch"][name="settings[include_internal_only]"]')->hasAttribute('checked'))->toBeFalse();
});

it('shows the error instead of failing when a new report field is submitted as an array', function () {
    $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.store', $this->agreement), ['title' => ['Winter']])
        ->assertSessionHasErrors('title');

    $this->get(route('agreements.show', $this->agreement))
        ->assertOk()
        ->assertSee('data-open-on-load', false)
        ->assertSee('value="Texas Agreement"', false);
    $this->assertDatabaseCount('reports', 1);
});

it('has no endpoint for adding the standard set to an existing draft', function () {
    $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.edit', [$this->agreement, $this->report]).'/starter')
        ->assertNotFound();
});

it('renders the builder toolbar, outline actions, and paper', function () {
    ReportBlock::factory()->for($this->report)->count(3)->create(['type' => 'deliverable']);

    $response = $this->actingAs($this->admin)
        ->get(route('agreements.report-builder.edit', [$this->agreement, $this->report]));

    $response
        ->assertOk()
        ->assertSee('data-builder-toolbar', false)
        ->assertSee('aria-label="Back to Texas Agreement"', false)
        ->assertSee(route('agreements.show', $this->agreement).'#reporting', false)
        ->assertSee('data-report-builder', false)
        ->assertSee('data-page-geometry=\'{"portrait":{"widthMm":215.9,"printableMm":247.4}', false)
        ->assertSee('app-rail-hidden', false)
        ->assertSee('data-builder-title', false)
        ->assertDontSee('data-builder-period', false)
        ->assertDontSee('aria-label="Breadcrumb"', false)
        ->assertSee('Add section')
        ->assertSee('aria-label="Pin sections open"', false)
        ->assertSee('aria-label="Pages and zoom"', false)
        ->assertSee('data-page-input', false)
        ->assertSee('Fit width')
        ->assertSee('aria-label="Report settings"', false)
        ->assertSee('Export PDF')
        ->assertSeeInOrder(['data-export-dialog', 'Export Texas Summary', 'Saved', '0 exports', 'Each export is saved with the agreement', 'data-export-form', 'data-export-submit'], false)
        ->assertSee('All changes saved')
        ->assertSee('aria-label="Section actions for Title Page', false)
        ->assertSee('aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"', false)
        ->assertDontSee('data-move-up', false)
        ->assertSee('aria-label="Duplicate Deliverable Progress', false)
        ->assertDontSee('aria-label="Duplicate Title Page', false)
        ->assertSee('aria-label="Insert after Title Page', false)
        ->assertSee('aria-label="Remove Title Page', false)
        ->assertSee('3 in report', false)
        ->assertSeeInOrder(['data-save-all', 'data-discard-section', 'data-save-section'], false)
        ->assertSee('data-canvas-block="'.$this->titleBlock->id.'"', false)
        ->assertSee('data-paper-label', false)
        ->assertSee('data-outline-item="'.$this->titleBlock->id.'"', false)
        ->assertSee('report-outline-grip', false)
        ->assertSee('bi-grip-vertical', false)
        ->assertSee('id="report-block-drawer"', false)
        ->assertSee('form-drawer--dock', false)
        ->assertSee('id="report-settings-modal"', false)
        ->assertSee('Save settings')
        ->assertSee('Include internal-only activities')
        ->assertSee('Include cancelled activities')
        ->assertSee('Include activities that are not yet complete')
        ->assertDontSee('data-open-on-load', false)
        ->assertDontSee('Set up this report')
        ->assertDontSee('Save section', false)
        ->assertDontSee('data-drag-handle', false)
        ->assertDontSee('data-export-button disabled', false);
});

it('says the report is not exported yet and gives the year of a past edit in the toolbar', function () {
    $this->report->forceFill(['updated_at' => '2026-12-09 12:00:00'])->saveQuietly();
    $this->travelTo('2027-01-05 12:00:00');

    $this->actingAs($this->admin)
        ->get(route('agreements.report-builder.edit', [$this->agreement, $this->report]))
        ->assertOk()
        ->assertSee('data-builder-activity>0 exports · Edited Dec 9, 2026<', false);
});

it('shows the latest export date and the new edit date after a section is added', function () {
    ReportRequest::factory()->for($this->agreement)->for($this->report)->create(['created_at' => '2026-12-01 12:00:00']);
    ReportRequest::factory()->for($this->agreement)->for($this->report)->create(['created_at' => '2026-12-03 12:00:00']);
    $this->travelTo('2026-12-09 12:00:00');

    $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), ['type' => 'deliverable'])
        ->assertOk()
        ->assertJsonPath('activity_label', '2 exports, last Dec 3 · Edited Dec 9');
});

it('returns the new edit date when report settings or a section are saved', function () {
    $this->travelTo('2026-12-09 12:00:00');
    $this->actingAs($this->admin);

    $this->patchJson(route('agreements.report-builder.update', [$this->agreement, $this->report]), [
        'version' => $this->report->fresh()->version,
        'title' => 'Texas Summary',
    ])->assertOk()->assertJsonPath('activity_label', '0 exports · Edited Dec 9');

    $this->travelTo('2026-12-10 12:00:00');

    $this->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $this->titleBlock]), [
        'version' => $this->titleBlock->fresh()->version,
        'config' => [],
    ])->assertOk()->assertJsonPath('activity_label', '0 exports · Edited Dec 10');
});

it('offers the custom deliverable table only from the Deliverable Progress flyout', function () {
    ReportBlock::factory()->for($this->report)->create(['type' => 'deliverable']);
    ReportBlock::factory()->for($this->report)->create(['type' => 'custom_deliverable']);

    $html = $this->actingAs($this->admin)
        ->get(route('agreements.report-builder.edit', [$this->agreement, $this->report]))
        ->assertOk()
        ->getContent();

    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $flyout = $document->querySelector('.report-add-menu [data-add-flyout]');
    expect($flyout?->getAttribute('data-add-block-type'))->toBe('deliverable');
    expect($flyout?->textContent)->toContain('· 2 in report');
    expect($document->querySelector('.report-add-menu [data-add-block-type="custom_deliverable"]'))->toBeNull();
    $choices = $document->querySelectorAll('[data-add-flyout-menu] [data-add-block-type]');
    expect(array_map(fn ($button): string => trim($button->textContent), iterator_to_array($choices)))->toBe(['One deliverable', 'Custom deliverable table']);
    expect(array_map(fn ($button): ?string => $button->getAttribute('data-add-block-type'), iterator_to_array($choices)))->toBe(['deliverable', 'custom_deliverable']);
});

it('hides a draft that belongs to another agreement', function () {
    $other = Agreement::factory()->create();

    $this->actingAs($this->admin)
        ->get(route('agreements.report-builder.edit', [$other, $this->report]))
        ->assertNotFound();

    $this->actingAs($this->admin)
        ->patchJson(route('agreements.report-builder.update', [$other, $this->report]), [
            'version' => $this->report->refresh()->version,
            'title' => 'Stolen',
        ])
        ->assertNotFound();

    expect($this->report->fresh()->title)->toBe('Texas Summary');
});

it('rejects a non numeric report id before it reaches the database', function () {
    $this->actingAs($this->admin)
        ->get('/agreements/'.$this->agreement->id.'/report-builder/nope')
        ->assertNotFound();
});

it('saves report settings and refreshes the paper and open section defaults', function () {
    $this->titleBlock->forceFill(['version' => 4])->save();

    $response = $this->actingAs($this->admin)->patchJson(route('agreements.report-builder.update', [$this->agreement, $this->report]), [
        'version' => $this->report->refresh()->version,
        'title' => 'Winter report',
        'period_start' => '2026-02-01',
        'period_end' => '2026-02-28',
        'active_block_id' => $this->titleBlock->id,
        'settings' => [
            'include_internal_only' => true,
            'include_cancelled' => true,
            'include_not_yet_complete' => false,
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('version', 2)
        ->assertJsonPath('editor_version', 4)
        ->assertJsonPath('title', 'Winter report')
        ->assertJsonStructure(['outline_html', 'canvas_html']);
    expect($response->json('editor_html'))->toContain('data-default-value="2026-02-01"', 'data-default-value="2026-02-28"');

    $this->report->refresh();
    expect($this->report->version)->toBe(2);
    expect($this->report->title)->toBe('Winter report');
    expect($this->report->blocks->modelKeys())->toBe([$this->titleBlock->id]);
    expect($this->report->period_start?->toDateString())->toBe('2026-02-01');
    expect($this->report->periodLabel())->toBe('February 1, 2026 to February 28, 2026');
    expect($this->report->updated_by_user_id)->toBe($this->admin->id);
    expect($this->report->effectiveSettings())->toBe([
        'exclude_internal_only' => false,
        'exclude_cancelled' => false,
        'exclude_not_yet_complete' => true,
    ]);
});

it('returns 409 for stale settings without changing the report', function () {
    $this->report->blocks()->delete();
    $this->report->version = 2;
    $this->report->save();

    $this->actingAs($this->admin)->patchJson(route('agreements.report-builder.update', [$this->agreement, $this->report]), [
        'version' => 1,
        'title' => 'Stale title',
        'period_start' => '2026-04-01',
        'period_end' => '2026-06-30',
    ])->assertConflict()->assertExactJson([
        'message' => 'The report settings were changed in another tab or by someone else.',
        'conflict' => true,
    ]);

    $this->report->refresh();
    expect($this->report->title)->toBe('Texas Summary');
    expect($this->report->period_start?->toDateString())->toBe('2026-01-01');
    expect($this->report->period_end?->toDateString())->toBe('2026-03-31');
    expect($this->report->version)->toBe(2);
    expect($this->report->blocks)->toBeEmpty();
});

it('returns 422 when saving report settings without a version', function () {
    $this->actingAs($this->admin)->patchJson(route('agreements.report-builder.update', [$this->agreement, $this->report]), [
        'title' => 'Winter report',
    ])->assertUnprocessable()->assertJsonValidationErrors(['version']);
});

it('rejects a period that ends before it starts', function () {
    $this->actingAs($this->admin)->patchJson(route('agreements.report-builder.update', [$this->agreement, $this->report]), [
        'version' => $this->report->refresh()->version,
        'title' => 'Winter report',
        'period_start' => '2026-03-01',
        'period_end' => '2026-02-01',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['period_end' => 'The period end must be on or after the period start.']);
});

it('rejects a report period with a mistyped year', function (string $field, string $date) {
    $this->actingAs($this->admin)->patchJson(route('agreements.report-builder.update', [$this->agreement, $this->report]), [
        'version' => $this->report->refresh()->version,
        'title' => 'Winter report',
        $field => $date,
    ])->assertOnlyJsonValidationErrors([$field => 'The year must be from 2000 to 2100.']);

    expect($this->report->fresh()->title)->toBe('Texas Summary');
})->with([
    'start too early' => ['period_start', '1999-12-31'],
    'start too late' => ['period_start', '2101-01-01'],
    'end too early' => ['period_end', '0026-06-30'],
    'end too late' => ['period_end', '2206-06-30'],
]);

it('accepts the first and last day a report period can have', function () {
    $this->actingAs($this->admin)->patchJson(route('agreements.report-builder.update', [$this->agreement, $this->report]), [
        'version' => $this->report->refresh()->version,
        'title' => 'Winter report',
        'period_start' => '2000-01-01',
        'period_end' => '2100-12-31',
    ])->assertOk();
});

it('adds, rejects, and inserts sections', function () {
    $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
        'type' => 'not-a-section',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['type' => 'That section is not available for this agreement.']);

    $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
        'type' => 'title_page',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['type' => 'Title Page is already on this report.']);

    $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
        'type' => 'deliverable',
        'after_block_id' => 'missing',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['after_block_id' => 'That section is not on this report.']);

    $added = $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
        'type' => 'deliverable',
    ])->assertOk()->assertJsonStructure(['block_id', 'outline_html', 'canvas_html']);

    $inserted = $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
        'type' => 'contact_list',
        'after_block_id' => $this->titleBlock->id,
    ])->assertOk();

    $blocks = $this->report->refresh()->blocks;

    expect($this->report->version)->toBe(1);
    expect($inserted->json('block_id'))->toBe($blocks[1]->id);
    expect($blocks->pluck('type')->all())->toBe(['title_page', 'contact_list', 'deliverable']);
    expect($added->json('block_id'))->toBe($blocks[2]->id);
});

it('returns the section editor and stores only sanitized settings', function () {
    $this->titleBlock->version = 2;
    $this->titleBlock->save();

    $this->actingAs($this->admin)
        ->getJson(route('agreements.report-builder.blocks.edit', [$this->agreement, $this->report, 'missing']))
        ->assertNotFound();

    $editor = $this->actingAs($this->admin)
        ->getJson(route('agreements.report-builder.blocks.edit', [$this->agreement, $this->report, $this->titleBlock->id]))
        ->assertOk()
        ->assertJsonPath('version', 2)
        ->assertJsonPath('label', 'Title Page')
        ->assertJsonPath('index', 1)
        ->assertJsonPath('total', 1)
        ->assertJsonPath('prev_block_id', null)
        ->assertJsonPath('next_block_id', null);

    $this->actingAs($this->admin)->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $this->titleBlock->id]), [
        'version' => $editor->json('version'),
        'config' => [
            'agreement_title' => 'Winter report',
            'injected' => true,
        ],
    ])->assertOk()
        ->assertJsonPath('block_id', $this->titleBlock->id)
        ->assertJsonPath('version', 3)
        ->assertJsonPath('subtitle', 'Winter report')
        ->assertJsonStructure(['outline_html', 'canvas_html', 'editor_html']);

    $config = $this->titleBlock->refresh()->config;
    expect($this->titleBlock->version)->toBe(3);
    expect($config['agreement_title'])->toBe('Winter report');
    expect($config)->not->toHaveKey('injected');
    expect($this->report->fresh()->updated_by_user_id)->toBe($this->admin->id);
});

it('keeps every section setting in its ordered, initially open editor group', function () {
    $report = publicationReport(withContactsAndCertification: true);
    SubActivity::factory()->for($report->reportable->activities->sole()->activityType)->create();
    $blocks = $report->blocks->keyBy('type');
    $blocks['title_page']->update(['config' => ['custom_people' => ['Alex Smith']]]);
    $organizationId = $report->reportable->organizations->sole()->id;
    $layout = ['layout' => ['config[orientation]', 'config[share_page]']];
    $window = ['config[window_start]', 'config[window_end]', 'config[show_previous]'];
    $switches = [
        'config[share_page]', 'config[show_previous]', 'config[show_program_badges]', 'config[show_breakdown_rows]',
        'config[include_empty_organizations]', 'config[include_cancelled_column]', 'config[show_end_date_column]',
        'config[include_internal_staff_in_attendees]', 'config[show_model_column]', 'config[show_organizations]',
        'config[mark_cancelled]', 'config[show_deliverable]', 'config[show_contact]', 'config[show_date_range]',
        'config[show_family]', 'config[show_activity_type]', 'config[show_sub_activity]',
    ];
    $bullets = [
        'content' => [
            'config[heading]',
            'config[groups][0][key]', 'config[groups][0][program_id]', 'config[groups][0][label]',
            'config[groups][0][items][row-0][_delete]', 'config[groups][0][items][row-0][value]',
        ],
    ] + $layout;
    $editors = [
        'title_page' => [
            'title' => ['config[agreement_title]', 'config[subtitle]'],
            'people' => [
                'config[people_source]', 'config[people_heading]', 'config[selected_user_ids][]',
                'config[custom_people][row-0][_delete]', 'config[custom_people][row-0][value]', 'config[show_program_badges]',
            ],
            'period' => ['config[period_start]', 'config[period_end]', 'config[period_display]', 'config[period_label_override]'],
        ],
        'deliverable' => [
            'content' => ['config[deliverable_id]', 'config[heading_override]', 'config[show_date_range]', 'config[show_breakdown_rows]'],
            'period' => $window,
        ] + $layout,
        'custom_deliverable' => [
            'content' => ['config[heading]', 'config[show_date_range]', 'config[activity_family_ids][]', 'config[activity_type_ids][]', 'config[sub_activity_ids][]', 'config[measure]'],
            'period' => $window,
        ] + $layout,
        'contacts_by_provider' => [
            'content' => [
                'config[heading]', 'config[activity_type_ids][]', 'config[include_empty_organizations]',
                'config[include_cancelled_column]', 'config[cancelled_column_label]', 'config[show_end_date_column]',
                'config[end_date_column_sublabel]', "config[organization_end_dates][{$organizationId}]",
            ],
        ] + $layout,
        'contact_details' => [
            'content' => ['config[heading]', 'config[show_family]', 'config[show_activity_type]', 'config[show_sub_activity]'],
            'attendees' => ['config[attendees_field_id]', 'config[include_internal_staff_in_attendees]'],
            'details' => ['config[summary_field_id]', 'config[extra_logging_field_ids][]'],
        ] + $layout,
        'contact_list' => [
            'content' => ['config[heading]', 'config[show_deliverable]', 'config[show_contact]', 'config[show_model_column]', 'config[show_organizations]', 'config[mark_cancelled]'],
        ] + $layout,
        'strengths' => $bullets,
        'action_items' => $bullets,
        'certification_progress' => [
            'content' => ['config[heading]', 'config[year]', 'config[certificate_ids][]', 'config[candidate_ids][]', 'config[candidates_per_page]'],
        ] + $layout,
    ];

    $this->actingAs($this->admin);
    foreach ($editors as $type => $expected) {
        $html = $this->getJson(route('agreements.report-builder.blocks.edit', [$report->reportable, $report, $blocks[$type]]))
            ->assertOk()->json('editor_html');
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $groups = $document->querySelectorAll('details[data-editor-group]');

        expect(array_map(fn ($group): string => $group->getAttribute('data-editor-group'), iterator_to_array($groups)))->toBe(array_keys($expected));
        foreach ($groups as $group) {
            expect($group->hasAttribute('open'))->toBeTrue();
            $fields = $group->querySelectorAll('[name]');
            expect(array_map(fn ($field): string => $field->getAttribute('name'), iterator_to_array($fields)))
                ->toContain(...$expected[$group->getAttribute('data-editor-group')]);
        }
        // A switch's hidden fallback shares its name, so check the checkbox itself moved too.
        foreach (array_intersect(array_merge(...array_values($expected)), $switches) as $name) {
            expect($document->querySelector('details[data-editor-group] input[type="checkbox"][name="'.$name.'"]'))->not->toBeNull();
        }
    }
});

it('previews unsaved edits without saving them', function () {
    $block = ReportBlock::factory()->for($this->report)->create(['type' => 'contact_list']);
    $before = [$block->refresh()->config, $block->version, $this->report->refresh()->updated_at];
    $drafts = json_encode([$block->id => 'config[heading]=Unsaved+heading&config[orientation]=landscape']);

    $response = $this->actingAs($this->admin)->postJson(route('agreements.report-builder.preview', [$this->agreement, $this->report]), [
        'drafts' => $drafts,
        'active_block_id' => $block->id,
    ])->assertOk();

    expect($response->json('canvas_html'))->toContain('Unsaved heading', 'report-sheet--landscape')
        ->and($response->json('outline_html'))->toContain('Unsaved heading')
        ->and($response->json('editor.editor_html'))->toContain('value="Unsaved heading"')
        ->and($response->json('editor.version'))->toBe($before[1])
        ->and([$block->refresh()->config, $block->version, $this->report->refresh()->updated_at])->toEqual($before);
});

it('keeps showing unsaved edits when another section changes, and copies what is on screen', function () {
    $block = ReportBlock::factory()->for($this->report)->create(['type' => 'deliverable', 'config' => ['heading_override' => 'Saved']]);
    $payload = ['drafts' => json_encode([$block->id => 'config[heading_override]=Unsaved+heading'])];
    $scope = [$this->agreement, $this->report];
    $this->actingAs($this->admin);

    $this->postJson(route('agreements.report-builder.blocks.store', $scope), $payload + ['type' => 'contact_list'])
        ->assertOk()->assertSee('Unsaved heading');
    $this->putJson(route('agreements.report-builder.blocks.update', [...$scope, $this->titleBlock]), $payload + [
        'version' => $this->titleBlock->refresh()->version,
        'config' => ['subtitle' => 'New subtitle'],
    ])->assertOk()->assertSee('Unsaved heading');
    expect($block->refresh()->config['heading_override'])->toBe('Saved');

    $copyId = $this->postJson(route('agreements.report-builder.blocks.duplicate', [...$scope, $block]), $payload)->assertOk()->json('block_id');
    expect(ReportBlock::query()->findOrFail($copyId)->config['heading_override'])->toBe('Unsaved heading')
        ->and($block->refresh()->config['heading_override'])->toBe('Saved');
});

it('stores posted page orientation and sharing on a section', function (string $sharePage, bool $stored) {
    $block = ReportBlock::factory()->for($this->report)->create(['type' => 'deliverable']);

    $this->actingAs($this->admin)->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $block->id]), [
        'version' => $block->refresh()->version,
        'config' => [
            'orientation' => 'landscape',
            'share_page' => $sharePage,
            'injected' => true,
        ],
    ])->assertOk();

    $config = $block->fresh()->config;

    expect($config['orientation'])->toBe('landscape')
        ->and($config['share_page'])->toBe($stored);
    expect($config)->not->toHaveKey('injected');
})->with([
    'shared' => ['1', true],
    'separate' => ['0', false],
]);

it('previews the report banner only when the report does not open with a title page', function () {
    $edit = route('agreements.report-builder.edit', [$this->agreement, $this->report]);
    $this->actingAs($this->admin)->get($edit)->assertOk()->assertDontSee('<header class="report-banner">', false);

    $this->titleBlock->delete();
    ReportBlock::factory()->for($this->report)->create(['type' => 'deliverable']);

    $this->actingAs($this->admin)->get($edit)->assertOk()->assertSee('<header class="report-banner">', false);
});

it('shows page layout on a deliverable and hides it on the title page', function () {
    $deliverable = ReportBlock::factory()->for($this->report)->create(['type' => 'deliverable']);

    $deliverableHtml = $this->actingAs($this->admin)
        ->getJson(route('agreements.report-builder.blocks.edit', [$this->agreement, $this->report, $deliverable->id]))
        ->assertOk()
        ->json('editor_html');

    expect($deliverableHtml)
        ->toContain('Include progress from before the start date')
        ->toContain('Page layout')
        ->toContain('Share page with previous section')
        ->toContain('value="portrait" checked')
        ->toMatch('/id="'.preg_quote($deliverable->id, '/').'-share-page"[^>]*checked/')
        ->not->toContain('value="landscape" checked');

    $titleHtml = $this->actingAs($this->admin)
        ->getJson(route('agreements.report-builder.blocks.edit', [$this->agreement, $this->report, $this->titleBlock->id]))
        ->assertOk()
        ->json('editor_html');

    expect($titleHtml)->not->toContain('Page layout');
});

it('returns 409 for a stale section without overwriting its settings', function () {
    $this->titleBlock->config = ['agreement_title' => 'Latest title'];
    $this->titleBlock->version = 2;
    $this->titleBlock->save();

    $this->actingAs($this->admin)->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $this->titleBlock]), [
        'version' => 1,
        'config' => ['agreement_title' => 'Stale title'],
    ])->assertConflict()->assertExactJson([
        'message' => 'This section was changed in another tab or by someone else.',
        'conflict' => true,
    ]);

    $this->titleBlock->refresh();
    expect($this->titleBlock->config)->toBe(['agreement_title' => 'Latest title']);
    expect($this->titleBlock->version)->toBe(2);
});

it('returns 422 when saving a section without a version', function () {
    $this->actingAs($this->admin)->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $this->titleBlock]), [
        'config' => ['agreement_title' => 'Winter report'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['version']);
});

it('preserves a newer edit to another section when saving an open section', function () {
    $other = ReportBlock::factory()->for($this->report)->create(['type' => 'contact_list']);
    $editor = createSystemAdmin();
    $this->actingAs($editor)
        ->get(route('agreements.report-builder.edit', [$this->agreement, $this->report]))
        ->assertOk();

    $newerConfig = ['heading' => 'Updated elsewhere'];
    $other->config = $newerConfig;
    $other->version = 3;
    $other->save();
    $other->refresh();
    $this->travel(1)->minute();

    $this->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $this->titleBlock]), [
        'version' => $this->titleBlock->refresh()->version,
        'config' => ['agreement_title' => 'New title'],
    ])->assertOk();

    expect($this->titleBlock->fresh()->config['agreement_title'])->toBe('New title');
    $saved = $other->fresh();
    expect($saved->config)->toBe($newerConfig);
    expect($saved->version)->toBe(3);
    expect($saved->updated_at)->toEqual($other->updated_at);
    $report = $this->report->fresh();
    expect($report->version)->toBe(1);
    expect($report->updated_at)->toBeGreaterThan($this->report->updated_at);
    expect($report->updated_by_user_id)->toBe($editor->id);
});

it('shifts both following sections when inserting after the first of three', function () {
    $following = ReportBlock::factory()->for($this->report)->count(2)->create(['type' => 'deliverable']);

    $response = $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
            'type' => 'contact_list',
            'after_block_id' => $this->titleBlock->id,
        ])->assertOk();

    $blocks = $this->report->fresh()->blocks;
    expect($blocks->pluck('position')->all())->toBe([0, 1, 2, 3]);
    expect($blocks->modelKeys())->toBe([$this->titleBlock->id, $response->json('block_id'), ...$following->modelKeys()]);
});

it('starts a new deliverable section on the first active deliverable the report does not use yet', function (array $used, string $expected) {
    $factory = AgreementDeliverable::factory()->for($this->agreement)->completionByContact();
    $ids = [
        'C' => $factory->create(['sort_order' => 3])->id,
        'B' => $factory->create(['sort_order' => 2])->id,
        'A' => $factory->create(['sort_order' => 1])->id,
        'retired' => $factory->retired()->create(['sort_order' => 0])->id,
        'not chosen' => null,
    ];
    foreach ($used as $name) {
        ReportBlock::factory()->for($this->report)->create(['type' => 'deliverable', 'config' => ['deliverable_id' => $ids[$name]]]);
    }

    $added = $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), ['type' => 'deliverable'])
        ->assertOk();

    expect(ReportBlock::findOrFail($added->json('block_id'))->config['deliverable_id'])->toBe($ids[$expected]);
})->with([
    'none used' => [[], 'A'],
    'a gap in the middle' => [['A', 'C'], 'B'],
    'a section with none chosen, which shows the first' => [['not chosen'], 'B'],
    'a retired one used' => [['retired'], 'A'],
    'all used' => [['A', 'B', 'C'], 'A'],
]);

it('counts an unsaved deliverable change when a new deliverable section is added', function () {
    [$first, $second] = AgreementDeliverable::factory()->for($this->agreement)->completionByContact()->count(2)
        ->sequence(['sort_order' => 1], ['sort_order' => 2])->create();
    $section = ReportBlock::factory()->for($this->report)->create(['type' => 'deliverable', 'config' => ['deliverable_id' => $first->id]]);

    $added = $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
            'type' => 'deliverable',
            'drafts' => json_encode([$section->id => "config[deliverable_id]={$second->id}"]),
        ])->assertOk();

    expect(ReportBlock::findOrFail($added->json('block_id'))->config['deliverable_id'])->toBe($first->id);
    expect($section->fresh()->config)->toBe(['deliverable_id' => $first->id]);
});

it('duplicates a section with its settings directly below the source and shifts later sections', function () {
    $source = ReportBlock::factory()->for($this->report)->create([
        'type' => 'deliverable',
        'config' => ['heading' => 'First quarter', 'share_page' => true],
    ]);
    $following = ReportBlock::factory()->for($this->report)->count(2)->create(['type' => 'deliverable']);

    $response = $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.blocks.duplicate', [$this->agreement, $this->report, $source]))
        ->assertOk()->assertJsonStructure(['block_id', 'outline_html', 'canvas_html']);

    $blocks = $this->report->fresh()->blocks;
    expect($blocks->modelKeys())->toBe([$this->titleBlock->id, $source->id, $response->json('block_id'), ...$following->modelKeys()]);
    expect($blocks->pluck('position')->all())->toBe([0, 1, 2, 3, 4]);
    expect($blocks[2]->type)->toBe($source->type);
    expect($blocks[2]->config)->toBe($source->config);
});

it('returns 422 without adding another copy of a single-copy section', function () {
    $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.blocks.duplicate', [$this->agreement, $this->report, $this->titleBlock]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['type' => 'Title Page is already on this report.']);

    expect($this->report->fresh()->blocks->modelKeys())->toBe([$this->titleBlock->id]);
});

it('closes the position gap after removing the middle section of three', function () {
    [$middle, $last] = ReportBlock::factory()->for($this->report)->count(2)->create(['type' => 'deliverable']);

    $this->actingAs($this->admin)
        ->deleteJson(route('agreements.report-builder.blocks.destroy', [$this->agreement, $this->report, $middle]))
        ->assertOk();

    $blocks = $this->report->refresh()->blocks;
    expect($this->report->version)->toBe(1);
    expect($blocks->modelKeys())->toBe([$this->titleBlock->id, $last->id]);
    expect($blocks->pluck('position')->all())->toBe([0, 1]);
});

it('returns 404 for a section from another report on the same agreement', function (string $method, string $action) {
    $other = Report::factory()->forAgreement($this->agreement)->create();
    $block = ReportBlock::factory()->for($other)->create();
    $url = route("agreements.report-builder.blocks.{$action}", [$this->agreement, $this->report, $block]);

    $this->actingAs($this->admin)->json($method, $url, [
        'version' => $block->refresh()->version,
        'config' => ['agreement_title' => 'Wrong draft'],
    ])->assertNotFound();

    expect($block->fresh()->config)->toBe([]);
})->with([
    ['GET', 'edit'],
    ['POST', 'edit'],
    ['POST', 'duplicate'],
    ['PUT', 'update'],
    ['DELETE', 'destroy'],
]);

it('shows the saved custom deliverable filters, rows, measure and page layout', function () {
    $family = ContactFamily::factory()->create(['name' => 'Coaching']);
    $ticked = ActivityType::factory()->for($family)->create(['name' => 'Call']);
    [$chosen, $other] = SubActivity::factory()->for($ticked)->count(2)->create();
    $unticked = ActivityType::factory()->for($family)->create();
    $single = ActivityType::factory()->for(ContactFamily::factory()->state(['name' => 'Training']))->create();
    Activity::factory()->for($single)->hasAttached($this->agreement)->create();
    Activity::factory()->for($ticked)->hasAttached($this->agreement)->create();
    Activity::factory()->for($unticked)->hasAttached($this->agreement)->create();
    AgreementDeliverable::factory()->for($this->agreement)->for($family)->observedTimeByContact()->create();
    $block = ReportBlock::factory()->for($this->report)->create([
        'type' => 'custom_deliverable',
        'config' => [
            'activity_type_ids' => [$ticked->id],
            'sub_activity_ids' => [$chosen->id],
            'activity_family_ids' => [$family->id],
            'measure' => 'observed_hours',
        ],
    ]);

    $editor = $this->actingAs($this->admin)
        ->getJson(route('agreements.report-builder.blocks.edit', [$this->agreement, $this->report, $block]))
        ->assertOk()
        ->json('editor_html');

    expect($editor)->toContain(
        'name="config[activity_family_ids][]" value="'.$family->id.'" checked',
        'Coaching activity types',
        'Training activity types',
        'All rows',
        'aria-live="polite">3 of 7',
        'Include progress from before the start date',
        'name="config[activity_type_ids][]" value="'.$ticked->id.'" checked',
        'name="config[sub_activity_ids][]" value="'.$chosen->id.'" checked',
        'name="config[sub_activity_ids][]" value="'.$other->id.'"',
        'name="config[measure]" value="observed_hours" checked',
        'Measure',
        'Page layout',
    )->not->toContain(
        '>Table<',
        'name="config[activity_type_ids][]" value="'.$unticked->id.'" checked',
        'name="config[sub_activity_ids][]" value="'.$other->id.'" checked',
        'data-editor-notice',
        'data-checklist-group',
        'family total',
        'data-checklist-action',
        '<select',
    );
    $document = HTMLDocument::createFromString($editor, LIBXML_NOERROR);
    $nested = $document->querySelector('.report-checklist-group + fieldset > .report-checklist-member + fieldset');
    expect($nested->querySelector('legend.visually-hidden')->textContent)->toBe('Call sub-activities');
    expect($nested->querySelectorAll('.report-checklist-submember input'))->toHaveCount(2);
    expect(substr_count($editor, 'type="radio"'))->toBe(substr_count($editor, 'name="row_detail"') + substr_count($editor, 'name="config[measure]"') + substr_count($editor, 'name="config[orientation]"'));
    expect(substr_count($editor, 'name="row_detail"'))->toBe(3);
    foreach (['activity_family_ids' => '0', 'activity_type_ids' => '1', 'sub_activity_ids' => '2'] as $field => $depth) {
        foreach ($document->querySelectorAll('input[name="config['.$field.'][]"]') as $input) {
            expect($input->getAttribute('data-depth'))->toBe($depth)
                ->and($input->closest('fieldset[data-level]')?->getAttribute('data-level') ?? '0')->toBe($depth);
        }
    }
    foreach ($document->querySelectorAll('[data-checklist-toggle]') as $toggle) {
        $controlled = $document->getElementById($toggle->getAttribute('aria-controls'));
        expect($controlled->hasAttribute('hidden'))->toBe($toggle->getAttribute('aria-expanded') === 'false');
    }
});

it('offers only the levels of detail the agreement has', function (bool $hasType, int $levels) {
    if ($hasType) {
        Activity::factory()->for(ActivityType::factory())->hasAttached($this->agreement)->create();
    }
    $block = ReportBlock::factory()->for($this->report)->create(['type' => 'custom_deliverable']);

    $editor = $this->actingAs($this->admin)
        ->getJson(route('agreements.report-builder.blocks.edit', [$this->agreement, $this->report, $block]))
        ->assertOk()
        ->json('editor_html');

    expect(substr_count($editor, 'name="row_detail"'))->toBe($levels);
})->with([
    'activity types without sub-activities' => [true, 2],
    'no activity types' => [false, 0],
]);

it('saves cleared custom deliverable checklists and the previous progress switch', function () {
    $type = ActivityType::factory()->create();
    $sub = SubActivity::factory()->for($type)->create();
    Activity::factory()->for($type)->hasAttached($this->agreement)->create();
    $block = ReportBlock::factory()->for($this->report)->create([
        'type' => 'custom_deliverable',
        'config' => ['activity_family_ids' => [$type->contact_family_id], 'activity_type_ids' => [$type->id], 'sub_activity_ids' => [$sub->id]],
    ]);

    $this->actingAs($this->admin)
        ->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $block]), [
            'version' => $block->refresh()->version,
            'config' => ['measure' => 'observed_hours', 'show_previous' => '0'],
        ])->assertOk()->assertJsonMissingPath('editor_notice_html')->assertJsonPath('subtitle', 'Deliverable Summary');

    expect($block->fresh()->config)->toMatchArray([
        'activity_family_ids' => [],
        'activity_type_ids' => [],
        'sub_activity_ids' => [],
        'show_previous' => false,
    ]);
});

it('stores sanitized custom deliverable settings', function (string $measure, string $expected) {
    $type = ActivityType::factory()->create();
    Activity::factory()->for($type)->hasAttached($this->agreement)->create();
    $block = ReportBlock::factory()->for($this->report)->create(['type' => 'custom_deliverable']);

    $this->actingAs($this->admin)
        ->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $block]), [
            'version' => $block->refresh()->version,
            'config' => [
                'activity_type_ids' => [(string) $type->id, 999999],
                'activity_family_ids' => [(string) $type->contact_family_id, 999999],
                'measure' => $measure,
            ],
        ])->assertOk();

    expect($block->fresh()->config)->toMatchArray([
        'activity_type_ids' => [$type->id],
        'activity_family_ids' => [$type->contact_family_id],
        'measure' => $expected,
    ]);
})->with([
    'observed hours' => ['observed_hours', 'observed_hours'],
    'invalid measure falls back to count' => ['invalid', 'count'],
]);

it('stores the activity type checklist selection', function (string $selection) {
    $first = ActivityType::factory()->create();
    $second = ActivityType::factory()->create();
    Activity::factory()->for($first)->hasAttached($this->agreement)->create();
    Activity::factory()->for($second)->hasAttached($this->agreement)->create();
    $providers = ReportBlock::factory()->for($this->report)->create(['type' => 'contacts_by_provider']);

    $this->actingAs($this->admin)
        ->putJson(route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $providers]), [
            'version' => $providers->refresh()->version,
            'config' => [
                'activity_type_ids' => match ($selection) {
                    'all' => [(string) $first->id, (string) $second->id],
                    'none' => [],
                    'some' => [$first->id, 999999],
                },
                'heading' => 'Contacts by Provider',
            ],
        ])->assertOk();

    expect($providers->fresh()->config)->toMatchArray([
        'activity_type_ids' => match ($selection) {
            'all' => [$first->id, $second->id],
            'none' => [],
            'some' => [$first->id],
        },
        'heading' => '',
    ]);
})->with(['all', 'none', 'some']);

it('leaves activity types added after section creation unticked', function () {
    $first = ActivityType::factory()->create();
    Activity::factory()->for($first)->hasAttached($this->agreement)->create();
    $added = $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
            'type' => 'contacts_by_provider',
        ])->assertOk();

    $later = ActivityType::factory()->create();
    Activity::factory()->for($later)->hasAttached($this->agreement)->create();
    $editor = $this->getJson(route('agreements.report-builder.blocks.edit', [$this->agreement, $this->report, $added->json('block_id')]))
        ->assertOk()->json('editor_html');

    expect($editor)->toContain('1 of 2', 'name="config[activity_type_ids][]" value="'.$first->id.'" checked')
        ->toContain('name="config[activity_type_ids][]" value="'.$later->id.'"')
        ->not->toContain('name="config[activity_type_ids][]" value="'.$later->id.'" checked')
        ->not->toContain('data-checklist-all checked');
});

it('reorders sections only when the ids match the draft', function () {
    $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.store', [$this->agreement, $this->report]), [
        'type' => 'deliverable',
    ])->assertOk();
    $deliverableId = $this->report->fresh()->blocks[1]->id;

    $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.reorder', [$this->agreement, $this->report]), [
        'block_ids' => [$this->titleBlock->id, 'someone-else'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['block_ids' => 'The section order does not match this report.']);

    $response = $this->actingAs($this->admin)->postJson(route('agreements.report-builder.blocks.reorder', [$this->agreement, $this->report]), [
        'block_ids' => [$deliverableId, $this->titleBlock->id],
    ])->assertOk()->assertJsonStructure(['outline_html', 'canvas_html']);

    expect($this->report->refresh()->blocks->modelKeys())->toBe([$deliverableId, $this->titleBlock->id]);
    expect($this->report->version)->toBe(1);
    expect(strpos($response->json('outline_html'), 'Deliverable Progress'))
        ->toBeLessThan(strpos($response->json('outline_html'), 'Title Page'));
});

it('removes the last section and offers individual sections on the empty canvas', function () {
    $this->actingAs($this->admin)
        ->deleteJson(route('agreements.report-builder.blocks.destroy', [$this->agreement, $this->report, 'missing']))
        ->assertNotFound();

    $this->actingAs($this->admin)
        ->deleteJson(route('agreements.report-builder.blocks.destroy', [$this->agreement, $this->report, $this->titleBlock->id]))
        ->assertOk()
        ->assertJsonPath('outline_html', fn (string $html): bool => str_contains($html, 'data-outline-empty'))
        ->assertJsonPath('canvas_html', fn (string $html): bool => str_contains($html, 'data-add-block-type="title_page"'));

    expect($this->report->fresh()->blocks)->toBeEmpty();
});

it('duplicates a draft onto a new editable copy', function () {
    $response = $this->actingAs($this->admin)->post(route('agreements.report-builder.duplicate', [$this->agreement, $this->report]));

    $copy = Report::query()->where('title', 'Texas Summary (1)')->first();

    $response->assertRedirect(route('agreements.report-builder.edit', [$this->agreement, $copy]))
        ->assertSessionHas('success', 'Draft duplicated');
    expect($copy)->not->toBeNull();
    expect($copy->blocks[0]->id)->not->toBe($this->titleBlock->id);
    expect($copy->blocks[0]->type)->toBe('title_page');
    expect($this->report->fresh()->blocks[0]->id)->toBe($this->titleBlock->id);
});

it('deletes a draft and returns to the reporting tab', function () {
    $this->actingAs($this->admin)
        ->delete(route('agreements.report-builder.destroy', [$this->agreement, $this->report]))
        ->assertStatus(303)
        ->assertRedirect(route('agreements.show', $this->agreement).'#reporting')
        ->assertSessionHas('success', 'Draft deleted');

    expect(Report::query()->whereKey($this->report->id)->exists())->toBeFalse();
    $this->assertModelMissing($this->titleBlock);
});

it('refuses to export an empty draft', function () {
    $this->report->blocks()->delete();

    $this->actingAs($this->admin)
        ->postJson(route('agreements.report-builder.export', [$this->agreement, $this->report]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks' => 'Add at least one section before exporting.']);

    expect(ReportRequest::query()->count())->toBe(0);
});

it('holds the place of a removed deliverable and refuses the export until another is chosen', function (bool $retired) {
    $kept = AgreementDeliverable::factory()->for($this->agreement)->create(['sort_order' => 1]);
    $removed = AgreementDeliverable::factory()->for($this->agreement)->create(['sort_order' => 2]);
    $title = ($retired ? $removed->reportLabel() : 'This deliverable').' was removed from the agreement';
    $removedId = $removed->id;
    $block = ReportBlock::factory()->for($this->report)->create([
        'type' => 'deliverable',
        'config' => ['deliverable_id' => $removedId],
    ]);
    $retired ? $removed->forceFill(['retired_at' => now()])->save() : $removed->delete();
    $export = route('agreements.report-builder.export', [$this->agreement, $this->report]);
    $update = route('agreements.report-builder.blocks.update', [$this->agreement, $this->report, $block]);

    // Saving something else in the section must not lose the removed choice.
    $saved = $this->actingAs($this->admin)->putJson($update, [
        'version' => $block->refresh()->version,
        'config' => ['deliverable_id' => $removedId, 'show_previous' => '0'],
    ])->assertOk();

    expect($block->refresh()->config['deliverable_id'])->toBe($removedId)
        ->and($saved->json('canvas_html'))->toContain('report-missing-card', e($title))
        ->and($saved->json('editor_html'))->toContain('data-missing-choice="'.$removedId.'"', e($title));

    $this->postJson($export)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks' => $title]);
    expect(ReportRequest::query()->count())->toBe(0);

    $this->putJson($update, [
        'version' => $block->version,
        'config' => ['deliverable_id' => $kept->id],
    ])->assertOk();
    $this->post($export)->assertDownload();
})->with(['retired' => true, 'deleted' => false]);

it('shows a friendly error when the pdf cannot be created', function () {
    Storage::fake();
    $renderer = Mockery::mock(ReportPdfRenderer::class, [app(ReportModuleRegistry::class), app(ReportPageSplitter::class)])->makePartial();
    $renderer->shouldReceive('renderPdfBinary')->andThrow(new MpdfException('Unable to render'));
    $this->instance(ReportPdfRenderer::class, $renderer);
    $countBefore = ReportRequest::query()->count();

    $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.export', [$this->agreement, $this->report]))
        ->assertRedirect()
        ->assertSessionHas('error', "The PDF couldn't be created. Try exporting again.");

    expect(ReportRequest::query()->count())->toBe($countBefore);
});

it('works out each section once for an export', function () {
    Storage::fake();
    ReportBlock::factory()->for($this->report)->create(['type' => 'contact_list', 'config' => []]);
    $activityQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$activityQueries): void {
        $activityQueries += str_contains($query->sql, 'engagement_date') ? 1 : 0;
    });
    app(ReportPdfRenderer::class)->resolveBlocks($this->report->fresh(), true);
    $once = $activityQueries;
    $activityQueries = 0;

    $this->actingAs($this->admin)
        ->post(route('agreements.report-builder.export', [$this->agreement, $this->report]))
        ->assertDownload();

    expect($once)->toBeGreaterThan(0)
        ->and($activityQueries)->toBe($once);
});

it('exports a pdf when the preview sends page breaks', function () {
    Storage::fake();
    $payload = json_encode([
        $this->titleBlock->id => ['new_page' => true, 'breaks' => []],
    ], JSON_THROW_ON_ERROR);

    $response = $this->actingAs($this->admin)->post(route('agreements.report-builder.export', [$this->agreement, $this->report]), [
        'page_breaks' => $payload,
    ]);

    $response->assertOk();
    expect($response->streamedContent())->toStartWith('%PDF');
});

it('exports a pdf when page breaks are malformed', function () {
    Storage::fake();

    $response = $this->actingAs($this->admin)->post(route('agreements.report-builder.export', [$this->agreement, $this->report]), [
        'page_breaks' => '{not json',
    ]);

    $response->assertOk();
    expect($response->streamedContent())->toStartWith('%PDF');
});

it('exports an immutable pdf that can be downloaded again and copied back to a draft', function () {
    Storage::fake();

    $exportResponse = $this->actingAs($this->admin)->post(route('agreements.report-builder.export', [$this->agreement, $this->report]));
    $export = ReportRequest::query()->first();

    $exportResponse->assertOk();
    expect($exportResponse->headers->get('content-disposition'))->toContain('attachment');
    expect($exportResponse->streamedContent())->toStartWith('%PDF');
    expect($export)->not->toBeNull();
    expect($export->type)->toBe(ReportType::AgreementReport);
    expect($export->format)->toBe(ReportFormat::Pdf);
    expect($export->title)->toBe('Texas Summary');
    expect($export->snapshot_json['blocks'][0]['id'] ?? null)->toBe($this->titleBlock->id);
    Storage::assertExists($export->file_path);

    $this->report->update(['title' => 'Changed live report']);
    $this->report->blocks()->delete();

    $download = $this->actingAs($this->admin)->get(route('agreements.reports.download', [$this->agreement, $export]));
    $download->assertOk();
    expect($download->headers->get('content-disposition'))->toContain('attachment');
    expect($download->streamedContent())->toStartWith('%PDF');
    expect($export->fresh()->snapshot_json['title'] ?? null)->toBe('Texas Summary');

    $this->actingAs($this->admin)
        ->get(route('agreements.reports.download', [$this->agreement, $export]))
        ->assertOk();

    $copyResponse = $this->actingAs($this->admin)->post(route('agreements.reports.copy', [$this->agreement, $export]));
    $copy = Report::query()->where('title', 'Texas Summary (1)')->first();

    $copyResponse->assertRedirect(route('agreements.report-builder.edit', [$this->agreement, $copy]))
        ->assertSessionHas('success', 'Copied to a new draft');
    expect($copy)->not->toBeNull();
    expect($copy->blocks[0]->type)->toBe('title_page');
    expect($copy->blocks[0]->id)->not->toBe($this->titleBlock->id);
    expect($this->report->fresh()->title)->toBe('Changed live report');
});

it('does not download or copy an export from another agreement or a csv request', function () {
    Storage::fake();
    Storage::put('agreement-reports/frozen.pdf', '%PDF-1.4');
    $other = Agreement::factory()->create();
    $export = ReportRequest::factory()->create([
        'agreement_id' => $this->agreement->id,
        'report_id' => $this->report->id,
        'type' => ReportType::AgreementReport,
        'format' => ReportFormat::Pdf,
        'title' => 'Frozen export',
        'file_path' => 'agreement-reports/frozen.pdf',
        'original_filename' => 'frozen.pdf',
        'snapshot_json' => [
            'title' => 'Frozen export',
            'blocks' => [
                ['id' => $this->titleBlock->id, 'type' => 'title_page', 'config' => []],
            ],
        ],
    ]);
    $csv = ReportRequest::factory()->create([
        'agreement_id' => $this->agreement->id,
        'type' => ReportType::BasicActivityExport,
        'format' => ReportFormat::Csv,
    ]);

    $this->actingAs($this->admin)
        ->get(route('agreements.reports.download', [$other, $export]))
        ->assertNotFound();
    $this->actingAs($this->admin)
        ->post(route('agreements.reports.copy', [$other, $export]))
        ->assertNotFound();
    $this->actingAs($this->admin)
        ->post(route('agreements.reports.copy', [$this->agreement, $csv]))
        ->assertNotFound();
    $this->actingAs($this->admin)
        ->get('/agreements/'.$this->agreement->id.'/reports/nope/download')
        ->assertNotFound();

    expect(Report::query()->count())->toBe(1);
});

it('lists drafts and exported pdfs on the reporting tab', function () {
    Storage::fake();
    Storage::put('agreement-reports/frozen.pdf', '%PDF-1.4');
    ReportRequest::factory()->create([
        'agreement_id' => $this->agreement->id,
        'report_id' => $this->report->id,
        'type' => ReportType::AgreementReport,
        'format' => ReportFormat::Pdf,
        'title' => 'Frozen export',
        'file_path' => 'agreement-reports/frozen.pdf',
        'original_filename' => 'frozen.pdf',
        'user_id' => $this->admin->id,
        'user_name' => $this->admin->name,
        'user_email' => $this->admin->email,
    ]);

    $this->actingAs($this->admin)
        ->get(route('agreements.show', $this->agreement))
        ->assertOk()
        ->assertSee('Reports')
        ->assertSee('New report')
        ->assertSee('Start building')
        ->assertSee('Texas Summary')
        ->assertSee('1 section')
        ->assertSee('Open builder')
        ->assertSee('Frozen export')
        ->assertSee('Download PDF')
        ->assertSee('New draft from this export')
        ->assertSee('Download CSV')
        ->assertSee('action="'.route('agreements.reports.store', $this->agreement).'"', false);
});

it('shows a draft export under its draft and groups exports from deleted drafts', function () {
    ReportRequest::factory()->create([
        'agreement_id' => $this->agreement->id,
        'report_id' => $this->report->id,
        'type' => ReportType::AgreementReport,
        'format' => ReportFormat::Pdf,
        'title' => 'Frozen export',
        'file_path' => 'agreement-reports/frozen.pdf',
        'original_filename' => 'frozen.pdf',
        'user_id' => $this->admin->id,
        'user_name' => $this->admin->name,
        'user_email' => $this->admin->email,
    ]);
    ReportRequest::factory()->create([
        'agreement_id' => $this->agreement->id,
        'report_id' => null,
        'type' => ReportType::AgreementReport,
        'format' => ReportFormat::Pdf,
        'title' => 'Orphan export',
        'file_path' => 'agreement-reports/orphan.pdf',
        'user_id' => $this->admin->id,
        'user_name' => $this->admin->name,
        'user_email' => $this->admin->email,
    ]);
    ReportRequest::factory()->create([
        'agreement_id' => $this->agreement->id,
        'type' => ReportType::BasicActivityExport,
        'format' => ReportFormat::Csv,
        'user_name' => 'Csv Only Person',
    ]);

    $this->actingAs($this->admin)
        ->get(route('agreements.show', $this->agreement))
        ->assertOk()
        ->assertSeeInOrder(['Texas Summary', 'PDF exported'])
        ->assertSee('Exported')
        ->assertSeeInOrder(['From deleted drafts', 'Orphan export'])
        ->assertDontSee('Csv Only Person')
        ->assertDontSee('Edited since export');

    $this->travel(1)->hour();
    $this->report->touch();

    $this->actingAs($this->admin)
        ->get(route('agreements.show', $this->agreement))
        ->assertSee('Edited since export');
});

it('sorts agreement reports by report title, status, and last edited via htmx', function () {
    Report::withoutTimestamps(fn () => $this->report->forceFill([
        'title' => 'Middle Report',
        'updated_at' => now()->subDays(2),
    ])->save());
    $alpha = Report::factory()->forAgreement($this->agreement)->create([
        'title' => 'Alpha Report',
        'updated_at' => now()->subDays(5),
    ]);
    $zebra = Report::factory()->forAgreement($this->agreement)->create([
        'title' => 'Zebra Report',
        'updated_at' => now()->subDay(),
    ]);
    ReportRequest::factory()->create([
        'agreement_id' => $this->agreement->id,
        'report_id' => $alpha->id,
        'type' => ReportType::AgreementReport,
        'format' => ReportFormat::Pdf,
        'title' => 'Alpha Export',
        'file_path' => 'agreement-reports/alpha.pdf',
        'original_filename' => 'alpha.pdf',
        'user_id' => $this->admin->id,
        'user_name' => $this->admin->name,
        'user_email' => $this->admin->email,
    ]);

    $this->actingAs($this->admin)
        ->withHeader('HX-Request', 'true')
        ->get(route('agreements.report-builder.index', [$this->agreement, 'sort' => 'report', 'direction' => 'asc']))
        ->assertOk()
        ->assertSeeInOrder(['Alpha Report', 'Middle Report', 'Zebra Report']);

    $this->actingAs($this->admin)
        ->withHeader('HX-Request', 'true')
        ->get(route('agreements.report-builder.index', [$this->agreement, 'sort' => 'report', 'direction' => 'desc']))
        ->assertOk()
        ->assertSeeInOrder(['Zebra Report', 'Middle Report', 'Alpha Report']);

    $this->actingAs($this->admin)
        ->withHeader('HX-Request', 'true')
        ->get(route('agreements.report-builder.index', [$this->agreement, 'sort' => 'status', 'direction' => 'desc']))
        ->assertOk()
        ->assertSeeInOrder(['Alpha Report', 'Zebra Report']);

    $this->actingAs($this->admin)
        ->withHeader('HX-Request', 'true')
        ->get(route('agreements.report-builder.index', [$this->agreement, 'sort' => 'last_edited', 'direction' => 'asc']))
        ->assertOk()
        ->assertSeeInOrder(['Alpha Report', 'Middle Report', 'Zebra Report']);

    $this->flushHeaders()
        ->actingAs($this->admin)
        ->get(route('agreements.report-builder.index', [$this->agreement, 'sort' => 'report', 'direction' => 'asc']))
        ->assertRedirect(route('agreements.show', [
            'agreement' => $this->agreement,
            'report_sort' => 'report',
            'report_direction' => 'asc',
        ]).'#reporting');
});

it('keeps the report sort and page size when paging and returns to page one when sorting', function () {
    Report::factory()->forAgreement($this->agreement)->count(10)->create([
        'title' => 'Zebra Report',
        'created_by_user_id' => $this->admin->id,
    ]);
    Report::factory()->forAgreement($this->agreement)->create(['title' => 'Alpha Report']);
    $pageTwo = route('agreements.report-builder.index', [
        $this->agreement, 'sort' => 'report', 'direction' => 'desc', 'per_page' => 10, 'reports_page' => 2,
    ]);

    $this->actingAs($this->admin)
        ->get(route('agreements.show', [
            $this->agreement, 'report_sort' => 'report', 'report_direction' => 'desc', 'per_page' => 10,
        ]))
        ->assertOk()
        ->assertSee('Zebra Report')
        ->assertDontSee('Texas Summary')
        ->assertSee($pageTwo);

    $this->get($pageTwo)->assertRedirect(route('agreements.show', [
        $this->agreement, 'report_sort' => 'report', 'report_direction' => 'desc', 'per_page' => 10, 'reports_page' => 2,
    ]).'#reporting');

    $this->withHeader('HX-Request', 'true')
        ->get($pageTwo)
        ->assertOk()
        ->assertSee('Showing 11–12')
        ->assertDontSee('Zebra Report')
        ->assertSeeInOrder(['Texas Summary', 'Alpha Report'])
        ->assertSee(route('agreements.report-builder.index', [
            $this->agreement, 'sort' => 'report', 'direction' => 'asc', 'per_page' => 10, 'reports_page' => 1,
        ]));
});

it('pages exports of deleted drafts after the reports instead of repeating them on every page', function () {
    Report::factory()->forAgreement($this->agreement)->count(9)->create();
    ReportRequest::factory()->count(2)->create([
        'agreement_id' => $this->agreement->id,
        'report_id' => null,
        'type' => ReportType::AgreementReport,
        'format' => ReportFormat::Pdf,
        'title' => 'Orphan export',
        'file_path' => 'agreement-reports/orphan.pdf',
        'user_id' => $this->admin->id,
        'user_name' => $this->admin->name,
        'user_email' => $this->admin->email,
    ]);
    $page = fn (int $number): string => route('agreements.report-builder.index', [
        $this->agreement, 'per_page' => 10, 'reports_page' => $number,
    ]);

    $this->actingAs($this->admin)->withHeader('HX-Request', 'true');

    $this->get($page(1))->assertOk()->assertSeeInOrder(['Showing 1–10', 'of 12'])->assertDontSee('From deleted drafts');
    $this->get($page(2))->assertOk()->assertSeeInOrder(['From deleted drafts', 'Orphan export', 'Showing 11–12', 'of 12']);
});

it('returns just the reports card when changing page size on the agreement page', function () {
    $this->actingAs($this->admin)
        ->withHeaders(['HX-Request' => 'true', 'HX-Target' => 'agreement-reports'])
        ->get(route('agreements.show', [$this->agreement, 'per_page' => 10, 'page' => 1]))
        ->assertOk()
        ->assertViewIs('agreements.partials.reporting-tab')
        ->assertDontSee('id="report-new-modal"', false)
        ->assertSee('Texas Summary');
});

it('places the provider end date immediately after the provider name', function () {
    $html = view('reports.modules.print.contacts-by-provider', [
        'block' => [
            'data' => [
                'heading' => 'Contacts',
                'rows' => [[
                    'name' => 'Alpha Provider',
                    'counts' => [1 => 2],
                    'cancelled' => 1,
                    'end_date' => 'Mar 1, 2026',
                ]],
                'columns' => [['id' => 1, 'name' => 'Coaching']],
                'column_bands' => [[
                    ['id' => 1, 'name' => 'Coaching', 'cancelled' => false],
                    ['id' => null, 'name' => 'Cancelled', 'cancelled' => true],
                ]],
                'include_cancelled_column' => true,
                'cancelled_column_label' => 'Cancelled',
                'show_end_date_column' => true,
                'end_date_column_sublabel' => '',
                'column_totals' => [1 => 2],
                'cancelled_total' => 1,
            ],
        ],
        'report' => $this->report,
    ])->render();

    $row = strstr($html, 'Alpha Provider');

    expect(strpos($html, 'End date'))->toBeLessThan(strpos($html, 'Coaching'));
    expect($row)->not->toBeFalse();
    expect(strpos($row, 'Mar 1, 2026'))->toBeLessThan(strpos($row, '>2<'));
});
