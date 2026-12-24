<?php

use App\Enums\ProgramScopeMode;
use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementDeliverable;
use App\Models\ContactFamily;
use App\Models\DeliverableContribution;
use App\Models\Program;
use App\Models\Report;
use App\Models\SubActivity;
use App\Models\User;
use App\Services\DeliverableContributionService;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPdfRenderer;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

it('defaults to every available row and saves only selectable families, types and sub-activities', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Training']);
    $type = ActivityType::factory()->for($family)->create(['name' => 'Workshop']);
    $contractedOnly = ActivityType::factory()->for(ContactFamily::factory()->create(['name' => 'Coaching']))->create(['name' => 'Session']);
    Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-04-10']);
    AgreementDeliverable::factory()->for($agreement)->for($contractedOnly)->completionByContact()->create();
    $outside = ActivityType::factory()->create();
    $sub = SubActivity::factory()->for($type)->create(['name' => 'Practice']);
    $foreign = SubActivity::factory()->for($outside)->create();
    $module = app(ReportModuleRegistry::class)->get('custom_deliverable');
    $context = customDeliverableContext($agreement);

    $clean = $module->sanitizeConfig([
        'heading' => ' Deliverable Summary ',
        'activity_type_ids' => [$outside->id, (string) $type->id, $type->id],
        'sub_activity_ids' => [$foreign->id, (string) $sub->id, $sub->id],
        'activity_family_ids' => [$outside->contact_family_id, (string) $family->id, $family->id],
        'measure' => 'time',
        'window_start' => '2026-05-01',
        'window_end' => '2026-06-30',
    ], $context);

    expect($module->label())->toBe('Custom Deliverable Table');
    expect($module->defaultConfig($context))->toBe([
        'heading' => '',
        'activity_family_ids' => [$contractedOnly->contact_family_id, $family->id],
        'activity_type_ids' => [$contractedOnly->id, $type->id],
        'sub_activity_ids' => [$sub->id],
        'measure' => 'count',
        'show_previous' => true,
        'show_date_range' => true,
        'window_start' => '',
        'window_end' => '',
    ]);
    expect($clean)->toBe(array_replace($module->defaultConfig($context), ['activity_family_ids' => [$family->id], 'activity_type_ids' => [$type->id]]));
    expect($module->sanitizeConfig(['sub_activity_ids' => [$sub->id]], $context))->toBe($clean);
    expect($module->sanitizeConfig(['activity_type_ids' => [$type->id]], $context)['sub_activity_ids'])->toBe([]);
    $data = $module->resolveData($clean, $context);
    expect($data['activity_families'])->toBe([
        ['id' => (string) $contractedOnly->contact_family_id, 'name' => 'Coaching'],
        ['id' => (string) $family->id, 'name' => 'Training'],
    ]);
    expect($data['available_activity_types'])->toBe([
        ['id' => $contractedOnly->id, 'name' => 'Session', 'group' => (string) $contractedOnly->contact_family_id],
        ['id' => $type->id, 'name' => 'Workshop', 'group' => (string) $family->id],
    ]);
    expect($data['available_sub_activities'])->toBe([['id' => $sub->id, 'name' => 'Practice', 'type' => $type->id]]);
    expect($module->outlineSubtitle(['heading' => 'Workshop totals'], $context))->toBe('Workshop totals');
    expect($module->outlineSubtitle([], $context))->toBe('Deliverable Summary');
});

it('prints types under their family in family order and always includes a ticked type\'s family', function () {
    $agreement = Agreement::factory()->create();
    $alpha = ContactFamily::factory()->create(['name' => 'Alpha']);
    $zebra = ContactFamily::factory()->create(['name' => 'Zebra']);
    $first = ActivityType::factory()->for($alpha)->create(['name' => 'Visit']);
    $second = ActivityType::factory()->for($zebra)->create(['name' => 'Visit']);
    $call = ActivityType::factory()->for($zebra)->create(['name' => 'Call']);
    foreach ([[$first, '2026-05-07', 2], [$second, '2026-06-21', 3], [$call, '2026-06-22', 1]] as [$type, $date, $units]) {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => $date]);
        $target = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByContact()->create(['target_quantity' => 5]);
        customDeliverableCredit($target, $activity, ['credited_units' => $units]);
    }

    $nested = customDeliverableData($agreement);
    $flat = customDeliverableData($agreement, ['activity_family_ids' => []]);
    $families = customDeliverableData($agreement, ['activity_family_ids' => [$zebra->id], 'activity_type_ids' => []]);
    $types = customDeliverableData($agreement, ['activity_family_ids' => [], 'activity_type_ids' => [$second->id]]);

    expect(array_column($nested['rows'], 'label'))->toBe(['Alpha', 'Visit', 'Zebra', 'Call', 'Visit']);
    expect(array_column($nested['rows'], 'level'))->toBe(['family', 'type', 'family', 'type', 'type']);
    expect($nested['rows'][4]['months'])->toBe(['2026-05' => 0.0, '2026-06' => 3.0]);
    expect($nested['monthly_totals'])->toBe(['2026-05' => 2.0, '2026-06' => 4.0]);
    expect($nested['grand_total'])->toBe(6.0);
    expect($nested['show_contracted_column'])->toBeTrue();
    expect($nested['show_previous_column'])->toBeFalse();
    expect(array_column($flat['rows'], 'label'))->toBe(array_column($nested['rows'], 'label'));
    expect($flat['grand_total'])->toBe(6.0);
    expect(array_column($families['rows'], 'label'))->toBe(['Zebra']);
    expect($families['grand_total'])->toBe(4.0);
    expect(array_column($types['rows'], 'label'))->toBe(['Zebra', 'Visit']);
    expect(array_column($types['rows'], 'level'))->toBe(['family', 'type']);
    expect($types['grand_total'])->toBe(4.0);
    expect(customDeliverableData($agreement, ['activity_family_ids' => [], 'activity_type_ids' => []])['rows'])->toBe([]);
    expect(customDeliverableData($agreement, ['window_end' => '2026-05-31'])['grand_total'])->toBe(2.0);
});

