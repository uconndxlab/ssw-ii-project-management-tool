<?php

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementDeliverable;
use App\Models\ContactFamily;
use App\Models\DeliverableContribution;
use App\Models\Report;
use App\Models\SubActivity;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Support\Facades\DB;

it('ticks every selectable activity type by default and keeps only selectable ones', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Training']);
    $type = ActivityType::factory()->for($family)->create(['name' => 'Workshop']);
    $contractedOnly = ActivityType::factory()->for(ContactFamily::factory()->create(['name' => 'Coaching']))->create(['name' => 'Session']);
    Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-04-10']);
    AgreementDeliverable::factory()->for($agreement)->for($contractedOnly)->completionByContact()->create();
    $outside = ActivityType::factory()->create();
    $module = app(ReportModuleRegistry::class)->get('activity_summary');
    $context = activitySummaryContext($agreement);

    $clean = $module->sanitizeConfig([
        'heading' => ' Deliverable Summary ',
        'activity_type_ids' => [$outside->id, (string) $type->id, $type->id],
        'group_by' => 'program',
        'measure' => 'time',
        'window_start' => '2026-05-01',
        'window_end' => '2026-06-30',
    ], $context);

    expect($module->label())->toBe('Custom Deliverable Table');
    expect($module->defaultConfig($context))->toBe([
        'heading' => '',
        'activity_type_ids' => [$contractedOnly->id, $type->id],
        'group_by' => 'family_type',
        'measure' => 'count',
        'show_previous' => true,
        'window_start' => '',
        'window_end' => '',
    ]);
    expect($clean)->toBe(array_replace($module->defaultConfig($context), ['activity_type_ids' => [$type->id]]));
    $data = $module->resolveData($clean, $context);
    expect($data['activity_families'])->toBe([
        ['id' => (string) $contractedOnly->contact_family_id, 'name' => 'Coaching'],
        ['id' => (string) $family->id, 'name' => 'Training'],
    ]);
    expect($data['available_activity_types'])->toBe([
        ['id' => $contractedOnly->id, 'name' => 'Session', 'group' => (string) $contractedOnly->contact_family_id],
        ['id' => $type->id, 'name' => 'Workshop', 'group' => (string) $family->id],
    ]);
    expect($module->outlineSubtitle(['measure' => 'observed_hours', 'activity_type_ids' => [$type->id]], $context))
        ->toBe('Observed hours · 1 of 2 types');
    expect($module->outlineSubtitle($module->defaultConfig($context), $context))->toBe('Completions · All types');
});

it('shows only ticked activity types, nothing when none are ticked, and disambiguates listed types', function () {
    $agreement = Agreement::factory()->create();
    $alpha = ContactFamily::factory()->create(['name' => 'Alpha']);
    $zebra = ContactFamily::factory()->create(['name' => 'Zebra']);
    $first = ActivityType::factory()->for($alpha)->create(['name' => 'Visit']);
    $second = ActivityType::factory()->for($zebra)->create(['name' => 'Visit']);
    $call = ActivityType::factory()->for($zebra)->create(['name' => 'Call']);
    foreach ([[$first, '2026-05-07', 2], [$second, '2026-06-21', 3], [$call, '2026-06-22', 1]] as [$type, $date, $units]) {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => $date]);
        $target = AgreementDeliverable::factory()->for($agreement)->for($type)->completionByContact()->create(['target_quantity' => 5]);
        activitySummaryCredit($target, $activity, ['credited_units' => $units]);
    }

    $nested = activitySummaryData($agreement);
    $flat = activitySummaryData($agreement, ['group_by' => 'activity_type']);
    $families = activitySummaryData($agreement, ['group_by' => 'family', 'activity_type_ids' => [$second->id, $call->id]]);
    $types = activitySummaryData($agreement, ['group_by' => 'activity_type', 'activity_type_ids' => [$second->id]]);

    expect(array_column($nested['rows'], 'label'))->toBe(['Alpha', 'Visit', 'Zebra', 'Call', 'Visit']);
    expect(array_column($nested['rows'], 'level'))->toBe(['family', 'type', 'family', 'type', 'type']);
    expect($nested['rows'][4]['months'])->toBe(['2026-05' => 0.0, '2026-06' => 3.0]);
    expect($nested['monthly_totals'])->toBe(['2026-05' => 2.0, '2026-06' => 4.0]);
    expect($nested['grand_total'])->toBe(6.0);
    expect($nested['show_contracted_column'])->toBeTrue();
    expect($nested['show_previous_column'])->toBeFalse();
    expect(array_column($flat['rows'], 'label'))->toBe(['Call', 'Visit (Alpha)', 'Visit (Zebra)']);
    expect(array_column($families['rows'], 'label'))->toBe(['Zebra']);
    expect($families['grand_total'])->toBe(4.0);
    expect(array_column($types['rows'], 'label'))->toBe(['Visit']);
    expect($types['grand_total'])->toBe(3.0);
    expect(activitySummaryData($agreement, ['activity_type_ids' => []])['rows'])->toBe([]);
    expect(activitySummaryData($agreement, ['window_end' => '2026-05-31'])['grand_total'])->toBe(2.0);
});

