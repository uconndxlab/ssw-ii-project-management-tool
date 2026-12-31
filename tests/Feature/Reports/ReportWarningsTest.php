<?php

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementDeliverable;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Report;
use App\Models\ReportBlock;
use App\Models\ReportRequest;
use App\Models\User;
use App\Support\Reports\ReportExportCheck;
use App\Support\Reports\ReportIssue;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

function warningsReport(?Agreement $agreement = null): Report
{
    return Report::factory()->forAgreement($agreement ?? Agreement::factory()->create())->create([
        'period_start' => '2026-01-01',
        'period_end' => '2026-06-30',
    ]);
}

/**
 * @param  array<string, mixed>  $config
 * @return list<array{0: string, 1: string, 2: bool}> Each issue's field, title and whether it stops the export.
 */
function sectionIssues(Report $report, string $type, array $config): array
{
    $report->blocks()->delete();
    $report->blocks()->create(['type' => $type, 'config' => $config]);
    [$block] = app(ReportPdfRenderer::class)->resolveBlocks($report->load('blocks'));

    return array_map(fn (ReportIssue $issue): array => [$issue->field, $issue->title, $issue->stops], $block['issues']);
}

it('checks each section\'s own dates against each other and the report', function (string $type, string $start, string $end, array $base) {
    $agreement = Agreement::factory()->create();
    $deliverable = AgreementDeliverable::factory()->for($agreement)->create();
    $type === 'deliverable' && $base = ['deliverable_id' => $deliverable->id];
    $report = warningsReport($agreement);
    $period = fn (string $from, string $to): array => array_values(array_filter(
        sectionIssues($report, $type, $base + [$start => $from, $end => $to]),
        fn (array $issue): bool => $issue[0] === 'period',
    ));

    expect($period('', ''))->toBe([])
        ->and($period('2026-02-01', '2026-03-31'))->toBe([])
        ->and($period('2026-04-01', '2026-03-31'))->toBe([['period', 'The end date is before the start date', true]])
        // Only one date is set, and the report's own end comes before it.
        ->and($period('2026-08-01', ''))->toBe([['period', 'The end date is before the start date', true]])
        ->and($period('2025-12-01', '2026-03-31'))->toBe([['period', 'These dates go outside the report period', false]])
        ->and($period('', '2026-07-01'))->toBe([['period', 'These dates go outside the report period', false]])
        ->and($period('0026-02-01', ''))->toBe([['period', 'The year must be from 2000 to 2100', true]])
        ->and($period('', '2101-01-01'))->toBe([['period', 'The year must be from 2000 to 2100', true]]);
})->with([
    'deliverable' => ['deliverable', 'window_start', 'window_end', []],
    'custom table' => ['custom_deliverable', 'window_start', 'window_end', []],
    'title page' => ['title_page', 'period_start', 'period_end', []],
]);

it('ignores title page dates that custom text replaces', function () {
    $issues = sectionIssues(warningsReport(), 'title_page', [
        'period_start' => '2026-04-01',
        'period_end' => '2026-03-01',
        'period_display' => 'custom',
        'period_label_override' => 'Spring 2026',
        'custom_people' => ['Ada'],
    ]);

    expect($issues)->toBe([]);
});

it('warns when a section has nothing to print', function (string $type, array $config, array $issue) {
    expect(sectionIssues(warningsReport(), $type, $config))->toBe([$issue]);
})->with([
    'title page people' => ['title_page', [], ['people_source', 'No national coaches found for this report', false]],
    'chosen people' => ['title_page', ['people_source' => 'custom'], ['people_source', 'Nobody is chosen', false]],
    'strengths' => ['strengths', ['groups' => []], ['groups', 'Nothing is listed', false]],
    'contact list' => ['contact_list', [], ['', 'No activities in this period', false]],
    'contact details' => ['contact_details', [], ['', 'No activities in this period', false]],
    'activity types' => ['contacts_by_provider', ['activity_type_ids' => []], ['activity_type_ids', 'No activity types selected', false]],
    'candidates' => ['certification_progress', ['candidate_ids' => [], 'certificate_ids' => []], ['candidate_ids', 'No candidates selected', false]],
    'table rows' => ['custom_deliverable', ['activity_type_ids' => []], ['activity_type_ids', 'No rows selected', false]],
]);