it('uses credited observed hours, allotted hours and allotted days in the selected unit', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $days = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-01']);
    $hours = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-06-30']);
    $loggedActivity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-06-01']);
    $observedTarget = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->observedTimeByContact()->create(['target_quantity' => 12]);
    $hourTarget = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->allottedTimeByUser()->create(['target_quantity' => 15, 'contribution_basis' => 'contact', 'user_grouping_mode' => null]);
    customDeliverableCredit($observedTarget, $loggedActivity, ['credited_hours' => 3.75]);
    customDeliverableCredit($hourTarget, $hours, ['credited_allotted_hours' => 5]);
    $dayTarget = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->allottedTimeByUser('days')->create(['target_quantity' => 9, 'contribution_basis' => 'contact', 'user_grouping_mode' => null]);
    customDeliverableCredit($dayTarget, $days, ['credited_allotted_days' => 4.5]);

    $count = customDeliverableData($agreement);
    $logged = customDeliverableData($agreement, ['measure' => 'observed_hours']);
    $allotted = customDeliverableData($agreement, ['measure' => 'allotted_hours']);
    $dayTotals = customDeliverableData($agreement, ['measure' => 'allotted_days']);

    expect($count['grand_total'])->toBe(0.0);
    expect(array_column($count['rows'], 'contracted'))->toBe([null, null]);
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
    $sub = SubActivity::factory()->for($type)->create(['name' => 'Practice']);
    $first = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05']);
    $second = Activity::factory()->for($sibling)->hasAttached($agreement)->create(['engagement_date' => '2026-05-06']);
    $targets = AgreementDeliverable::factory()->for($agreement)->completionByContact();
    $familyTarget = $targets->for($family)->create(['target_quantity' => 24]);
    customDeliverableCredit($familyTarget, $first, ['credited_units' => 1]);
    $first->update(['sub_activity_id' => $sub->id]);
    customDeliverableCredit($familyTarget, $second, ['credited_units' => 1]);
    $targets->for($family)->for($type)->create(['target_quantity' => 10]);
    $targets->for($family)->for($type)->for($sub)->create(['target_quantity' => 7]);
    $targets->retired()->create(['target_quantity' => 100]);
    AgreementDeliverable::factory()->for($agreement)->observedTimeByContact()->create(['target_quantity' => 80]);

    $all = customDeliverableData($agreement);
    $partial = customDeliverableData($agreement, ['activity_type_ids' => [$type->id]]);

    expect(array_column($all['rows'], 'label'))->toBe(['Fam', 'TypeA', 'Practice', 'No sub-activity', 'TypeB']);
    expect(array_column($all['rows'], 'contracted'))->toBe([24.0, 10.0, 7.0, null, null]);
    expect(array_column($all['rows'], 'total'))->toBe([2.0, 1.0, 0.0, 1.0, 1.0]);
    expect($all['rows'][0])->toMatchArray(['level' => 'family', 'total' => 2.0, 'contracted' => 24.0, 'percent' => 8.3]);
    expect($all['percent'])->toBe(8.3);
    expect($partial['contracted'])->toBe(24.0);
    expect(array_column($partial['rows'], 'label'))->toBe(['Fam', 'TypeA', 'Practice', 'No sub-activity']);
});

it('uses the broadest credit for each sub-activity and logs only where no contract applies', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Workshop']);
    [$covered, $open] = SubActivity::factory()->for($type)->count(2)->sequence(['name' => 'Covered'], ['name' => 'Open'])->create();
    $activities = Activity::factory()->for($type)->hasAttached($agreement);
    $first = $activities->for($covered)->create(['engagement_date' => '2026-05-01']);
    $second = $activities->for($open)->create(['engagement_date' => '2026-06-01']);
    $targets = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByContact();
    $subTarget = $targets->for($type)->for($covered)->create(['target_quantity' => 10]);
    customDeliverableCredit($subTarget, $first, ['credited_units' => 2]);
    customDeliverableHistory($agreement->id, $first, ['completion_units' => 9]);
    customDeliverableHistory($agreement->id, $second, ['completion_units' => 3]);

    $sub = customDeliverableData($agreement);
    $hidden = customDeliverableData($agreement, ['sub_activity_ids' => [$covered->id]]);
    $typeTarget = $targets->for($type)->create(['target_quantity' => 12]);
    customDeliverableCredit($typeTarget, $first, ['credited_units' => 4, 'agreement_activity_history_id' => null]);
    $byType = customDeliverableData($agreement);
    $familyTarget = $targets->create(['target_quantity' => 20]);
    customDeliverableCredit($familyTarget, $second, ['credited_units' => 6]);
    $byFamily = customDeliverableData($agreement);

    expect(array_column($sub['rows'], 'level'))->toBe(['family', 'type', 'sub', 'sub']);
    expect(array_column($sub['rows'], 'total'))->toBe([5.0, 5.0, 2.0, 3.0]);
    expect($sub['rows'][2])->toMatchArray(['contracted' => 10.0, 'percent' => 20.0, 'months' => ['2026-05' => 2.0, '2026-06' => 0.0]]);
    expect($sub['contracted'])->toBeNull();
    expect($sub['completed'])->toBe(0.0);
    expect(array_column($hidden['rows'], 'total'))->toBe([5.0, 5.0, 2.0]);
    expect(array_column($byType['rows'], 'total'))->toBe([4.0, 4.0, 4.0, 0.0]);
    expect(array_column($byFamily['rows'], 'total'))->toBe([6.0, 6.0, 0.0, 6.0]);
    expect($byFamily['monthly_totals'])->toBe(['2026-05' => 0.0, '2026-06' => 6.0]);
});

