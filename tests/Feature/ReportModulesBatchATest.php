<?php

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementCertificationCandidate;
use App\Models\AgreementDeliverable;
use App\Models\CertificateEnrollment;
use App\Models\CertificationCandidate;
use App\Models\ContactFamily;
use App\Models\DeliverableContribution;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Report;
use App\Models\SubActivity;
use App\Models\Team;
use App\Models\User;
use App\Models\UserCertificationDuty;
use App\Support\Reports\Modules\TitlePageModule;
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

it('describes the batch A modules for an agreement', function () {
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

it('lists national coaches from rostered enrollments and duties that cover the agreement', function () {
    [$project, $program] = createProjectWithProgram();
    $otherProgram = Program::factory()->create();
    $agreement = Agreement::factory()->create(['name' => 'Coach Agreement']);
    $agreement->programs()->attach($program);
    $report = batchAReport($agreement);
    $context = ReportContext::fromReport($report);

    $ada = User::factory()->create(['name' => 'Ada Supervisor']);
    $bea = User::factory()->create(['name' => 'Bea Program']);
    $cal = User::factory()->create(['name' => 'Cal Project']);
    $dee = User::factory()->create(['name' => 'Dee System']);
    $tina = User::factory()->create(['name' => 'Tina Team']);
    $inactive = User::factory()->create(['name' => 'Inactive Coach', 'active' => false]);
    $revoked = User::factory()->create(['name' => 'Revoked Coach']);
    $quinn = User::factory()->create(['name' => 'Quinn Other']);
    $omar = User::factory()->create(['name' => 'Omar Outsider']);
    $zoe = User::factory()->create(['name' => 'Zoe Logger']);
    $pat = User::factory()->create(['name' => 'Pat Participant']);
    $ivy = User::factory()->create(['name' => 'Ivy Investigator']);
    $una = User::factory()->create(['name' => 'Una Unrostered']);
    $meg = User::factory()->create(['name' => 'Meg Manager']);

    $agreement->users()->attach([$bea->id, $cal->id, $dee->id, $inactive->id, $revoked->id, $quinn->id, $meg->id]);
    $agreement->principalInvestigators()->attach($ivy);
    $team = Team::factory()->create();
    $team->users()->attach($tina);
    $agreement->teams()->attach($team);

    $candidate = CertificationCandidate::factory()->create();
    AgreementCertificationCandidate::factory()->create([
        'agreement_id' => $agreement->id,
        'certification_candidate_id' => $candidate->id,
    ]);
    CertificateEnrollment::factory()->count(2)->create([
        'certification_candidate_id' => $candidate->id,
        'supervising_coach_user_id' => $ada->id,
    ]);
    CertificateEnrollment::factory()->create([
        'certification_candidate_id' => CertificationCandidate::factory(),
        'supervising_coach_user_id' => $una->id,
    ]);

    UserCertificationDuty::factory()->atProgram($program)->create(['user_id' => $bea->id]);
    UserCertificationDuty::factory()->atProject($project)->create(['user_id' => $cal->id]);
    UserCertificationDuty::factory()->atSystem()->create(['user_id' => $dee->id]);
    UserCertificationDuty::factory()->atProgram($program)->create(['user_id' => $tina->id]);
    UserCertificationDuty::factory()->atProgram($program)->create(['user_id' => $inactive->id]);
    UserCertificationDuty::factory()->atProgram($program)->revoked()->create(['user_id' => $revoked->id]);
    UserCertificationDuty::factory()->atProgram($otherProgram)->create(['user_id' => $quinn->id]);
    UserCertificationDuty::factory()->atSystem()->create(['user_id' => $omar->id]);
    UserCertificationDuty::factory()->manager()->atProgram($program)->create(['user_id' => $meg->id]);

    $activity = Activity::factory()->hasAttached($agreement)->create([
        'user_id' => $zoe->id,
        'engagement_date' => '2026-05-10',
    ]);
    $activity->participants()->attach($pat);

    $module = app(ReportModuleRegistry::class)->get('title_page');
    $sanitized = $module->sanitizeConfig(['people_source' => 'nope', 'custom_people' => "Ada\n\nada"], $context);

    expect($sanitized['people_source'])->toBe('national_coaches');
    expect($sanitized['custom_people'])->toBe(['Ada']);
    $defaults = $module->sanitizeConfig([
        'people_source' => 'agreement_staff',
        'people_heading' => 'Agreement Staff',
        'subtitle' => 'Technical Assistance & Training Report',
        'agreement_title' => $agreement->name,
    ], $context);
    expect($defaults)->toMatchArray(['people_heading' => '', 'subtitle' => '', 'agreement_title' => '']);
    expect($module->resolveData($defaults, $context))->toMatchArray([
        'people_heading' => 'Agreement Staff',
        'subtitle' => 'Technical Assistance & Training Report',
        'agreement_title' => $agreement->name,
    ]);

    $data = $module->resolveData([], $context);

    expect($data['people'])->toBe([
        'Ada Supervisor',
        'Bea Program',
        'Cal Project',
        'Dee System',
        'Tina Team',
    ]);
    expect($data['resolved_source_note'])->toBeNull();
    expect($data['available_users']->pluck('name')->all())->toContain('Ada Supervisor', 'Zoe Logger', 'Ivy Investigator', 'Quinn Other');
    expect($data['available_users']->pluck('name')->all())->not->toContain('Omar Outsider', 'Una Unrostered');
});

it('falls back to activity deliverers when no national coach is assigned', function () {
    $agreement = Agreement::factory()->create();
    $agreement->users()->attach(User::factory()->create(['name' => 'Sam Staff']));
    $logan = User::factory()->create(['name' => 'Logan Logger']);
    $pat = User::factory()->create(['name' => 'Pat Participant']);
    $report = batchAReport($agreement);
    $activity = Activity::factory()->hasAttached($agreement)->create([
        'user_id' => $logan->id,
        'engagement_date' => '2026-05-10',
    ]);
    $activity->participants()->attach($pat);

    $data = app(ReportModuleRegistry::class)->get('title_page')->resolveData([], ReportContext::fromReport($report));

    expect($data['people'])->toBe(['Logan Logger', 'Pat Participant']);
    expect($data['resolved_source_note'])->toBe(TitlePageModule::FALLBACK_DELIVERERS);
    expect($data['people'])->not->toContain('Sam Staff');
});

it('falls back to agreement staff when the period has no activity deliverers', function () {
    $agreement = Agreement::factory()->create();
    $agreement->users()->attach(User::factory()->create(['name' => 'Sam Staff']));
    $tina = User::factory()->create(['name' => 'Tina Team']);
    $team = Team::factory()->create();
    $team->users()->attach($tina);
    $agreement->teams()->attach($team);
    $report = batchAReport($agreement);

    $data = app(ReportModuleRegistry::class)->get('title_page')->resolveData([], ReportContext::fromReport($report));

    expect($data['people'])->toBe(['Sam Staff', 'Tina Team']);
    expect($data['resolved_source_note'])->toBe(TitlePageModule::FALLBACK_STAFF);
});

it('uses chosen people only for the custom source and still appends extra names', function () {
    $agreement = Agreement::factory()->create();
    $chosen = User::factory()->create(['name' => 'Zoe Logger']);
    $agreement->users()->attach(User::factory()->create(['name' => 'Sam Staff']));
    $report = batchAReport($agreement);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('title_page');

    $data = $module->resolveData([
        'people_source' => 'agreement_staff',
        'selected_user_ids' => [$chosen->id],
        'custom_people' => ['Extra Person', 'zoe logger', 'Extra Person'],
    ], $context);

    expect($data['people'])->toBe(['Sam Staff', 'Extra Person', 'zoe logger']);
    expect($data['resolved_source_note'])->toBeNull();

    $picked = $module->resolveData([
        'people_source' => 'custom',
        'selected_user_ids' => [$chosen->id],
        'custom_people' => ['Extra Person'],
    ], $context);

    expect($picked['people'])->toBe(['Zoe Logger', 'Extra Person']);

    $cleared = $module->sanitizeConfig(['people_source' => 'custom'], $context);
    expect($cleared['selected_user_ids'])->toBe([]);

    $stored = $module->sanitizeConfig([
        'people_source' => 'national_coaches',
        'selected_user_ids' => [$chosen->id],
    ], $context);
    expect($stored['selected_user_ids'])->toBe([$chosen->id]);

    $custom = $module->resolveData([
        'people_source' => 'custom',
        'custom_people' => ['Guest Coach'],
    ], $context);

    expect($custom['people'])->toBe(['Guest Coach']);

    $investigators = $module->resolveData(['people_source' => 'principal_investigators'], $context);
    $staff = $module->resolveData(['people_source' => 'agreement_staff'], $context);

    expect($investigators['people'])->toBe([]);
    expect($staff['people'])->toBe(['Sam Staff']);
});

it('labels the reporting period from the override or the report dates', function () {
    $agreement = Agreement::factory()->create(['name' => 'Harbor Agreement']);
    $report = batchAReport($agreement, [
        'period_start' => '2026-01-05',
        'period_end' => '2026-03-09',
    ]);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('title_page');

    $override = $module->resolveData(['period_label_override' => 'Spring cycle'], $context);
    $formatted = $module->resolveData([], $context);
    $missing = $module->resolveData([], ReportContext::fromReport(batchAReport($agreement, [
        'period_start' => null,
        'period_end' => null,
    ])));

    expect($override['period_label'])->toBe('Spring cycle');
    expect($override['default_period_label'])->toBe('January 5, 2026 – March 9, 2026');
    expect($module->sanitizeConfig(['period_label_override' => 'January 5, 2026 – March 9, 2026'], $context)['period_label_override'])->toBe('');
    expect($module->sanitizeConfig(['period_label_override' => 'Spring cycle'], $context)['period_display'])->toBe('custom');
    expect($formatted['period_label'])->toBe('January 5, 2026 – March 9, 2026');
    expect($formatted['agreement_title'])->toBe('Harbor Agreement');
    expect($missing['period_label'])->toBe('Reporting period not set');
    expect($module->outlineSubtitle(['agreement_title' => ''], $context))->toBe('Harbor Agreement');
    expect($module->outlineSubtitle(['agreement_title' => 'Cover title'], $context))->toBe('Cover title');
});

it('keeps additional names from a list of fields and stores the reporting period keys', function () {
    $agreement = Agreement::factory()->create();
    $context = ReportContext::fromReport(batchAReport($agreement, [
        'period_start' => '2026-01-05',
        'period_end' => '2026-03-09',
    ]));
    $module = app(ReportModuleRegistry::class)->get('title_page');

    $people = $module->sanitizeConfig([
        'custom_people' => ['Ada', '', ' Bea ', 'ada'],
    ], $context);
    $rows = $module->sanitizeConfig([
        'custom_people' => [
            'row-0' => ['value' => 'Cy', '_delete' => '0'],
            'row-1' => ['value' => 'Removed', '_delete' => '1'],
            'row-new-1' => ['value' => ' Dee '],
        ],
    ], $context);
    $sameAsReport = $module->sanitizeConfig([
        'period_start' => '2026-01-05',
        'period_end' => '2026-03-09',
    ], $context);
    $legacy = $module->sanitizeConfig([
        'period_label_override' => 'Spring cycle',
        'period_start' => '2026-13-40',
        'period_end' => 'not-a-date',
        'period_display' => 'nope',
    ], $context);
    $months = $module->sanitizeConfig([
        'period_display' => 'months',
        'period_start' => '2026-02-01',
        'period_end' => '2026-03-09',
        'period_label_override' => 'Ignored while months',
    ], $context);

    expect($people['custom_people'])->toBe(['Ada', 'Bea']);
    expect($rows['custom_people'])->toBe(['Cy', 'Dee']);
    expect($sameAsReport['period_start'])->toBe('')
        ->and($sameAsReport['period_end'])->toBe('');
    expect($legacy['period_display'])->toBe('custom')
        ->and($legacy['period_label_override'])->toBe('Spring cycle')
        ->and($legacy['period_start'])->toBe('')
        ->and($legacy['period_end'])->toBe('');
    expect($months['period_display'])->toBe('months')
        ->and($months['period_start'])->toBe('2026-02-01')
        ->and($months['period_end'])->toBe('')
        ->and($months['period_label_override'])->toBe('Ignored while months');
});

it('stores only deliverable dates that override the default window', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-06-30',
        'extension_end_date' => '2026-08-31',
    ]);
    $context = ReportContext::fromReport(batchAReport($agreement, ['period_end' => null]));
    $module = app(ReportModuleRegistry::class)->get('deliverable');

    $defaults = $module->sanitizeConfig(['window_start' => '2026-05-01', 'window_end' => '2026-08-31'], $context);
    $custom = $module->sanitizeConfig(['window_start' => '2026-05-12', 'window_end' => '2026-06-30'], $context);

    expect($defaults['window_start'])->toBe('')
        ->and($defaults['window_end'])->toBe('');
    expect($custom['window_start'])->toBe('2026-05-12')
        ->and($custom['window_end'])->toBe('2026-06-30');
});