it('checks the certification year against the agreement and the report', function (int|string $year, ?string $title, bool $stops = true) {
    $agreement = Agreement::factory()->create(['start_date' => '2025-07-01', 'end_date' => '2026-12-31', 'extension_end_date' => '2027-04-30']);

    $issues = array_filter(
        sectionIssues(warningsReport($agreement), 'certification_progress', ['year' => $year]),
        fn (array $issue): bool => $issue[0] === 'year',
    );

    expect(array_values($issues))->toBe($title === null ? [] : [['year', $title, $stops]]);
})->with([
    'before the agreement' => [2024, 'The year is outside the agreement'],
    'the first year' => [2025, null],
    'the last year of the report' => [2026, null],
    'the extension, after the report' => [2027, 'The report ends before 2027', false],
    'after the extension' => [2028, 'The year is outside the agreement'],
    'three digits' => ['202', 'The year is outside the agreement'],
    'five digits' => ['20266', 'The year is outside the agreement'],
]);

it('only rules out typing mistakes in the certification year when the agreement has no dates', function (int $year, bool $refused) {
    $issues = sectionIssues(warningsReport(), 'certification_progress', ['year' => $year]);

    expect(in_array(['year', 'The year is outside the agreement', true], $issues, true))->toBe($refused);
})->with([
    [1999, true],
    [2000, false],
    [2100, false],
    [2101, true],
]);

it('checks the provider end dates only while their column prints', function (bool $shown, array $expected) {
    $agreement = Agreement::factory()->create();
    $provider = Organization::factory()->hasAttached($agreement)->create();

    $issues = array_filter(
        sectionIssues(warningsReport($agreement), 'contacts_by_provider', [
            'show_end_date_column' => $shown,
            'organization_end_dates' => [$provider->id => '0026-08-15'],
        ]),
        fn (array $issue): bool => $issue[0] === 'organization_end_dates',
    );

    expect(array_values($issues))->toBe($expected);
})->with([
    'column on' => [true, [['organization_end_dates', 'The year must be from 2000 to 2100', true]]],
    'column off' => [false, []],
]);

it('warns when contact details would print without titles', function () {
    $agreement = Agreement::factory()->create();
    Activity::factory()->for(ActivityType::factory())->hasAttached($agreement)->create(['engagement_date' => '2026-03-01']);

    $issues = sectionIssues(warningsReport($agreement), 'contact_details', [
        'show_family' => false,
        'show_activity_type' => false,
        'show_sub_activity' => false,
    ]);

    expect($issues)->toBe([['levels', 'No activity details selected', false]]);
});

it('stops the export for a list whose program left the agreement', function () {
    $agreement = Agreement::factory()->create();
    $program = Program::factory()->create(['name' => 'Harbor Program']);
    $config = ['groups' => [[
        'key' => 'program-'.$program->id,
        'label' => 'Harbor Program',
        'program_id' => $program->id,
        'items' => ['Strong start'],
    ]]];

    $report = warningsReport($agreement);
    expect(sectionIssues($report, 'strengths', $config))->toBe([['groups.program-'.$program->id, 'Harbor Program is no longer on this agreement', true]]);

    $agreement->programs()->attach($program);
    expect(sectionIssues($report->fresh(), 'strengths', $config))->toBe([]);
});

it('refuses to save an end date before the start date', function () {
    $agreement = Agreement::factory()->create();
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'title_page', 'config' => []]);
    $this->actingAs(createSystemAdmin());
    $save = fn (string $end) => $this->putJson(
        route('agreements.report-builder.blocks.update', [$agreement, $report, $block]),
        ['version' => $block->fresh()->version, 'config' => ['period_start' => '2026-04-01', 'period_end' => $end]],
    );

    $save('2026-03-31')->assertJsonValidationErrors(['config.period' => 'The end date is before the start date.']);
    expect($block->fresh()->config)->toBe([]);

    $save('2026-04-30')->assertOk();
    expect($block->fresh()->config['period_end'])->toBe('2026-04-30');
});

it('refuses to save a certification year outside the agreement', function () {
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2027-04-30']);
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'certification_progress', 'config' => ['year' => 2026]]);
    $this->actingAs(createSystemAdmin());
    $save = fn (string $year) => $this->putJson(
        route('agreements.report-builder.blocks.update', [$agreement, $report, $block]),
        ['version' => $block->fresh()->version, 'config' => ['year' => $year]],
    );

    $save('1900')->assertJsonValidationErrors(['config.year' => 'The year is outside the agreement.']);
    expect($block->fresh()->config)->toBe(['year' => 2026]);

    // The report ends in 2026, which only warns.
    $save('2027')->assertOk();
    expect($block->fresh()->config['year'])->toBe(2027);
});

