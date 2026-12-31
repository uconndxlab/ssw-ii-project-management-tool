<?php

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementDeliverable;
use App\Models\ContactFamily;
use App\Models\Program;
use App\Models\SubActivity;
use App\Support\Reports\MonthAxis;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\ViewErrorBag;

beforeEach(function () {
    view()->share('errors', new ViewErrorBag);
});

it('builds a year-grouped month axis with the client month labels', function () {
    $axis = MonthAxis::build(Carbon::parse('2026-05-01'), Carbon::parse('2027-04-30'));

    expect($axis['truncated'])->toBeFalse();
    expect($axis['months'])->toHaveCount(12);
    expect($axis['months'][0])->toBe([
        'key' => '2026-05',
        'year' => 2026,
        'month' => 5,
        'label' => 'May',
    ]);
    expect($axis['months'][7]['label'])->toBe('Dec');
    expect($axis['months'][8]['label'])->toBe('Jan');
    expect(collect($axis['months'])->pluck('label')->all())->toContain('April', 'June', 'Sept');
    expect(collect($axis['months'])->pluck('label')->all())->not->toContain('Apr', 'Jun', 'Sep');
    expect($axis['years'])->toBe([
        ['year' => 2026, 'colspan' => 8],
        ['year' => 2027, 'colspan' => 4],
    ]);
    expect(MonthAxis::build(Carbon::parse('2026-05-02'), Carbon::parse('2026-05-20'))['months'])->toHaveCount(1);
});

it('returns no months when the range is missing or backwards', function () {
    $empty = [
        'months' => [],
        'years' => [],
        'truncated' => false,
    ];

    expect(MonthAxis::build(null, Carbon::parse('2026-05-01')))->toBe($empty);
    expect(MonthAxis::build(Carbon::parse('2026-06-01'), null))->toBe($empty);
    expect(MonthAxis::build(Carbon::parse('2026-06-01'), Carbon::parse('2026-05-01')))->toBe($empty);
});

it('stops the month axis at the maximum and marks it truncated', function () {
    $axis = MonthAxis::build(Carbon::parse('2020-01-01'), Carbon::parse('2022-06-01'), 24);

    expect($axis['truncated'])->toBeTrue();
    expect($axis['months'])->toHaveCount(24);
    expect($axis['months'][0]['key'])->toBe('2020-01');
    expect($axis['months'][23]['key'])->toBe('2021-12');
});

it('includes thirty-six months by default without truncating', function () {
    $axis = MonthAxis::build(Carbon::parse('2024-01-01'), Carbon::parse('2026-12-31'));

    expect($axis['truncated'])->toBeFalse();
    expect($axis['months'])->toHaveCount(36);
    expect($axis['months'][35]['key'])->toBe('2026-12');
});

it('stores only deliverable dates that override the default window', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-06-30',
        'extension_end_date' => '2026-08-31',
    ]);
    $context = ReportContext::fromReport(reportForAgreement($agreement, ['period_end' => null]));
    $module = app(ReportModuleRegistry::class)->get('deliverable');

    $defaults = $module->sanitizeConfig(['window_start' => '2026-05-01', 'window_end' => '2026-08-31'], $context);
    $custom = $module->sanitizeConfig(['window_start' => '2026-05-12', 'window_end' => '2026-06-30'], $context);

    expect($defaults['window_start'])->toBe('')
        ->and($defaults['window_end'])->toBe('');
    expect($custom['window_start'])->toBe('2026-05-12')
        ->and($custom['window_end'])->toBe('2026-06-30');
});