it('shows unmatched progress under no sub-activity only when a sub-activity is printed', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Visit']);
    SubActivity::factory()->for($type)->create(['name' => 'Planning']);
    $moved = SubActivity::factory()->create();
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-10']);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 2]);
    customDeliverableHistory($agreement->id, $activity, ['sub_activity_id' => $moved->id, 'completion_units' => 3]);

    $rows = customDeliverableData($agreement)['rows'];
    $flat = customDeliverableData($agreement, ['sub_activity_ids' => []]);

    expect(array_column($rows, 'total'))->toBe([5.0, 5.0, 0.0, 5.0]);
    expect($rows[3])->toMatchArray(['level' => 'sub', 'label' => 'No sub-activity', 'contracted' => null]);
    expect(array_column($flat['rows'], 'total'))->toBe([5.0, 5.0]);
});

it('shows each contract only on its own row', function () {
    $agreement = Agreement::factory()->create();
    [$coaching, $training] = ContactFamily::factory()->count(2)->sequence(['name' => 'Coaching'], ['name' => 'Training'])->create();
    [$call, $visit] = ActivityType::factory()->for($coaching)->count(2)->sequence(['name' => 'Call'], ['name' => 'Visit'])->create();
    $workshop = ActivityType::factory()->for($training)->create(['name' => 'Workshop']);
    $targets = AgreementDeliverable::factory()->for($agreement)->completionByContact();
    $targets->for($coaching)->for($call)->create(['target_quantity' => 24]);
    $site = SubActivity::factory()->for($visit)->create(['name' => 'Site visit']);
    $targets->for($coaching)->for($visit)->for($site)->create(['target_quantity' => 12]);
    $activity = Activity::factory()->for($visit)->for($site)->hasAttached($agreement)->create(['engagement_date' => '2026-05-10']);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 9]);
    $targets->for($training)->create(['target_quantity' => 5]);
    $targets->for($training)->for($workshop)->create(['target_quantity' => 3]);

    $data = customDeliverableData($agreement);

    expect(array_column($data['rows'], 'contracted', 'label'))
        ->toBe(['Coaching' => null, 'Call' => 24.0, 'Visit' => null, 'Site visit' => 12.0, 'Training' => 5.0, 'Workshop' => 3.0]);
    expect($data['contracted'])->toBe(5.0);
    expect(array_column($data['rows'], 'total', 'label')['Site visit'])->toBe(0.0);
});

it('lists every available activity type in the families the agreement uses', function () {
    $agreement = Agreement::factory()->create();
    $program = Program::factory()->create();
    $agreement->programs()->attach($program);
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $types = ActivityType::factory()->for($family);
    $types->create(['name' => 'Everyone']);
    $types->create(['name' => 'Ours', 'program_scope_mode' => ProgramScopeMode::Specific])->programs()->attach($program);
    $types->create(['name' => 'Another program', 'program_scope_mode' => ProgramScopeMode::Specific])->programs()->attach(Program::factory()->create());
    $types->inactive()->create(['name' => 'Retired']);
    customDeliverableSession($agreement, $types->inactive()->create(['name' => 'Retired but used']));
    ActivityType::factory()->create(['name' => 'Unrelated family']);

    $data = customDeliverableData($agreement);

    expect(array_column($data['rows'], 'total', 'label'))->toBe(['Fam' => 1.0, 'Everyone' => 0.0, 'Ours' => 0.0, 'Retired but used' => 1.0]);
});

it('lists sub-activities in scope or named by the agreement, sorted within each type', function () {
    $agreement = Agreement::factory()->create();
    $program = Program::factory()->create();
    $agreement->programs()->attach($program);
    $family = ContactFamily::factory()->create();
    [$visit, $call] = ActivityType::factory()->for($family)->count(2)->sequence(['name' => 'Visit'], ['name' => 'Call'])->create();
    $subs = SubActivity::factory()->for($visit);
    $subs->create(['name' => 'Everyone']);
    $subs->create(['name' => 'assigned', 'sort_order' => 9, 'program_scope_mode' => ProgramScopeMode::Specific])->programs()->attach($program);
    $subs->create(['name' => 'Other program', 'program_scope_mode' => ProgramScopeMode::Specific])->programs()->attach(Program::factory()->create());
    $used = $subs->inactive()->create(['name' => 'Used']);
    $historic = $subs->inactive()->create(['name' => 'Historic']);
    $activity = Activity::factory()->for($visit)->for($used)->hasAttached($agreement)->create(['engagement_date' => '2026-05-01']);
    customDeliverableHistory($agreement->id, $activity, ['sub_activity_id' => $historic->id, 'completion_units' => 2]);
    $targets = AgreementDeliverable::factory()->for($agreement)->for($family)->for($visit)->completionByContact();
    $targets->for($subs->inactive()->create(['name' => 'Contracted']))->create();
    $targets->retired()->for($subs->inactive()->create(['name' => 'Retired']))->create();
    SubActivity::factory()->for($call)->create(['name' => 'Zoom']);

    $data = customDeliverableData($agreement);

    expect(array_column($data['available_sub_activities'], 'name'))->toBe(['Zoom', 'assigned', 'Contracted', 'Everyone', 'Historic', 'Used']);
    expect(array_column($data['rows'], 'total', 'label')['Historic'])->toBe(2.0);
});