it('uses credited observed hours, allotted hours and allotted days in the selected unit', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $days = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-01']);
    $hours = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-06-30']);
    $loggedActivity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-06-01']);
    $observedTarget = AgreementDeliverable::factory()->for($agreement)->observedTimeByContact()->create(['target_quantity' => 12]);
    $hourTarget = AgreementDeliverable::factory()->for($agreement)->allottedTimeByUser()->create(['target_quantity' => 15]);
    activitySummaryCredit($observedTarget, $loggedActivity, ['credited_hours' => 3.75]);
    activitySummaryCredit($hourTarget, $hours, ['credited_allotted_hours' => 5]);
    $dayTarget = AgreementDeliverable::factory()->for($agreement)->allottedTimeByUser('days')->create(['target_quantity' => 9]);
    activitySummaryCredit($dayTarget, $days, ['credited_allotted_days' => 4.5]);

    $count = activitySummaryData($agreement);
    $logged = activitySummaryData($agreement, ['measure' => 'observed_hours']);
    $allotted = activitySummaryData($agreement, ['measure' => 'allotted_hours']);
    $dayTotals = activitySummaryData($agreement, ['measure' => 'allotted_days']);

    expect($count['grand_total'])->toBe(0.0);
    expect($count['rows'])->toBe([]);
    expect($count['uncontracted_types'])->toBe([$type->name]);
    expect($count['contracted'])->toBeNull();
    expect($logged['grand_total'])->toBe(3.75);
    expect($logged['contracted'])->toBe(12.0);
    expect($allotted['grand_total'])->toBe(5.0);
    expect($allotted['contracted'])->toBe(15.0);
    expect($dayTotals['monthly_totals'])->toBe(['2026-05' => 4.5, '2026-06' => 0.0]);
    expect($dayTotals['completed'])->toBe(4.5);
    expect($dayTotals['contracted'])->toBe(9.0);
    expect($dayTotals['percent'])->toBe(50.0);
});