it('includes credited activity in the latest month when the period is longer than twenty-four months', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2024-01-01',
        'end_date' => '2026-06-30',
    ]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'target_quantity' => 10,
    ]);
    $report = reportForAgreement($agreement, [
        'period_start' => '2024-01-01',
        'period_end' => '2026-06-30',
    ]);
    reportContribution($agreement, $deliverable, Activity::factory()->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-15',
    ]), ['credited_units' => 2.5]);
    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $data = $module->resolveData([
        'deliverable_id' => $deliverable->id,
        'show_previous' => '0',
    ], ReportContext::fromReport($report));

    expect($data['axis']['truncated'])->toBeFalse();
    expect(collect($data['axis']['months'])->pluck('key')->last())->toBe('2026-06');
    expect($data['monthly_totals']['2026-06'])->toBe(2.5);
    expect($data['completed'])->toBe(2.5);
});

it('totals a deliverable by month and leaves out excluded contributions', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
    $program = Program::factory()->create(['name' => 'Foster Care']);
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create([
        'name' => 'Coaching',
        'contact_family_id' => $family->id,
    ]);
    $workshop = SubActivity::factory()->create([
        'name' => 'Workshop',
        'activity_type_id' => $type->id,
    ]);
    $agreement->programs()->attach($program);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $program->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
        'target_quantity' => 10,
        'sort_order' => 1,
    ]);
    AgreementDeliverable::factory()->for($agreement)->retired()->completionByContact()->create([
        'target_quantity' => 99,
        'sort_order' => 0,
    ]);
    $report = reportForAgreement($agreement);
    $context = ReportContext::fromReport($report);

    $workshopMay = Activity::factory()->for($type)->hasAttached($agreement)->create([
        'sub_activity_id' => $workshop->id,
        'engagement_date' => '2026-05-04',
    ]);
    $workshopLater = Activity::factory()->for($type)->hasAttached($agreement)->create([
        'sub_activity_id' => $workshop->id,
        'engagement_date' => '2026-05-18',
    ]);
    $coachingJune = Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-02',
    ]);
    reportContribution($agreement, $deliverable, $workshopMay, ['credited_units' => 2]);
    reportContribution($agreement, $deliverable, $workshopLater, ['credited_units' => 1.5]);
    reportContribution($agreement, $deliverable, $coachingJune, ['credited_units' => 4]);
    reportContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-09',
    ]), ['credited_units' => 8, 'cancelled' => true]);
    reportContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-10',
    ]), ['credited_units' => 7, 'not_yet_complete' => true]);
    reportContribution($agreement, $deliverable, Activity::factory()->for($type)->internalOnly()->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-11',
    ]), ['credited_units' => 6]);
    reportContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-04-02',
    ]), ['credited_units' => 5]);
    reportContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-07-01',
    ]), ['credited_units' => 5]);

    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $data = $module->resolveData(['show_previous' => '0'], $context);

    expect($module->sanitizeConfig(['deliverable_id' => $deliverable->id, 'heading_override' => 'Coaching'], $context)['heading_override'])->toBe('');
    expect($data['page_title'])->toBe('Coaching');
    expect($data['context'])->toBe(['Foster Care', 'Families']);
    expect($data['heading'])->toBe('Coaching (Foster Care)');
    expect($module->outlineSubtitle([], $context))->toBe('Coaching (Foster Care)');
    expect($data['unit'])->toBe('completions');
    expect($data['target'])->toBe(10.0);
    expect($data['completed'])->toBe(7.5);
    expect($data['percent'])->toBe(75.0);
    expect($data['grand_total'])->toBe(7.5);
    expect($data['rows'])->toHaveCount(2);
    expect($data['rows'][0]['label'])->toBe('Coaching');
    expect($data['rows'][0]['months'])->toBe(['2026-05' => 0.0, '2026-06' => 4.0]);
    expect($data['rows'][0]['total'])->toBe(4.0);
    expect($data['rows'][1]['label'])->toBe('Coaching › Workshop');
    expect($data['rows'][1]['months'])->toBe(['2026-05' => 3.5, '2026-06' => 0.0]);
    expect($data['rows'][1]['total'])->toBe(3.5);
    expect($data['monthly_totals'])->toBe(['2026-05' => 3.5, '2026-06' => 4.0]);

    $report->update([
        'settings_json' => [
            'exclude_internal_only' => false,
            'exclude_cancelled' => false,
            'exclude_not_yet_complete' => false,
        ],
    ]);
    $included = $module->resolveData(['show_previous' => '0'], ReportContext::fromReport($report->fresh()));

    // Everything but the cancelled 8, which never counts toward progress.
    expect($included['completed'])->toBe(20.5);

    $hidden = view($module->printView(), [
        'block' => ['data' => array_replace($data, ['show_breakdown_rows' => false])],
        'report' => $report,
    ])->render();

    expect($hidden)->toContain('7.5 of 10 completions<')->toContain('75%')->toContain('Total');
    expect($hidden)->not->toContain('Workshop');
});