it('never counts cancelled sessions, even when the report includes them', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByContact()->create(['target_quantity' => 4]);
    customDeliverableSession($agreement, $type);
    customDeliverableSession($agreement, $type, attributes: ['cancelled' => true]);
    $report = Report::factory()->forAgreement($agreement)->create(['settings_json' => ['exclude_cancelled' => false]]);
    $context = ReportContext::fromReport($report);

    $data = customDeliverableData($agreement, context: $context);

    expect($context->excludeCancelled)->toBeFalse();
    expect(array_column($data['rows'], 'total'))->toBe([1.0, 1.0]);
});

it('keeps a family equal to its types after a type moves to another family', function () {
    $agreement = Agreement::factory()->create();
    [$old, $new] = ContactFamily::factory()->count(2)->sequence(['name' => 'A old'], ['name' => 'B new'])->create();
    $stays = ActivityType::factory()->for($old)->create(['name' => 'Stays']);
    $moves = ActivityType::factory()->for($old)->create(['name' => 'Moves']);
    AgreementDeliverable::factory()->for($agreement)->for($old)->completionByContact()->create(['target_quantity' => 1]);
    customDeliverableSession($agreement, $stays);
    customDeliverableSession($agreement, $moves);
    $moves->update(['contact_family_id' => $new->id]);

    $data = customDeliverableData($agreement);

    expect(array_column($data['rows'], 'total', 'label'))->toBe(['A old' => 1.0, 'Stays' => 1.0, 'B new' => 1.0, 'Moves' => 1.0]);
});

it('counts sessions once and leaves out user-based completion contracts', function (string $grouping) {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Quality Improvement']);
    $planning = ActivityType::factory()->for($family)->create(['name' => 'Planning']);
    $templates = ActivityType::factory()->for($family)->create(['name' => 'Templates']);
    $staff = User::factory()->count(3)->create();
    $target = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByUser($grouping)->create(['target_quantity' => 1]);
    $target->users()->attach($staff);
    AgreementDeliverable::factory()->for($agreement)->for($family)->for($planning)->completionByContact()->create(['target_quantity' => 5]);
    foreach ([[$planning, 2], [$templates, 3], [$templates, 3], [$templates, 3]] as [$type, $people]) {
        customDeliverableSession($agreement, $type, $staff->take($people));
    }

    $data = customDeliverableData($agreement);

    expect($target->contributions()->sum('credited_units'))->toEqual(11);
    expect(array_column($data['rows'], 'total', 'label'))->toBe(['Quality Improvement' => 4.0, 'Planning' => 1.0, 'Templates' => 3.0]);
    expect(array_column($data['rows'], 'contracted'))->toBe([null, 5.0, null]);
    expect($data['rows'][2]['months'])->toBe(['2026-05' => 3.0, '2026-06' => 0.0]);
})->with(['joint', 'individual']);

it('counts sessions of every type in the family, with or without a contract', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $contracted = ActivityType::factory()->for($family)->create(['name' => 'Contracted']);
    $open = ActivityType::factory()->for($family)->create(['name' => 'Open']);
    AgreementDeliverable::factory()->for($agreement)->for($family)->for($contracted)->completionByContact()->create(['target_quantity' => 12]);
    customDeliverableSession($agreement, $contracted);
    customDeliverableSession($agreement, $open);
    customDeliverableSession($agreement, $open);

    $data = customDeliverableData($agreement);

    expect(array_column($data['rows'], 'total', 'label'))->toBe(['Fam' => 3.0, 'Contracted' => 1.0, 'Open' => 2.0]);
    expect(array_column($data['rows'], 'contracted'))->toBe([null, 12.0, null]);
});

it('leaves out user-based contracts and their progress in every time unit', function (string $measure, array $unit, array $credit) {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-12']);
    $target = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByUser('joint')
        ->create(['target_quantity' => 10, 'metric_type' => 'time', ...$unit]);
    customDeliverableCredit($target, $activity, $credit);

    $data = customDeliverableData($agreement, ['measure' => $measure]);

    expect(array_column($data['rows'], 'contracted'))->toBe([null, null]);
    expect(array_column($data['rows'], 'total'))->toBe([0.0, 0.0]);
})->with([
    'observed hours' => ['observed_hours', ['time_basis' => 'observed'], ['credited_hours' => 6]],
    'allotted hours' => ['allotted_hours', ['time_basis' => 'allotted', 'allotted_time_unit' => 'hours'], ['credited_allotted_hours' => 6]],
    'allotted days' => ['allotted_days', ['time_basis' => 'allotted', 'allotted_time_unit' => 'days'], ['credited_allotted_days' => 6]],
]);