it('uses the broadest matching contract for both the table and the grid', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $type = ActivityType::factory()->for($family)->create(['name' => 'TypeA']);
    $sibling = ActivityType::factory()->for($family)->create(['name' => 'TypeB']);
    $sub = SubActivity::factory()->for($type)->create();
    $first = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05']);
    $second = Activity::factory()->for($sibling)->hasAttached($agreement)->create(['engagement_date' => '2026-05-06']);
    $targets = AgreementDeliverable::factory()->for($agreement)->completionByContact();
    $familyTarget = $targets->for($family)->create(['target_quantity' => 24]);
    activitySummaryCredit($familyTarget, $first, ['credited_units' => 1]);
    activitySummaryCredit($familyTarget, $second, ['credited_units' => 1]);
    $targets->for($family)->for($type)->create(['target_quantity' => 10]);
    $targets->for($family)->for($type)->for($sub)->create(['target_quantity' => 7]);
    $targets->retired()->create(['target_quantity' => 100]);
    AgreementDeliverable::factory()->for($agreement)->observedTimeByContact()->create(['target_quantity' => 80]);

    $all = activitySummaryData($agreement);
    $partial = activitySummaryData($agreement, ['activity_type_ids' => [$type->id]]);

    expect(array_column($all['rows'], 'label'))->toBe(['Fam']);
    expect($all['rows'][0])->toMatchArray(['level' => 'family', 'total' => 2.0, 'contracted' => 24.0]);
    expect($all['uncontracted_types'])->toBe([]);
    expect($all['contracts'][0])->toMatchArray(['label' => 'Fam', 'completed' => 2.0, 'contracted' => 24.0, 'percent' => 8.3, 'items' => []]);
    expect(activitySummaryData($agreement, ['group_by' => 'activity_type'])['rows'])->toBe($all['rows']);
    expect($all['percent'])->toBe(8.3);
    expect($partial['contracted'])->toBe(10.0);
    expect(array_column($partial['contracts'], 'label'))->toBe(['Fam']);
    expect(array_column($partial['contracts'][0]['items'], 'label'))->toBe(['TypeA']);

    $wholeTarget = $targets->create(['target_quantity' => 40]);
    $third = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-06-01']);
    activitySummaryCredit($wholeTarget, $third, ['credited_units' => 7]);
    $whole = activitySummaryData($agreement);
    expect($whole['contracted'])->toBe(40.0);
    expect($whole['uncontracted_types'])->toBe([]);
    expect(array_column($whole['rows'], 'label'))->toBe(['Whole agreement']);
    expect($whole['rows'][0])->toMatchArray(['level' => 'family', 'total' => 7.0, 'contracted' => 40.0]);
    expect(array_column($whole['contracts'], 'label'))->toBe(['Whole agreement']);
    expect(activitySummaryData($agreement, ['activity_type_ids' => [$type->id]])['contracted'])->toBe(10.0);
    expect(activitySummaryData($agreement, ['activity_type_ids' => []])['contracted'])->toBeNull();
});

it('adds type targets and falls back to sub-activity targets even before the first activity', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $a = ActivityType::factory()->for($family)->create(['name' => 'TypeA']);
    $b = ActivityType::factory()->for($family)->create(['name' => 'TypeB']);
    $targets = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact();
    $targets->for($b)->create(['target_quantity' => 10]);
    $targets->for($a)->create(['target_quantity' => 10]);

    $data = activitySummaryData($agreement);

    expect($data['contracted'])->toBe(20.0);
    expect(array_column($data['contracts'], 'label'))->toBe(['Fam']);
    expect(array_column($data['contracts'][0]['items'], 'label'))->toBe(['TypeA', 'TypeB']);
    expect(array_column($data['rows'], 'label'))->toBe(['Fam', 'TypeA', 'TypeB']);
    expect($data['rows'][1]['months'])->toBe(['2026-05' => 0.0, '2026-06' => 0.0]);
    expect($data['grand_total'])->toBe(0.0);

    $c = ActivityType::factory()->for($family)->create(['name' => 'TypeC']);
    $targets->for($c)->for(SubActivity::factory()->for($c)->state(['name' => 'Day 1']))->create(['target_quantity' => 1.5]);
    $targets->for($c)->for(SubActivity::factory()->for($c)->state(['name' => 'Day 2']))->create(['target_quantity' => 2]);
    $withSubs = activitySummaryData($agreement);
    expect(array_column($withSubs['rows'], 'contracted'))->toBe([23.5, 10.0, 10.0, 3.5]);
    expect($withSubs['contracted'])->toBe(23.5);
    $items = $withSubs['contracts'][0]['items'];
    expect(array_column($items, 'label'))->toBe(['TypeA', 'TypeB', 'TypeC · Day 1, Day 2']);
    expect(array_column($withSubs['rows'], 'label'))->toBe(['Fam', 'TypeA', 'TypeB', 'TypeC · Day 1, Day 2']);
    expect($withSubs['uncontracted_types'])->toBe([]);
    expect(end($items)['contracted'])->toBe(3.5);
    expect($withSubs['contracts'][0]['contracted'])->toBe(23.5);
});