it('labels a title page period as full dates, months, custom text, or the report dates', function () {
    $agreement = Agreement::factory()->create();
    $report = batchAReport($agreement, [
        'period_start' => '2026-01-05',
        'period_end' => '2026-03-09',
    ]);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('title_page');

    $full = $module->resolveData([
        'period_display' => 'full',
        'period_start' => '2026-01-01',
        'period_end' => '2026-11-30',
    ], $context);
    $months = $module->resolveData([
        'period_display' => 'months',
        'period_start' => '2026-01-05',
        'period_end' => '2026-11-30',
    ], $context);
    $sameMonth = $module->resolveData([
        'period_display' => 'months',
        'period_start' => '2026-03-02',
        'period_end' => '2026-03-20',
    ], $context);
    $crossYear = $module->resolveData([
        'period_display' => 'months',
        'period_start' => '2025-12-01',
        'period_end' => '2026-02-28',
    ], $context);
    $custom = $module->resolveData([
        'period_display' => 'custom',
        'period_label_override' => 'Spring cycle',
        'period_start' => '2025-12-01',
        'period_end' => '2026-02-28',
    ], $context);
    $inverted = $module->resolveData([
        'period_display' => 'full',
        'period_start' => '2026-05-01',
        'period_end' => '2026-01-02',
    ], $context);

    expect($full['period_label'])->toBe('January 1, 2026 – November 30, 2026');
    expect($months['period_label'])->toBe('January – November 2026');
    expect($sameMonth['period_label'])->toBe('March 2026');
    expect($crossYear['period_label'])->toBe('Dec 2025 – Feb 2026');
    expect($custom['period_label'])->toBe('Spring cycle');
    expect($inverted['period_label'])->toBe('January 5, 2026 – March 9, 2026');
    expect($inverted['period_range_invalid'])->toBeTrue();
    expect($full['period_range_invalid'])->toBeFalse();
});