it('credits a sub-activity contract in every time unit', function (string $measure, array $unit, array $credit) {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $sub = SubActivity::factory()->for($type)->create();
    $activity = Activity::factory()->for($type)->for($sub)->hasAttached($agreement)->create(['engagement_date' => '2026-05-12']);
    $target = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->for($type)->for($sub)->completionByContact()
        ->create(['target_quantity' => 12, 'metric_type' => 'time', ...$unit]);
    customDeliverableCredit($target, $activity, $credit);

    $data = customDeliverableData($agreement, ['measure' => $measure]);

    expect(array_column($data['rows'], 'total'))->toBe([6.0, 6.0, 6.0]);
    expect(array_column($data['rows'], 'contracted'))->toBe([null, null, 12.0]);
    expect($data['rows'][2]['percent'])->toBe(50.0);
})->with([
    'observed hours' => ['observed_hours', ['time_basis' => 'observed'], ['credited_hours' => 6]],
    'allotted hours' => ['allotted_hours', ['time_basis' => 'allotted', 'allotted_time_unit' => 'hours'], ['credited_allotted_hours' => 6]],
    'allotted days' => ['allotted_days', ['time_basis' => 'allotted', 'allotted_time_unit' => 'days'], ['credited_allotted_days' => 6]],
]);

it('counts a session once when two contracts on the same sub-activity credit it', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $sub = SubActivity::factory()->for($type)->create();
    $targets = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->for($type)->for($sub)
        ->completionByContact()->count(2)->create(['target_quantity' => 5]);
    customDeliverableSession($agreement, $type, [], ['sub_activity_id' => $sub->id]);

    $data = customDeliverableData($agreement);

    expect($targets->sum(fn (AgreementDeliverable $target) => $target->contributions()->count()))->toBe(2);
    expect(array_column($data['rows'], 'total'))->toBe([1.0, 1.0, 1.0]);
    expect($data['rows'][2]['contracted'])->toBe(10.0);
});

it('counts a session once when several contracts on the same row credit it', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $targets = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByContact()->count(2)->create(['target_quantity' => 5]);
    customDeliverableSession($agreement, $type);

    $data = customDeliverableData($agreement);

    expect($targets->sum(fn (AgreementDeliverable $target) => $target->contributions()->count()))->toBe(2);
    expect($data['rows'][0])->toMatchArray(['contracted' => 10.0, 'total' => 1.0]);
});

it('reads completions from the contract, so sessions it does not cover are left out', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $target = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByContact()
        ->create(['target_quantity' => 5, 'program_id' => Program::factory()]);
    customDeliverableSession($agreement, $type);

    $data = customDeliverableData($agreement);

    expect($target->contributions()->count())->toBe(0);
    expect(array_column($data['rows'], 'total'))->toBe([0.0, 0.0]);
});

it('shows a contracted family before its first activity', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    ActivityType::factory()->for($family)->create(['name' => 'TypeA']);
    AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->count(2)->create(['target_quantity' => 10]);

    $data = customDeliverableData($agreement);

    expect(array_column($data['rows'], 'contracted', 'label'))->toBe(['Fam' => 20.0, 'TypeA' => null]);
    expect($data['rows'][1]['months'])->toBe(['2026-05' => 0.0, '2026-06' => 0.0]);
    expect($data['grand_total'])->toBe(0.0);
});

it('shows uncontracted family progress but excludes it from every total', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $covered = ActivityType::factory()->for($family)->create(['name' => 'Covered']);
    $uncovered = ActivityType::factory()->for($family)->create(['name' => 'Uncovered']);
    $otherFamily = ActivityType::factory()->for(ContactFamily::factory()->create(['name' => 'Other']))->create(['name' => 'Another']);
    $activity = Activity::factory()->for($otherFamily)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05']);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 6]);
    Activity::factory()->for($uncovered)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05']);
    AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->create(['target_quantity' => 4]);

    $data = customDeliverableData($agreement, ['activity_family_ids' => [$family->id]]);

    expect(array_column($data['rows'], 'label'))->toBe(['Fam', 'Covered', 'Uncovered', 'Other', 'Another']);
    expect($data['rows'][1]['months'])->toBe(['2026-05' => 0.0, '2026-06' => 0.0]);
    expect($data['rows'][3])->toMatchArray(['level' => 'family', 'contracted' => null, 'total' => 6.0, 'percent' => null]);
    expect($data['rows'][4])->toMatchArray(['level' => 'type', 'contracted' => null, 'total' => 6.0]);
    expect($data['monthly_totals']['2026-05'])->toBe(0.0);
    expect($data['grand_total'])->toBe(0.0);
    expect($data['completed'])->toBe(0.0);
    expect($data['percent'])->toBe(0.0);
});