it('keeps contracted lines without credit and lists uncovered selections in family order', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $covered = ActivityType::factory()->for($family)->create(['name' => 'Covered']);
    $uncovered = ActivityType::factory()->for($family)->create(['name' => 'Uncovered']);
    $otherFamily = ActivityType::factory()->for(ContactFamily::factory()->create(['name' => 'Other']))->create(['name' => 'Another']);
    Activity::factory()->for($otherFamily)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05']);
    Activity::factory()->for($uncovered)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05']);
    AgreementDeliverable::factory()->for($agreement)->for($family)->for($covered)->completionByContact()->create(['target_quantity' => 4]);

    $data = activitySummaryData($agreement, ['activity_type_ids' => [$otherFamily->id, $covered->id, $uncovered->id]]);

    expect(array_column($data['rows'], 'label'))->toBe(['Fam', 'Covered']);
    expect($data['rows'][1]['months'])->toBe(['2026-05' => 0.0, '2026-06' => 0.0]);
    expect($data['uncontracted_types'])->toBe(['Uncovered', 'Another']);
    expect($data['grand_total'])->toBe(0.0);
    expect($data['completed'])->toBe(0.0);
    expect($data['percent'])->toBe(0.0);
});

it('counts zero-target and blank-target deliverables as contracted', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $positive = ActivityType::factory()->for($family)->create(['name' => 'Positive']);
    $zeroType = ActivityType::factory()->for($family)->create(['name' => 'ZeroType']);
    $blankType = ActivityType::factory()->for($family)->create(['name' => 'BlankType']);
    $targets = AgreementDeliverable::factory()->for($agreement)->completionByContact();
    $deliverables = [
        [$positive, 5, $targets->for($family)->for($positive)->create(['target_quantity' => 10])],
        [$zeroType, 7, $targets->for($family)->for($zeroType)->create(['target_quantity' => 0])],
        [$blankType, 20, $targets->for($family)->for($blankType)->create(['target_quantity' => null])],
    ];
    foreach ($deliverables as [$type, $count, $deliverable]) {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05', 'completion_count' => $count]);
        activitySummaryCredit($deliverable, $activity, ['credited_units' => $count]);
    }

    $data = activitySummaryData($agreement, ['group_by' => 'type']);

    expect($data['contracted'])->toBe(10.0);
    expect($data['completed'])->toBe(32.0);
    expect($data['uncontracted_types'])->toBe([]);
    expect($data['monthly_totals'])->toBe(['2026-05' => 32.0, '2026-06' => 0.0]);
});

it('credits a sub-activity fallback only for the contracted sub-activities', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    $type = ActivityType::factory()->for($family)->create();
    $contracted = SubActivity::factory()->for($type)->create();
    $sibling = SubActivity::factory()->for($type)->create();
    $credited = Activity::factory()->for($type)->for($contracted)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05', 'completion_count' => 2]);
    Activity::factory()->for($type)->for($sibling)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05', 'completion_count' => 8]);
    $target = AgreementDeliverable::factory()->for($agreement)->for($family)->for($type)->for($contracted)->completionByContact()->create(['target_quantity' => 10]);
    activitySummaryCredit($target, $credited, ['credited_units' => 2]);
    AgreementDeliverable::factory()->for($agreement)->for($family)->for($type)->for($sibling)->observedTimeByContact()->create(['target_quantity' => 5]);

    $data = activitySummaryData($agreement);

    expect($data['grand_total'])->toBe(2.0);
    expect($data['rows'][1]['months'])->toBe(['2026-05' => 2.0, '2026-06' => 0.0]);
    expect($data['completed'])->toBe(2.0);
    expect($data['percent'])->toBe(20.0);
});

it('splits previous credit at the exact window start and excludes it when disabled', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $target = AgreementDeliverable::factory()->for($agreement)->for($type)->completionByContact()->create(['target_quantity' => 10]);
    foreach (['2026-05-14' => 2, '2026-05-15' => 3, '2026-07-01' => 4] as $date => $units) {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => $date]);
        activitySummaryCredit($target, $activity, ['credited_units' => $units]);
    }

    $config = ['window_start' => '2026-05-15'];
    $on = activitySummaryData($agreement, $config);
    $off = activitySummaryData($agreement, $config + ['show_previous' => '0']);

    expect($on['show_previous'])->toBeTrue();
    expect($on['show_previous_column'])->toBeTrue();
    expect($on['previous_total'])->toBe(2.0);
    expect(array_column($on['rows'], 'previous'))->toBe([2.0, 2.0]);
    expect(array_column($on['rows'], 'total'))->toBe([5.0, 5.0]);
    expect($on['monthly_totals'])->toBe(['2026-05' => 3.0, '2026-06' => 0.0]);
    expect($on['completed'])->toBe(5.0);
    expect($on['grand_total'])->toBe($on['completed']);
    expect($off['show_previous'])->toBeFalse();
    expect($off['show_previous_column'])->toBeFalse();
    expect($off['previous_total'])->toBe(0.0);
    expect(array_column($off['rows'], 'previous'))->toBe([0.0, 0.0]);
    expect(array_column($off['rows'], 'total'))->toBe([3.0, 3.0]);
    expect($off['monthly_totals'])->toBe($on['monthly_totals']);
    expect($off['completed'])->toBe(3.0);
    expect($off['grand_total'])->toBe($off['completed']);
});