it('credits allotted days, allotted hours, or observed hours', function () {
    $agreement = Agreement::factory()->create();
    $report = reportForAgreement($agreement);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $activity = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-05-12']);

    $days = AgreementDeliverable::factory()->for($agreement)->allottedTimeByUser('days')->create([
        'target_quantity' => 8,
    ]);
    reportContribution($agreement, $days, $activity, [
        'credited_allotted_days' => 1.5,
        'credited_allotted_hours' => 99,
        'credited_hours' => 99,
    ]);
    reportContribution($agreement, $days, Activity::factory()->hasAttached($agreement)->create([
        'engagement_date' => '2026-05-20',
    ]), [
        'credited_allotted_days' => 2.5,
    ]);

    $hours = AgreementDeliverable::factory()->for($agreement)->allottedTimeByUser('hours')->create([
        'target_quantity' => 10,
    ]);
    reportContribution($agreement, $hours, $activity, [
        'credited_allotted_hours' => 3,
        'credited_allotted_days' => 9,
    ]);

    $observed = AgreementDeliverable::factory()->for($agreement)->observedTimeByContact()->create([
        'target_quantity' => 12,
    ]);
    reportContribution($agreement, $observed, $activity, [
        'credited_hours' => 6,
        'credited_allotted_hours' => 9,
        'credited_units' => 9,
    ]);

    $dayData = $module->resolveData(['deliverable_id' => $days->id], $context);
    $hourData = $module->resolveData(['deliverable_id' => $hours->id], $context);
    $observedData = $module->resolveData(['deliverable_id' => $observed->id], $context);

    expect($dayData['unit'])->toBe('days');
    expect($dayData['completed'])->toBe(4.0);
    expect($dayData['percent'])->toBe(50.0);
    expect($hourData['unit'])->toBe('hours');
    expect($hourData['completed'])->toBe(3.0);
    expect($observedData['unit'])->toBe('hours');
    expect($observedData['completed'])->toBe(6.0);
});

it('uses the module window and never swaps a retired deliverable for another one', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-06-30',
        'extension_end_date' => '2026-08-31',
    ]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'target_quantity' => 5,
        'sort_order' => 2,
    ]);
    $retired = AgreementDeliverable::factory()->for($agreement)->retired()->completionByContact()->create([
        'target_quantity' => 80,
        'sort_order' => 1,
    ]);
    $report = reportForAgreement($agreement, [
        'period_start' => '2026-05-01',
        'period_end' => '2026-07-31',
    ]);
    $may = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-05-12']);
    $june = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-06-12']);
    reportContribution($agreement, $deliverable, $may, ['credited_units' => 1]);
    reportContribution($agreement, $deliverable, $june, ['credited_units' => 4]);
    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $context = ReportContext::fromReport($report);

    $window = $module->resolveData([
        'window_start' => '2026-05-01',
        'window_end' => 'not-a-date',
        'deliverable_id' => $deliverable->id,
    ], $context);
    $clean = $module->sanitizeConfig(['window_end' => '2026-02-31', 'window_start' => '2026-05-01'], $context);
    $limited = $module->resolveData([
        'deliverable_id' => $deliverable->id,
        'window_start' => '2026-05-01',
        'window_end' => '2026-05-31',
        'heading_override' => 'May only',
    ], $context);
    $missing = $module->resolveData(['deliverable_id' => $retired->id], $context);
    $neverChosen = $module->resolveData(['deliverable_id' => null], $context);
    $open = $module->resolveData(['deliverable_id' => $deliverable->id], ReportContext::fromReport(reportForAgreement($agreement, [
        'period_start' => null,
        'period_end' => null,
    ])));

    expect($window['completed'])->toBe(5.0);
    expect($clean['window_start'])->toBe('');
    expect($clean['window_end'])->toBe('');
    expect($limited['completed'])->toBe(1.0);
    expect($limited['heading'])->toBe('May only');
    expect($module->outlineSubtitle(['heading_override' => 'May only'], $context))->toBe('May only');
    expect($missing['deliverable'])->toBeNull();
    expect($missing['heading'])->toBe($retired->reportLabel());
    expect($neverChosen['deliverable']['id'])->toBe($deliverable->id);
    expect($open['period_label'])->toBe('January 1, 2026 – August 31, 2026');
    expect($open['completed'])->toBe(5.0);
});