it('applies the history date, window and exclusions once for the family and its types', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    [$call, $visit] = ActivityType::factory()->for($family)->count(2)->create();
    $activity = Activity::factory()->for($call)->hasAttached($agreement)->create(['engagement_date' => '2026-05-10']);
    $other = Activity::factory()->for($visit)->hasAttached($agreement)->create(['engagement_date' => '2026-06-30']);
    $internal = Activity::factory()->for($call)->internalOnly()->hasAttached($agreement)->create(['engagement_date' => '2026-06-01']);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 2, 'activity_date' => '2026-05-09']);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 3]);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 5, 'cancelled' => true]);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 7, 'not_yet_complete' => true]);
    customDeliverableHistory($agreement->id, $other, ['completion_units' => 4]);
    customDeliverableHistory($agreement->id, $other, ['completion_units' => 8, 'activity_date' => '2026-07-01']);
    customDeliverableHistory($agreement->id, $internal, ['completion_units' => 9]);
    $config = ['window_start' => '2026-05-10', 'activity_type_ids' => [$call->id]];

    $on = customDeliverableData($agreement, $config);
    $off = customDeliverableData($agreement, $config + ['show_previous' => false]);

    expect(array_column($on['rows'], 'previous'))->toBe([2.0, 2.0]);
    expect(array_column($on['rows'], 'total'))->toBe([9.0, 5.0]);
    expect($on['show_previous_column'])->toBeTrue();
    expect($on['previous_total'])->toBe(0.0);
    expect($on['contracted'])->toBeNull();
    expect($on['rows'][0]['months'])->toBe(['2026-05' => 3.0, '2026-06' => 4.0]);
    expect(array_column($off['rows'], 'total'))->toBe([7.0, 3.0]);
    expect($off['show_previous_column'])->toBeFalse();
});

it('uses the contact history column for each uncontracted time measure', function (string $measure, float $expected) {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-01']);
    customDeliverableHistory($agreement->id, $activity, ['contribution_kind' => 'time', 'activity_hours' => 1.25, 'prep_hours' => 2]);
    customDeliverableHistory($agreement->id, $activity, ['contribution_kind' => 'allotted_time', 'allotted_hours' => 3.5, 'allotted_days' => 0.5]);

    $data = customDeliverableData($agreement, ['measure' => $measure]);

    expect(array_column($data['rows'], 'total'))->toBe([$expected, $expected]);
    expect($data['grand_total'])->toBe(0.0);
})->with([
    'observed hours' => ['observed_hours', 1.25],
    'allotted hours' => ['allotted_hours', 3.5],
    'allotted days' => ['allotted_days', 0.5],
]);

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
        customDeliverableCredit($deliverable, $activity, ['credited_units' => $count]);
    }

    $data = customDeliverableData($agreement, ['activity_family_ids' => []]);

    expect(array_column($data['rows'], 'total'))->toBe([32.0, 20.0, 5.0, 7.0]);
    expect(array_column($data['rows'], 'contracted'))->toBe([null, 0.0, 10.0, 0.0]);
    expect(array_column($data['rows'], 'percent'))->toBe([null, null, 50.0, null]);
});

it('splits previous credit at the exact window start and excludes it when disabled', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $target = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByContact()->create(['target_quantity' => 10]);
    foreach (['2026-05-14' => 2, '2026-05-15' => 3, '2026-07-01' => 4] as $date => $units) {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => $date]);
        customDeliverableCredit($target, $activity, ['credited_units' => $units]);
    }

    $config = ['window_start' => '2026-05-15'];
    $on = customDeliverableData($agreement, $config);
    $off = customDeliverableData($agreement, $config + ['show_previous' => '0']);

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

it('loads credit and raw history in a constant number of queries as rows grow', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    $context = customDeliverableContext($agreement);
    $module = app(ReportModuleRegistry::class)->get('custom_deliverable');
    $counts = [];
    foreach ([2 => 2, 8 => 6] as $expected => $additional) {
        foreach (ActivityType::factory()->for($family)->count($additional)->create() as $type) {
            $target = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->create(['target_quantity' => 5]);
            $sub = SubActivity::factory()->for($type)->create();
            $activity = Activity::factory()->for($type)->for($sub)->hasAttached($agreement)->create(['engagement_date' => '2026-05-10']);
            customDeliverableCredit($target, $activity, ['credited_units' => 1]);
            Activity::factory()->for(ActivityType::factory()->for($family))->hasAttached($agreement)->create();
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
        expect($data['completed'])->toEqual($expected);
        expect($data['available_sub_activities'])->toHaveCount($expected);
    }

    expect($counts[1])->toBe($counts[0]);
});

it('counts progress across the whole window when the month axis is truncated', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    $type = ActivityType::factory()->for($family)->create();
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2034-01-15', 'completion_count' => 10]);
    $target = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->create(['target_quantity' => 10]);
    customDeliverableCredit($target, $activity, ['credited_units' => 10]);
    $context = ReportContext::fromReport(Report::factory()->forAgreement($agreement)->create([
        'period_start' => '2024-01-01',
        'period_end' => '2034-01-31',
    ]));

    $data = customDeliverableData($agreement, context: $context);

    expect($data['axis']['truncated'])->toBeTrue();
    expect($data['rows'][0]['total'])->toBe(10.0);
    expect($data['grand_total'])->toBe($data['completed']);
    expect(array_sum($data['monthly_totals']))->toBe(0.0);
    expect($data['completed'])->toBe(10.0);
    expect($data['percent'])->toBe(100.0);
});