it('loads credit in the same number of queries for two and eight deliverables', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    $context = activitySummaryContext($agreement);
    $module = app(ReportModuleRegistry::class)->get('activity_summary');
    $counts = [];
    foreach ([2, 6] as $additional) {
        foreach (ActivityType::factory()->for($family)->count($additional)->create() as $type) {
            $target = AgreementDeliverable::factory()->for($agreement)->for($family)->for($type)->completionByContact()->create(['target_quantity' => 5]);
            $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-10']);
            activitySummaryCredit($target, $activity, ['credited_units' => 1]);
        }

        $config = $module->defaultConfig($context);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $data = $module->resolveData($config, $context);
            $counts[] = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        expect($data['completed'])->toEqual(count($config['activity_type_ids']));
    }

    expect($counts[1])->toBe($counts[0]);
});

it('counts progress across the whole window when the month axis is truncated', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    $type = ActivityType::factory()->for($family)->create();
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-01-15', 'completion_count' => 10]);
    $target = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->create(['target_quantity' => 10]);
    activitySummaryCredit($target, $activity, ['credited_units' => 10]);
    $context = ReportContext::fromReport(Report::factory()->forAgreement($agreement)->create([
        'period_start' => '2024-01-01',
        'period_end' => '2026-01-31',
    ]));

    $data = activitySummaryData($agreement, context: $context);

    expect($data['axis']['truncated'])->toBeTrue();
    expect($data['rows'][0]['total'])->toBe(10.0);
    expect($data['grand_total'])->toBe($data['completed']);
    expect(array_sum($data['monthly_totals']))->toBe(0.0);
    expect($data['completed'])->toBe(10.0);
    expect($data['percent'])->toBe(100.0);
});

it('reports the same completed amount as Deliverable Progress for each deliverable', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $type = ActivityType::factory()->for($family)->create(['name' => 'TypeA']);
    $inWindow = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05', 'completion_count' => 9]);
    $cancelled = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-06']);
    $outside = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-08-01']);
    $target = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->create(['target_quantity' => 12]);
    activitySummaryCredit($target, $inWindow, ['credited_units' => 3]);
    activitySummaryCredit($target, $cancelled, ['credited_units' => 5, 'cancelled' => true]);
    activitySummaryCredit($target, $outside, ['credited_units' => 7]);
    $context = activitySummaryContext($agreement);

    $summary = activitySummaryData($agreement, context: $context);
    $progress = app(ReportModuleRegistry::class)->get('deliverable')->resolveData(['deliverable_id' => $target->id], $context);

    // Credited amount, not the raw completion_count of 9.
    expect($progress['completed'])->toBe(3.0);
    expect($summary['rows'][0]['total'])->toBe($progress['completed']);
    expect($summary['monthly_totals'])->toBe($progress['monthly_totals']);
    expect($summary['contracts'][0]['completed'])->toBe($progress['completed']);
    expect($summary['contracts'][0]['contracted'])->toBe($progress['target']);
});

it('keeps a zero family target instead of falling back to a type or dividing by zero', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    $type = ActivityType::factory()->for($family)->create();
    $targets = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact();
    $targets->create(['target_quantity' => 0]);
    $targets->for($type)->create(['target_quantity' => 4]);

    $data = activitySummaryData($agreement);

    expect($data['contracted'])->toBe(0.0);
    expect($data['percent'])->toBeNull();
    expect($data['show_contracted_column'])->toBeTrue();
});