it('counts credit from before the window in a Prev. column unless it is switched off', function () {
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['target_quantity' => 10]);
    $report = reportForAgreement($agreement);
    foreach (['2026-03-10' => 2, '2026-04-30' => 1, '2026-05-01' => 3] as $date => $units) {
        reportContribution($agreement, $deliverable, Activity::factory()->hasAttached($agreement)->create(['engagement_date' => $date]), ['credited_units' => $units]);
    }
    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $context = ReportContext::fromReport($report);

    $on = $module->resolveData(['deliverable_id' => $deliverable->id], $context);
    $off = $module->resolveData(['deliverable_id' => $deliverable->id, 'show_previous' => '0'], $context);
    $report->blocks()->create(['type' => 'deliverable', 'config' => ['deliverable_id' => $deliverable->id]]);
    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($on['completed'])->toBe(6.0);
    expect($on['previous_total'])->toBe(3.0);
    expect($on['show_previous_column'])->toBeTrue();
    expect($on['grand_total'])->toBe(6.0);
    expect($off['completed'])->toBe(3.0);
    expect($off['show_previous_column'])->toBeFalse();
    expect($html)->toContain('>Prev.</th>', '<p class="section-meta">')->not->toContain('section-eyebrow');
});

it('hides the date range under the heading when it is switched off', function () {
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    AgreementDeliverable::factory()->for($agreement)->completionByContact()->create();
    $report = reportForAgreement($agreement, ['period_start' => null, 'period_end' => null]);
    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $render = fn (array $config): string => view($module->printView(), [
        'block' => ['data' => $module->resolveData($config, ReportContext::fromReport($report))],
    ])->render();

    expect($render([]))->toContain('January 1, 2026 – December 31, 2026');
    expect($render(['show_date_range' => '0']))->not->toContain('January 1, 2026');
});

it('leaves the deliverable page empty when none are active', function () {
    $report = reportForAgreement(Agreement::factory()->create());

    $data = app(ReportModuleRegistry::class)->get('deliverable')->resolveData([], ReportContext::fromReport($report));

    expect($data['deliverable'])->toBeNull();
    expect($data['percent'])->toBeNull();
    expect($data['deliverable_options'])->toBe([]);
});