it('merges agreement programs with programs used in the reporting window', function () {
    $agreement = Agreement::factory()->create();
    $alpha = Program::factory()->create(['name' => 'Alpha Program']);
    $middle = Program::factory()->create(['name' => 'Middle Program']);
    $outside = Program::factory()->create(['name' => 'Outside Program']);
    $agreement->programs()->attach($alpha);
    $inside = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-05-15']);
    $inside->programs()->attach($middle);
    $before = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-04-01']);
    $before->programs()->attach($outside);
    $context = ReportContext::fromReport(batchAReport($agreement));
    $module = app(ReportModuleRegistry::class)->get('title_page');

    $data = $module->resolveData(['show_program_badges' => true], $context);
    $hidden = $module->resolveData(['show_program_badges' => false], $context);
    $shown = view($module->printView(), [
        'block' => ['data' => $data],
        'report' => $context->report,
    ])->render();
    $withoutBadges = view($module->printView(), [
        'block' => ['data' => $hidden],
        'report' => $context->report,
    ])->render();

    expect($data['programs']->pluck('name')->all())->toBe(['Alpha Program', 'Middle Program']);
    expect($shown)->toContain('Programs')
        ->toContain('Alpha Program, Middle Program')
        ->not->toContain('program-badge')
        ->not->toContain('UConn')
        ->not->toContain('Innovate Impact');
    expect($withoutBadges)->not->toContain('Middle Program')->not->toContain('>Programs<');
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
    $report = batchAReport($agreement);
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
    batchAContribution($agreement, $deliverable, $workshopMay, ['credited_units' => 2]);
    batchAContribution($agreement, $deliverable, $workshopLater, ['credited_units' => 1.5]);
    batchAContribution($agreement, $deliverable, $coachingJune, ['credited_units' => 4]);
    batchAContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-09',
    ]), ['credited_units' => 8, 'cancelled' => true]);
    batchAContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-10',
    ]), ['credited_units' => 7, 'not_yet_complete' => true]);
    batchAContribution($agreement, $deliverable, Activity::factory()->for($type)->internalOnly()->hasAttached($agreement)->create([
        'engagement_date' => '2026-06-11',
    ]), ['credited_units' => 6]);
    batchAContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-04-02',
    ]), ['credited_units' => 5]);
    batchAContribution($agreement, $deliverable, Activity::factory()->for($type)->hasAttached($agreement)->create([
        'engagement_date' => '2026-07-01',
    ]), ['credited_units' => 5]);

    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $data = $module->resolveData(['show_previous' => '0'], $context);

    expect($module->sanitizeConfig(['deliverable_id' => $deliverable->id, 'heading_override' => 'Coaching'], $context)['heading_override'])->toBe('');
    expect($data['page_title'])->toBe('Coaching');
    expect($data['eyebrow'])->toBe('Foster Care · Families');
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

    expect($included['completed'])->toBe(28.5);

    $hidden = view($module->printView(), [
        'block' => ['data' => array_replace($data, ['show_breakdown_rows' => false])],
        'report' => $report,
    ])->render();

    expect($hidden)->toContain('7.5 of 10 completions<')->toContain('75%')->toContain('Total');
    expect($hidden)->not->toContain('Workshop');
});