it('prints the progress, breakdown and month headers with totals only on the last chunk', function (string $orientation, int $continuations) {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-01', 'completion_count' => 2]);
    $target = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['target_quantity' => 4]);
    activitySummaryCredit($target, $activity, ['credited_units' => 1]);
    $earlier = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-04-30']);
    activitySummaryCredit($target, $earlier, ['credited_units' => 1]);
    $report = activitySummaryContext($agreement)->report;
    $report->blocks()->create(['type' => 'activity_summary', 'config' => [
        'heading' => 'Training & visits',
        'activity_type_ids' => [$type->id],
        'window_end' => '2026-11-30',
        'orientation' => $orientation,
    ]]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('Training &amp; visits', '50%', '2 of 4 completions<', 'contract-table', 'Whole agreement')
        ->toContain('>May</th>', '>June</th>', '>Nov</th>', '"Prev." is progress before May 1, 2026.');
    expect(substr_count($html, '>Prev.</th>'))->toBe(1);
    expect($html)->toMatch('/>Total<\/td>\s*<td>1<\/td>\s*<td>1<\/td>/');
    expect(substr_count($html, 'Activity (continued)'))->toBe($continuations);
    // One in the contracts table, one in the activity table's last chunk.
    expect(substr_count($html, '>Contracted</th>'))->toBe(2);
    expect(substr_count($html, '>Total</th>'))->toBe(1);
})->with([
    'six months per portrait table' => ['portrait', 1],
    'twelve months per landscape table' => ['landscape', 0],
]);

it('prints credited amounts so the month cells add up to the printed total', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->for(ContactFamily::factory())->create();
    $target = AgreementDeliverable::factory()->for($agreement)->observedTimeByContact()->create(['target_quantity' => 10]);
    foreach (['2026-05-04', '2026-06-04'] as $date) {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => $date]);
        activitySummaryCredit($target, $activity, ['credited_hours' => 1.25]);
    }
    $report = activitySummaryContext($agreement)->report;
    $report->blocks()->create(['type' => 'activity_summary', 'config' => ['measure' => 'observed_hours', 'activity_type_ids' => [$type->id]]]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('>1.25</td>', '2.5 of 10 observed hours')->not->toContain('>1.3</td>');
});

it('prints an empty summary without a progress bar when nothing matches', function () {
    $report = activitySummaryContext(Agreement::factory()->create())->report;
    $report->blocks()->create(['type' => 'activity_summary', 'config' => []]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('Deliverable Summary', 'No deliverables to report for these activities.')
        ->not->toContain('class="summary-bar"', 'class="summary-percent"', 'class="summary-caption"', '<table class="matrix contract-table"', '>Prev.</th>');
});

/**
 * Resolves the section starting from its default settings (every selectable activity type ticked).
 *
 * @param  array<string, mixed>  $config
 * @return array<string, mixed>
 */
function activitySummaryData(Agreement $agreement, array $config = [], ?ReportContext $context = null): array
{
    $context ??= activitySummaryContext($agreement);
    $module = app(ReportModuleRegistry::class)->get('activity_summary');

    return $module->resolveData(array_replace($module->defaultConfig($context), $config), $context);
}

/**
 * Credits an activity to a deliverable the way a saved agreement does.
 *
 * @param  array<string, mixed>  $credit
 */
function activitySummaryCredit(AgreementDeliverable $deliverable, Activity $activity, array $credit): DeliverableContribution
{
    $history = AgreementActivityHistory::query()->create([
        'agreement_id' => $deliverable->agreement_id,
        'activity_id' => $activity->id,
        'contact_family_id' => $activity->activityType?->contact_family_id,
        'activity_type_id' => $activity->activity_type_id,
        'sub_activity_id' => $activity->sub_activity_id,
        'activity_date' => $activity->engagement_date->toDateString(),
        'contribution_kind' => 'completion',
    ]);

    return DeliverableContribution::query()->create(array_replace([
        'agreement_activity_history_id' => $history->id,
        'agreement_deliverable_id' => $deliverable->id,
        'agreement_id' => $deliverable->agreement_id,
        'activity_id' => $activity->id,
        'contribution_kind' => 'completion',
        'source_assignment_type' => 'contact',
        'counted_attribution_basis' => 'contact',
        'cancelled' => false,
        'not_yet_complete' => false,
    ], $credit));
}

function activitySummaryContext(Agreement $agreement): ReportContext
{
    return ReportContext::fromReport(Report::factory()->forAgreement($agreement)->create([
        'period_start' => '2026-05-01',
        'period_end' => '2026-06-30',
    ]));
}