it('matches Deliverable Progress when a deliverable credits each session once', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Fam']);
    $type = ActivityType::factory()->for($family)->create(['name' => 'TypeA']);
    $inWindow = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-05', 'completion_count' => 9]);
    $cancelled = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-06']);
    $outside = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-08-01']);
    $target = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->create(['target_quantity' => 12]);
    customDeliverableCredit($target, $inWindow, ['credited_units' => 3]);
    customDeliverableCredit($target, $cancelled, ['credited_units' => 5, 'cancelled' => true]);
    customDeliverableCredit($target, $outside, ['credited_units' => 7]);
    $context = customDeliverableContext($agreement);

    $summary = customDeliverableData($agreement, context: $context);
    $progress = app(ReportModuleRegistry::class)->get('deliverable')->resolveData(['deliverable_id' => $target->id], $context);

    expect($progress['completed'])->toBe(3.0);
    expect($summary['rows'][0]['total'])->toBe($progress['completed']);
    expect($summary['monthly_totals'])->toBe($progress['monthly_totals']);
    expect($summary['rows'][0]['contracted'])->toBe($progress['target']);
});

it('keeps a zero family target instead of falling back to a type or dividing by zero', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create();
    $type = ActivityType::factory()->for($family)->create();
    $targets = AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact();
    $targets->create(['target_quantity' => 0]);
    $targets->for($type)->create(['target_quantity' => 4]);

    $data = customDeliverableData($agreement);

    expect($data['contracted'])->toBe(0.0);
    expect($data['percent'])->toBeNull();
    expect($data['show_contracted_column'])->toBeTrue();
});

it('hides the date range under the heading when it is switched off', function () {
    $agreement = Agreement::factory()->create();

    expect(customDeliverableData($agreement)['period_label'])->toBe('May 1, 2026 – June 30, 2026');
    expect(customDeliverableData($agreement, ['show_date_range' => '0'])['period_label'])->toBe('');
});

it('prints the progress, breakdown and month headers with totals only on the last chunk', function (string $orientation, int $continuations) {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-01', 'completion_count' => 2]);
    $target = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->completionByContact()->create(['target_quantity' => 4]);
    customDeliverableCredit($target, $activity, ['credited_units' => 1]);
    $earlier = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-04-30']);
    customDeliverableCredit($target, $earlier, ['credited_units' => 1]);
    $report = customDeliverableContext($agreement)->report;
    $report->blocks()->create(['type' => 'custom_deliverable', 'config' => [
        'heading' => 'Training & visits',
        'activity_family_ids' => [$type->contact_family_id],
        'activity_type_ids' => [$type->id],
        'window_end' => '2026-11-30',
        'orientation' => $orientation,
    ]]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('Training &amp; visits', '50%', '2 of 4 completions<', 'contract-table', 'matrix-family', 'Family and type<', e($type->name))
        ->toContain('>May</th>', '>June</th>', '>Nov</th>');
    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, '>Prev.</th>'))->toBe(1);
    expect($html)->toMatch('/>Total<\/td>\s*<td>1<\/td>\s*<td>1<\/td>/');
    expect(substr_count($html, 'Family and type (continued)'))->toBe($continuations);
    // One in the contracts table, one in the activity table's last chunk.
    expect(substr_count($html, '>Contracted</th>'))->toBe(2);
    expect(substr_count($html, '>Total</th>'))->toBe(1);
})->with([
    'six months per portrait table' => ['portrait', 1],
    'twelve months per landscape table' => ['landscape', 0],
]);

it('keeps each type with its sub-activities and only splits families with sub-activities for print', function () {
    $agreement = Agreement::factory()->create();
    [$coaching, $training] = ContactFamily::factory()->count(2)->sequence(['name' => 'Coaching'], ['name' => 'Training'])->create();
    [$call, $visit] = ActivityType::factory()->for($coaching)->count(2)->sequence(['name' => 'Call'], ['name' => 'Visit'])->create();
    SubActivity::factory()->for($call)->create(['name' => 'Planning']);
    SubActivity::factory()->for($visit)->create(['name' => 'Observation']);
    $review = ContactFamily::factory()->create(['name' => 'Review']);
    ActivityType::factory()->for($review)->create(['name' => 'Assessment']);
    $meeting = ActivityType::factory()->for($review)->create(['name' => 'Meeting']);
    SubActivity::factory()->for($meeting)->create(['name' => 'Debrief']);
    ActivityType::factory()->for($training)->count(2)->sequence(['name' => 'Course'], ['name' => 'Workshop'])->create();
    foreach ([$coaching, $review, $training] as $family) {
        AgreementDeliverable::factory()->for($agreement)->for($family)->completionByContact()->create(['target_quantity' => 5]);
    }
    $context = customDeliverableContext($agreement);
    $config = app(ReportModuleRegistry::class)->get('custom_deliverable')->defaultConfig($context);
    $context->report->blocks()->create(['type' => 'custom_deliverable', 'config' => $config]);

    $html = app(ReportPdfRenderer::class)->renderHtml($context->report);
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');

    foreach (['contract-table', 'matrix-chunk'] as $table) {
        $groups = [];
        $continues = [];
        foreach ($document->querySelectorAll('.'.$table.' tbody') as $body) {
            expect($body->querySelectorAll('tr'))->toHaveCount(1);
            $label = trim($body->querySelector('td.matrix-label')->textContent);
            if ($body->hasAttribute('data-keep-with-previous')) {
                $groups[array_key_last($groups)][] = $label;
            } else {
                $groups[] = [$label];
            }
            $continues[$label] = array_filter([$body->getAttribute('data-continues'), $body->getAttribute('data-continues-type')]);
        }
        expect($groups)->toBe([
            ['Coaching', 'Call', 'Planning'],
            ['Visit', 'Observation'],
            ['Review', 'Assessment'],
            ['Meeting', 'Debrief'],
            ['Training', 'Course', 'Workshop'],
            ['Total'],
        ]);
        expect($continues)->toBe([
            'Coaching' => [],
            'Call' => ['Coaching'],
            'Planning' => ['Coaching', 'Call'],
            'Visit' => ['Coaching'],
            'Observation' => ['Coaching', 'Visit'],
            'Review' => [],
            'Assessment' => ['Review'],
            'Meeting' => ['Review'],
            'Debrief' => ['Review', 'Meeting'],
            'Training' => [],
            'Course' => ['Training'],
            'Workshop' => ['Training'],
            'Total' => [],
        ]);
        expect($document->querySelectorAll('.'.$table.' tr.matrix-type.matrix-open'))->toHaveCount(3);
        expect($document->querySelector('.'.$table.' th.matrix-label')->textContent)->toBe('Family, type, and sub-activity');
    }
});