it('credits allotted days, allotted hours, or observed hours', function () {
    $agreement = Agreement::factory()->create();
    $report = batchAReport($agreement);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('deliverable');
    $activity = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-05-12']);

    $days = AgreementDeliverable::factory()->for($agreement)->allottedTimeByUser('days')->create([
        'target_quantity' => 8,
    ]);
    batchAContribution($agreement, $days, $activity, [
        'credited_allotted_days' => 1.5,
        'credited_allotted_hours' => 99,
        'credited_hours' => 99,
    ]);
    batchAContribution($agreement, $days, Activity::factory()->hasAttached($agreement)->create([
        'engagement_date' => '2026-05-20',
    ]), [
        'credited_allotted_days' => 2.5,
    ]);

    $hours = AgreementDeliverable::factory()->for($agreement)->allottedTimeByUser('hours')->create([
        'target_quantity' => 10,
    ]);
    batchAContribution($agreement, $hours, $activity, [
        'credited_allotted_hours' => 3,
        'credited_allotted_days' => 9,
    ]);

    $observed = AgreementDeliverable::factory()->for($agreement)->observedTimeByContact()->create([
        'target_quantity' => 12,
    ]);
    batchAContribution($agreement, $observed, $activity, [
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

it('uses the module window and ignores a retired deliverable id', function () {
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
    $report = batchAReport($agreement, [
        'period_start' => '2026-05-01',
        'period_end' => '2026-07-31',
    ]);
    $may = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-05-12']);
    $june = Activity::factory()->hasAttached($agreement)->create(['engagement_date' => '2026-06-12']);
    batchAContribution($agreement, $deliverable, $may, ['credited_units' => 1]);
    batchAContribution($agreement, $deliverable, $june, ['credited_units' => 4]);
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
    $fallback = $module->resolveData(['deliverable_id' => $retired->id], $context);
    $open = $module->resolveData(['deliverable_id' => $deliverable->id], ReportContext::fromReport(batchAReport($agreement, [
        'period_start' => null,
        'period_end' => null,
    ])));

    expect($window['completed'])->toBe(5.0);
    expect($clean['window_start'])->toBe('');
    expect($clean['window_end'])->toBe('');
    expect($limited['completed'])->toBe(1.0);
    expect($limited['heading'])->toBe('May only');
    expect($module->outlineSubtitle(['heading_override' => 'May only'], $context))->toBe('May only');
    expect($fallback['deliverable']['id'])->toBe($deliverable->id);
    expect($open['period_label'])->toBe('January 1, 2026 – August 31, 2026');
    expect($open['completed'])->toBe(5.0);
});

it('counts credit from before the window in a Prev. column unless it is switched off', function () {
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['target_quantity' => 10]);
    $report = batchAReport($agreement);
    foreach (['2026-03-10' => 2, '2026-04-30' => 1, '2026-05-01' => 3] as $date => $units) {
        batchAContribution($agreement, $deliverable, Activity::factory()->hasAttached($agreement)->create(['engagement_date' => $date]), ['credited_units' => $units]);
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
    expect($html)->toContain('>Prev.</th>', '"Prev." is progress before May 1, 2026.');
});

it('leaves the deliverable page empty when none are active', function () {
    $report = batchAReport(Agreement::factory()->create());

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
    expect($full->reportEyebrow())->toBe('FOCUS · Implementation Support');
    expect($full->reportLabel())->toBe('Organization Meeting › Intake (FOCUS)');
    expect($familyOnly->reportTitle())->toBe('Implementation Support');
    expect($familyOnly->reportEyebrow())->toBe('FOCUS');
    expect($familyOnly->reportLabel())->toBe('Implementation Support (FOCUS)');
    expect($empty->reportTitle())->toBe('Deliverable');
    expect($empty->reportEyebrow())->toBeNull();
    expect($empty->reportLabel())->toBe('Deliverable');
});

it('wraps a twelve month deliverable calendar into two tables', function () {
    $agreement = Agreement::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create();
    $report = batchAReport($agreement, [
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
    $portrait = batchAReport($agreement, [
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
    ]);
    $landscape = batchAReport($agreement, [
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

it('cleans grouped bullet lines and drops a program that is not on the agreement', function () {
    $agreement = Agreement::factory()->create();
    $program = Program::factory()->create(['name' => 'Foster Program']);
    $linked = Program::factory()->create(['name' => 'Linked Program']);
    $outsider = Program::factory()->create(['name' => 'Outsider Program']);
    $agreement->programs()->attach($program);
    $activity = Activity::factory()->hasAttached($agreement)->create();
    $activity->programs()->attach($linked);
    $report = batchAReport($agreement);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('strengths');

    $clean = $module->sanitizeConfig([
        'heading' => '  Notes ',
        'groups' => [
            ['label' => '   ', 'items' => ['Kept bullet']],
            [
                'key' => 'system',
                'label' => ' System ',
                'program_id' => 'abc',
                'items' => ['  Clear ', ' ', 'Also clear'],
            ],
            [
                'label' => '   ',
                'program_id' => (string) $program->id,
                'items' => ['Visit'],
            ],
            [
                'label' => 'Outsider Program',
                'program_id' => $outsider->id,
                'items' => ['Nope'],
            ],
        ],
    ], $context);

    expect($clean['heading'])->toBe('Notes');
    expect($clean['groups'])->toHaveCount(4);
    expect($clean['groups'][0]['label'])->toBe('System');
    expect($clean['groups'][0]['items'])->toBe(['Kept bullet']);
    expect($clean['groups'][1]['program_id'])->toBeNull();
    expect($clean['groups'][1]['items'])->toBe(['Clear', 'Also clear']);
    expect($clean['groups'][2]['key'])->toBe('program-'.$program->id);
    expect($clean['groups'][2]['label'])->toBe('Foster Program');
    expect($clean['groups'][2]['program_id'])->toBe($program->id);
    expect($clean['groups'][3]['program_id'])->toBeNull();
    expect($clean['groups'][3]['label'])->toBe('Outsider Program');
    expect($module->sanitizeConfig([], $context)['groups'][0]['key'])->toBe('system');
    expect($module->sanitizeConfig(['heading' => 'Strengths'], $context)['heading'])->toBe('');

    $data = $module->resolveData($clean, $context);

    expect($data['has_any_items'])->toBeTrue();
    expect($data['available_programs']->pluck('name')->all())->toBe(['Foster Program', 'Linked Program']);

    $actions = app(ReportModuleRegistry::class)->get('action_items');
    $actionClean = $actions->sanitizeConfig([
        'groups' => [
            ['label' => 'System', 'items' => "Call the site\n\nSend the note"],
        ],
    ], $context);

    expect($actionClean['heading'])->toBe('');
    expect($actionClean['groups'][0]['items'])->toBe(['Call the site', 'Send the note']);
    expect($actions->resolveData($actionClean, $context)['heading'])->toBe('Action Items');
});

it('renders strengths and action items on separate pages and skips a blank group', function () {
    $agreement = Agreement::factory()->create();
    $report = batchAReport($agreement, ['title' => 'Notes']);
    $registry = app(ReportModuleRegistry::class);
    $strengths = $registry->get('strengths');
    $actions = $registry->get('action_items');
    $context = ReportContext::fromReport($report, true);
    $previewContext = ReportContext::fromReport($report, false);
    $config = [
        'groups' => [
            ['key' => 'system', 'label' => 'System', 'program_id' => null, 'items' => ['Families are engaged']],
            ['key' => 'unused', 'label' => 'Unused Group', 'program_id' => null, 'items' => []],
        ],
    ];

    $preview = view($strengths->printView(), [
        'block' => ['data' => $strengths->resolveData($config, $previewContext)],
        'report' => $report,
    ])->render();
    $pdf = view($strengths->printView(), [
        'block' => ['data' => $strengths->resolveData($config, $context)],
        'report' => $report,
    ])->render();
    $emptyPreview = view($actions->printView(), [
        'block' => ['data' => $actions->resolveData([], $previewContext)],
        'report' => $report,
    ])->render();
    $emptyPdf = view($actions->printView(), [
        'block' => ['data' => $actions->resolveData([], $context)],
        'report' => $report,
    ])->render();
    $namedOnly = view($strengths->printView(), [
        'block' => ['data' => $strengths->resolveData([
            'groups' => [
                ['key' => 'focus', 'label' => 'FOCUS', 'program_id' => null, 'items' => ['Family partners helped']],
            ],
        ], $context)],
        'report' => $report,
    ])->render();
    $bothGroups = view($actions->printView(), [
        'block' => ['data' => $actions->resolveData([
            'groups' => [
                ['key' => 'system', 'label' => 'System', 'program_id' => null, 'items' => ['Call the site']],
                ['key' => 'focus', 'label' => 'FOCUS', 'program_id' => null, 'items' => ['Send the note']],
            ],
        ], $context)],
        'report' => $report,
    ])->render();

    expect($preview)->toContain('Families are engaged')->not->toContain('Unused Group')->not->toContain('bullet-pair');
    expect($pdf)->toContain('Families are engaged')
        ->not->toContain('Unused Group')
        ->not->toContain('bullet-pair')
        ->not->toContain('<h3');
    expect($emptyPreview)->toContain('Add action items for each group.');
    expect($emptyPdf)->not->toContain('Add action items for each group.')->not->toContain('>System<');
    expect($namedOnly)->toContain('group-heading')->toContain('FOCUS');
    expect($bothGroups)->toContain('>System<')->toContain('>FOCUS<')->toContain('Call the site');
});

it('adds one deliverable block per active deliverable in sort order', function () {
    $agreement = Agreement::factory()->create();
    $later = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['sort_order' => 2]);
    $sooner = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create(['sort_order' => 1]);
    AgreementDeliverable::factory()->for($agreement)->retired()->completionByContact()->create(['sort_order' => 0]);
    $report = batchAReport($agreement);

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

it('renders the three batch A modules to html and an mpdf document', function () {
    $report = batchAPublicationReport();

    $html = app(ReportPdfRenderer::class)->renderHtml($report);
    $binary = app(ReportPdfRenderer::class)->renderPdfBinary($report->fresh());

    expect($html)->toContain('Harbor Agreement')
        ->toContain('Technical Assistance &amp; Training Report')
        ->toContain('Riley Staff')
        ->not->toContain(TitlePageModule::FALLBACK_DELIVERERS)
        ->toContain('Harbor Program · Families')
        ->toContain('2 of 4 completions<')
        ->toContain('50%')
        ->toContain('Families are engaged')
        ->toContain('Schedule the next visit')
        ->not->toContain('UConn')
        ->not->toContain('Innovate Impact')
        ->not->toContain('bullet-pair')
        ->not->toContain('<header class="report-banner">');

    $pages = preg_split('/class="report-page/', $html) ?: [];
    $strengthsPage = null;
    $actionPage = null;
    foreach ($pages as $page) {
        if (str_contains($page, 'Families are engaged')) {
            $strengthsPage = $page;
        }
        if (str_contains($page, 'Schedule the next visit')) {
            $actionPage = $page;
        }
    }

    expect($strengthsPage)->not->toBeNull()->not->toContain('Schedule the next visit');
    expect($actionPage)->not->toBeNull()->not->toContain('Families are engaged');
    expect($binary)->toStartWith('%PDF');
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

it('renders drawer fields for the batch A modules', function () {
    $report = batchAPublicationReport();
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

function batchAReport(Agreement $agreement, array $overrides = []): Report
{
    return Report::factory()->forAgreement($agreement)->create(array_replace([
        'period_start' => '2026-05-01',
        'period_end' => '2026-06-30',
        'title' => 'Quarterly report',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function batchAContribution(Agreement $agreement, AgreementDeliverable $deliverable, Activity $activity, array $overrides = []): DeliverableContribution
{
    $activity->loadMissing('activityType');

    $history = AgreementActivityHistory::query()->create([
        'agreement_id' => $agreement->id,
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
        'agreement_id' => $agreement->id,
        'activity_id' => $activity->id,
        'contribution_kind' => 'completion',
        'source_assignment_type' => 'contact',
        'counted_attribution_basis' => 'contact',
        'credited_units' => null,
        'credited_hours' => null,
        'credited_allotted_hours' => null,
        'credited_allotted_days' => null,
        'cancelled' => false,
        'not_yet_complete' => false,
    ], $overrides));
}

function batchAPublicationReport(): Report
{
    $agreement = Agreement::factory()->create([
        'name' => 'Harbor Agreement',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]);
    $program = Program::factory()->create(['name' => 'Harbor Program']);
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create([
        'name' => 'Coaching',
        'contact_family_id' => $family->id,
    ]);
    $person = User::factory()->create(['name' => 'Riley Staff']);
    $agreement->programs()->attach($program);
    $agreement->users()->attach($person);
    AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $program->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
        'target_quantity' => 4,
        'sort_order' => 1,
    ]);
    $activity = Activity::factory()->for($type)->hasAttached($agreement)->create([
        'user_id' => $person->id,
        'engagement_date' => '2026-05-12',
        'completion_count' => 2,
    ]);
    $deliverable = $agreement->deliverables()->first();
    if ($deliverable instanceof AgreementDeliverable) {
        batchAContribution($agreement, $deliverable, $activity, ['credited_units' => 2]);
    }
    $report = batchAReport($agreement, ['title' => 'Harbor Agreement']);
    $blocks = app(ReportModuleRegistry::class)->starterBlocks(ReportContext::fromReport($report));
    foreach ($blocks as $index => $block) {
        if ($block['type'] === 'strengths') {
            $blocks[$index]['config']['groups'][0]['items'] = ['Families are engaged'];
        }
        if ($block['type'] === 'action_items') {
            $blocks[$index]['config']['groups'][0]['items'] = ['Schedule the next visit'];
        }
    }
    $report->blocks()->createMany($blocks);

    return $report->fresh();
}