it('keeps a certification year saved before the limits and stops the export', function () {
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'certification_progress', 'config' => ['year' => 1900]]);
    $this->actingAs(createSystemAdmin());

    $this->postJson(route('agreements.report-builder.export', [$agreement, $report]))
        ->assertJsonValidationErrors(['blocks' => 'The year is outside the agreement. Use 2026.']);

    $this->getJson(route('agreements.report-builder.blocks.edit', [$agreement, $report, $block]))
        ->assertOk()
        ->assertJsonPath('editor_html', fn (string $html): bool => str_contains($html, 'min="1" name="config[year]" value="1900"'));
});

it('checks section dates against report dates saved a moment earlier', function () {
    $agreement = Agreement::factory()->create();
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'title_page', 'config' => []]);
    $this->actingAs(createSystemAdmin());

    // Someone shortens the report after this request has read it, just before it takes the lock.
    $shortened = false;
    DB::beforeExecuting(function (string $query) use (&$shortened, $report): void {
        if (! $shortened && str_contains($query, 'for update')) {
            $shortened = true;
            Report::query()->whereKey($report->id)->update(['period_end' => '2026-03-31']);
        }
    });

    $this->putJson(
        route('agreements.report-builder.blocks.update', [$agreement, $report, $block]),
        ['version' => $block->fresh()->version, 'config' => ['period_start' => '2026-04-01']],
    )->assertJsonValidationErrors('config.period');
    expect($shortened)->toBeTrue()
        ->and($block->fresh()->config)->toBe([]);
});

it('refuses to duplicate a section whose unsaved dates end before they start', function () {
    $agreement = Agreement::factory()->create();
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'custom_deliverable', 'config' => []]);

    $this->actingAs(createSystemAdmin())->postJson(
        route('agreements.report-builder.blocks.duplicate', [$agreement, $report, $block]),
        ['drafts' => json_encode([$block->id => 'config[window_start]=2026-04-01&config[window_end]=2026-03-01'])],
    )->assertJsonValidationErrors(['type' => 'The end date is before the start date.']);

    expect($report->blocks()->count())->toBe(1);
});

it('stops the export when a blank report date is filled by an agreement date that comes too early', function () {
    $agreement = Agreement::factory()->create(['start_date' => '2025-07-01', 'end_date' => '2026-06-30']);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->create();
    $report = Report::factory()->forAgreement($agreement)->create(['period_start' => '2026-07-01', 'period_end' => null]);

    expect(sectionIssues($report, 'deliverable', ['deliverable_id' => $deliverable->id]))
        ->toBe([['', 'The report ends before it starts', true]]);
});

it('exports with warnings but not with dates that end before they start', function () {
    Storage::fake();
    $agreement = Agreement::factory()->create();
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'title_page', 'config' => ['period_start' => '2026-04-01', 'period_end' => '2026-03-01']]);
    $this->actingAs(createSystemAdmin());
    $export = fn () => $this->post(route('agreements.report-builder.export', [$agreement, $report]));

    $export()->assertSessionHas('error');

    $block->update(['config' => ['period_start' => '2025-04-01']]);
    $export()->assertOk()->assertDownload();
});

it('refuses to export a report that was changed after it was checked', function (Closure $change) {
    Storage::fake();
    $agreement = Agreement::factory()->create();
    $report = warningsReport($agreement);
    $first = $report->blocks()->create(['type' => 'title_page', 'position' => 0, 'config' => ['custom_people' => ['Ada']]]);
    $second = $report->blocks()->create(['type' => 'strengths', 'position' => 1, 'config' => []]);
    $this->actingAs(createSystemAdmin());
    $export = fn (string $revision) => $this->post(route('agreements.report-builder.export', [$agreement, $report]), ['revision' => $revision]);
    $checked = $report->fresh()->revision();
    $this->postJson(route('agreements.report-builder.preview', [$agreement, $report]))
        ->assertOk()
        ->assertJsonPath('export_html', fn (string $html): bool => str_contains($html, 'name="revision" value="'.$checked.'"'));

    $change($agreement, $report, $first, $second)->assertOk();

    $export($checked)->assertSessionHas('error', 'This report changed after you checked it. Look it over and export again.');
    expect(ReportRequest::query()->count())->toBe(0);
    $export($report->fresh()->revision())->assertOk()->assertDownload();
})->with([
    'a section was saved' => [fn (Agreement $agreement, Report $report, ReportBlock $first): TestResponse => test()->putJson(
        route('agreements.report-builder.blocks.update', [$agreement, $report, $first]),
        ['version' => $first->refresh()->version, 'config' => ['subtitle' => 'New']],
    )],
    'the settings were saved' => [fn (Agreement $agreement, Report $report): TestResponse => test()->patchJson(
        route('agreements.report-builder.update', [$agreement, $report]),
        ['version' => $report->refresh()->version, 'title' => 'New title'],
    )],
    'the sections were reordered' => [fn (Agreement $agreement, Report $report, ReportBlock $first, ReportBlock $second): TestResponse => test()->postJson(
        route('agreements.report-builder.blocks.reorder', [$agreement, $report]),
        ['block_ids' => [$second->id, $first->id]],
    )],
]);