it('prints credited amounts so the month cells add up to the printed total', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->for(ContactFamily::factory())->create();
    $target = AgreementDeliverable::factory()->for($agreement)->for($type->contactFamily)->observedTimeByContact()->create(['target_quantity' => 10]);
    foreach (['2026-05-04', '2026-06-04'] as $date) {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => $date]);
        customDeliverableCredit($target, $activity, ['credited_hours' => 1.25]);
    }
    $report = customDeliverableContext($agreement)->report;
    $report->blocks()->create(['type' => 'custom_deliverable', 'config' => ['measure' => 'observed_hours', 'activity_type_ids' => [$type->id]]]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('>1.25</td>', '2.5 of 10 observed hours')->not->toContain('>1.3</td>');
});

it('prints rows without a summary or totals when no contract applies', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->for(ContactFamily::factory()->state(['name' => 'Training']))->create(['name' => 'Workshop']);
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create(['engagement_date' => '2026-05-01']);
    customDeliverableHistory($agreement->id, $activity, ['completion_units' => 3]);
    $report = customDeliverableContext($agreement)->report;
    $report->blocks()->create(['type' => 'custom_deliverable', 'config' => ['activity_type_ids' => [$type->id]]]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect(substr_count($html, '>Training</td>'))->toBe(2);
    expect(substr_count($html, '>—</td>'))->toBe(4);
    expect($html)->toContain('>3</td>')
        ->not->toContain('matrix-note"', 'class="summary-line"', 'class="summary-bar"', '>Total</td>', '>N/A</td>');
});

it('prints an empty summary without a progress bar when nothing matches', function () {
    $report = customDeliverableContext(Agreement::factory()->create())->report;
    $report->blocks()->create(['type' => 'custom_deliverable', 'config' => []]);

    $html = app(ReportPdfRenderer::class)->renderHtml($report);

    expect($html)->toContain('Deliverable Summary', 'No rows selected.')
        ->not->toContain('class="summary-bar"', 'class="summary-percent"', 'class="summary-caption"', '<table class="matrix contract-table"', '>Prev.</th>');
});

/**
 * Resolves the section starting from its default settings (every selectable row ticked).
 *
 * @param  array<string, mixed>  $config
 * @return array<string, mixed>
 */
function customDeliverableData(Agreement $agreement, array $config = [], ?ReportContext $context = null): array
{
    $context ??= customDeliverableContext($agreement);
    $module = app(ReportModuleRegistry::class)->get('custom_deliverable');

    return $module->resolveData(array_replace($module->defaultConfig($context), $config), $context);
}

/**
 * Logs one session in the report period the way saving an activity does.
 *
 * @param  iterable<int, User>  $people
 * @param  array<string, mixed>  $attributes
 */
function customDeliverableSession(Agreement $agreement, ActivityType $type, iterable $people = [], array $attributes = []): void
{
    $activity = Activity::factory()->for($type)->hasAttached($agreement)
        ->create(['engagement_date' => '2026-05-12', 'completion_count' => 1, ...$attributes]);
    $activity->participants()->attach(collect($people)->pluck('id'));
    app(DeliverableContributionService::class)->syncForActivity($activity);
}

/**
 * Credits an activity to a deliverable the way a saved agreement does.
 *
 * @param  array<string, mixed>  $credit
 */
function customDeliverableCredit(AgreementDeliverable $deliverable, Activity $activity, array $credit): DeliverableContribution
{
    $history = customDeliverableHistory($deliverable->agreement_id, $activity, [
        'completion_units' => $credit['credited_units'] ?? null,
        'cancelled' => $credit['cancelled'] ?? false,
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

/**
 * @param  array<string, mixed>  $attributes
 */
function customDeliverableHistory(int $agreementId, Activity $activity, array $attributes = []): AgreementActivityHistory
{
    return AgreementActivityHistory::query()->create(array_replace([
        'agreement_id' => $agreementId,
        'activity_id' => $activity->id,
        'contact_family_id' => $activity->activityType?->contact_family_id,
        'activity_type_id' => $activity->activity_type_id,
        'sub_activity_id' => $activity->sub_activity_id,
        'activity_date' => $activity->engagement_date->toDateString(),
        'contribution_kind' => 'completion',
    ], $attributes));
}

function customDeliverableContext(Agreement $agreement): ReportContext
{
    return ReportContext::fromReport(Report::factory()->forAgreement($agreement)->create([
        'period_start' => '2026-05-01',
        'period_end' => '2026-06-30',
    ]));
}