it('names a deliverable from its activity type, family, and program', function () {
    $agreement = Agreement::factory()->create();
    $program = Program::factory()->create(['name' => 'FOCUS']);
    $family = ContactFamily::factory()->create(['name' => 'Implementation Support']);
    $type = ActivityType::factory()->create([
        'name' => 'Organization Meeting',
        'contact_family_id' => $family->id,
    ]);
    $sub = SubActivity::factory()->create([
        'name' => 'Intake',
        'activity_type_id' => $type->id,
    ]);

    $full = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $program->id,
        'activity_type_id' => $type->id,
        'sub_activity_id' => $sub->id,
        'contact_family_id' => $family->id,
    ]);
    $familyOnly = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $program->id,
        'contact_family_id' => $family->id,
    ]);
    $empty = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create();

    expect($full->reportTitle())->toBe('Organization Meeting › Intake');
    expect($full->reportContext())->toBe(['FOCUS', 'Implementation Support']);
    expect($full->reportLabel())->toBe('Organization Meeting › Intake (FOCUS)');
    expect($familyOnly->reportTitle())->toBe('Implementation Support');
    expect($familyOnly->reportContext())->toBe(['FOCUS']);
    expect($familyOnly->reportLabel())->toBe('Implementation Support (FOCUS)');
    expect($empty->reportTitle())->toBe('Deliverable');
    expect($empty->reportContext())->toBe([]);
    expect($empty->reportLabel())->toBe('Deliverable');
});

it('wraps a twelve month deliverable calendar into two tables', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create();
    $report = reportForAgreement($agreement, [
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
    ]);
    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $data = $module->resolveData([
        'deliverable_id' => $deliverable->id,
    ], ReportContext::fromReport($report));
    $html = view($module->printView(), [
        'block' => ['data' => $data],
        'report' => $report,
    ])->render();

    $parts = explode('class="matrix matrix-chunk"', $html);

    expect($parts)->toHaveCount(3);
    expect(substr_count($html, 'class="matrix-gap"'))->toBe(1);
    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, 'data-page-continued'))->toBe(1);
    expect($parts[1])->toContain('>Jan<')->toContain('>June<')->not->toContain('>July<')->not->toContain('>Total</th>')->not->toContain('continued');
    expect($parts[2])->toContain('>July<')->toContain('>Dec<')->toContain('>Total</th>')->toContain('continued');
    expect(substr_count($html, '>Total</th>'))->toBe(1);
    expect(substr_count($html, '>Total</td>'))->toBe(2);
});

it('fits a twelve month deliverable calendar on one landscape table', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create();
    $portrait = reportForAgreement($agreement, [
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
    ]);
    $landscape = reportForAgreement($agreement, [
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
    ]);
    $portrait->blocks()->create([
        'type' => 'deliverable',
        'config' => [
            'deliverable_id' => $deliverable->id,
            'orientation' => 'portrait',
        ],
    ]);
    $landscape->blocks()->create([
        'type' => 'deliverable',
        'config' => [
            'deliverable_id' => $deliverable->id,
            'orientation' => 'landscape',
        ],
    ]);

    $portraitHtml = app(ReportPdfRenderer::class)->renderHtml($portrait);
    $landscapeHtml = app(ReportPdfRenderer::class)->renderHtml($landscape);

    expect(substr_count($portraitHtml, 'class="matrix matrix-chunk"'))->toBe(2);
    expect($portraitHtml)->toContain('width: 186mm');
    expect(substr_count($landscapeHtml, 'class="matrix matrix-chunk"'))->toBe(1);
    expect($landscapeHtml)->toContain('width: 250mm')->toContain('>Jan<')->toContain('>Dec<');
});

it('adds one deliverable block per active deliverable in sort order', function () {
    $agreement = Agreement::factory()->create();
    $later = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['sort_order' => 2]);
    $sooner = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['sort_order' => 1]);
    AgreementDeliverable::factory()->for($agreement)->retired()->completionByContact()->create(['sort_order' => 0]);
    $report = reportForAgreement($agreement);

    $blocks = app(ReportModuleRegistry::class)->starterBlocks(ReportContext::fromReport($report));

    expect(array_column($blocks, 'type'))->toBe([
        'title_page',
        'deliverable',
        'deliverable',
        'strengths',
        'action_items',
        'contact_list',
        'contact_details',
    ]);
    expect($blocks[1]['config']['deliverable_id'])->toBe($sooner->id);
    expect($blocks[2]['config']['deliverable_id'])->toBe($later->id);
});