it('hides an ignored warning until what it says changes', function () {
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'title_page', 'config' => ['period_start' => '2025-12-01', 'custom_people' => ['Ada']]]);
    $report->forceFill(['updated_at' => '2026-06-01 12:00:00'])->saveQuietly();
    $this->actingAs(createSystemAdmin());
    $ignore = fn (string $key, bool $ignored) => $this->postJson(
        route('agreements.report-builder.warnings', [$agreement, $report]),
        ['key' => $key, 'ignored' => $ignored],
    );
    $issue = app(ReportPdfRenderer::class)->resolveBlocks($report)[0]['issues'][0];
    $key = $issue->key($block->id);

    $ignored = $ignore($key, true)->assertOk();
    expect($ignored->json('outline_html'))->not->toContain('data-issue-mark')
        ->and($ignored->json('export_html'))->toContain('1 ignored warning', 'Restore')->not->toContain('Worth a look')
        ->and($report->fresh()->updated_at->toDateString())->toBe('2026-06-01');

    // The report now covers other dates, so the warning says something else.
    $report->update(['period_end' => '2026-05-31']);
    $changed = $this->postJson(route('agreements.report-builder.preview', [$agreement, $report]))->assertOk();
    expect($changed->json('outline_html'))->toContain('data-issue-mark')
        ->and($changed->json('export_html'))->toContain('Worth a look')->not->toContain('1 ignored warning');

    $report->update(['period_end' => '2026-06-30']);
    expect($ignore($key, false)->assertOk()->json('outline_html'))->toContain('data-issue-mark')
        ->and($report->fresh()->ignored_warnings)->toBe([]);
});

it('never lets an ignored key hide something that stops the export', function () {
    $agreement = Agreement::factory()->create();
    $report = warningsReport($agreement);
    $block = $report->blocks()->create(['type' => 'title_page', 'config' => ['period_start' => '2026-04-01', 'period_end' => '2026-03-01', 'custom_people' => ['Ada']]]);
    $key = app(ReportPdfRenderer::class)->resolveBlocks($report)[0]['issues'][0]->key($block->id);
    $this->actingAs(createSystemAdmin());

    $response = $this->postJson(route('agreements.report-builder.warnings', [$agreement, $report]), ['key' => $key, 'ignored' => true])->assertOk();

    expect($response->json('outline_html'))->toContain('Stops the export');
    $this->postJson(route('agreements.report-builder.export', [$agreement, $report]))->assertJsonValidationErrors('blocks');
});

it('only lets people who can edit the report ignore its warnings', function () {
    $report = warningsReport();

    $this->actingAs(User::factory()->create())
        ->postJson(route('agreements.report-builder.warnings', [$report->reportable, $report]), ['key' => str_repeat('a', 40), 'ignored' => true])
        ->assertForbidden();
});

it('checks the report period against the agreement', function (?string $start, ?string $end, ?string $title) {
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-06-30', 'extension_end_date' => '2026-12-31']);
    $report = Report::factory()->forAgreement($agreement)->create(['period_start' => $start, 'period_end' => $end]);

    $titles = array_map(fn (array $row): string => $row['issue']->title, ReportExportCheck::rows($report, [])['warnings']);

    expect($titles)->toBe($title === null ? [] : [$title]);
})->with([
    'inside, using the extension' => ['2026-01-01', '2026-12-31', null],
    'past the end' => ['2026-01-01', '2027-01-01', 'The report period goes outside the agreement'],
    'before the start' => ['2025-12-31', '2026-02-01', 'The report period goes outside the agreement'],
    'no dates' => [null, null, 'The report has no start or end date'],
    'no end' => ['2026-01-01', null, 'The report has no end date'],
]);

it('marks sections with issues in the list', function () {
    $agreement = Agreement::factory()->create();
    $report = warningsReport($agreement);
    $report->blocks()->create(['type' => 'strengths', 'config' => [], 'position' => 0]);
    $report->blocks()->create(['type' => 'title_page', 'config' => ['period_start' => '2026-08-01', 'custom_people' => ['Ada']], 'position' => 1]);

    $this->actingAs(createSystemAdmin())
        ->get(route('agreements.report-builder.edit', [$agreement, $report]))
        ->assertSeeInOrder(['Warning: Nothing is listed.', 'Stops the export: The end date is before the start date.']);
});
