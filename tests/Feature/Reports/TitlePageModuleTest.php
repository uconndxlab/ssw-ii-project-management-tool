<?php

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\AgreementCertificationCandidate;
use App\Models\CertificateEnrollment;
use App\Models\CertificationCandidate;
use App\Models\Program;
use App\Models\Team;
use App\Models\User;
use App\Models\UserCertificationDuty;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Support\ViewErrorBag;

beforeEach(function () {
    view()->share('errors', new ViewErrorBag);
});

it('lists national coaches from rostered enrollments and duties that cover the agreement', function () {
    [$project, $program] = createProjectWithProgram();
    $otherProgram = Program::factory()->create();
    $agreement = Agreement::factory()->create(['name' => 'Coach Agreement']);
    $agreement->programs()->attach($program);
    $report = reportForAgreement($agreement);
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
    expect($data['empty_sources'])->not->toContain('national_coaches');
    expect($data['available_users']->pluck('name')->all())->toContain('Ada Supervisor', 'Zoe Logger', 'Ivy Investigator', 'Quinn Other');
    expect($data['available_users']->pluck('name')->all())->not->toContain('Omar Outsider', 'Una Unrostered');
});

it('lists nobody and flags the source when no national coach is assigned', function () {
    $agreement = Agreement::factory()->create();
    $agreement->users()->attach(User::factory()->create(['name' => 'Sam Staff']));
    $logan = User::factory()->create(['name' => 'Logan Logger']);
    $report = reportForAgreement($agreement);
    Activity::factory()->hasAttached($agreement)->create([
        'user_id' => $logan->id,
        'engagement_date' => '2026-05-10',
    ]);
    $report->blocks()->create(['type' => 'title_page', 'config' => []]);

    $data = app(ReportModuleRegistry::class)->get('title_page')->resolveData([], ReportContext::fromReport($report));

    expect($data['people'])->toBe([]);
    expect($data['people_heading'])->toBe('National Coaches');
    expect($data['empty_sources'])->toContain('national_coaches')->not->toContain('activity_deliverers', 'agreement_staff');
    expect(app(ReportPdfRenderer::class)->renderHtml($report->fresh()))
        ->not->toContain('National Coaches')
        ->not->toContain('Logan Logger')
        ->not->toContain('Sam Staff');
});

it('uses chosen people only for the custom source and still appends extra names', function () {
    $agreement = Agreement::factory()->create();
    $chosen = User::factory()->create(['name' => 'Zoe Logger']);
    // Before the report's dates, which don't limit who can be chosen.
    Activity::factory()->hasAttached($agreement)->create(['user_id' => $chosen->id, 'engagement_date' => '2020-01-01']);
    $agreement->users()->attach(User::factory()->create(['name' => 'Sam Staff']));
    $report = reportForAgreement($agreement);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('title_page');

    $data = $module->resolveData([
        'people_source' => 'agreement_staff',
        'selected_user_ids' => [$chosen->id],
        'custom_people' => ['Extra Person', 'zoe logger', 'Extra Person'],
    ], $context);

    expect($data['people'])->toBe(['Sam Staff', 'Extra Person', 'zoe logger']);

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
    $report = reportForAgreement($agreement, [
        'period_start' => '2026-01-05',
        'period_end' => '2026-03-09',
    ]);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('title_page');

    $override = $module->resolveData(['period_label_override' => 'Spring cycle'], $context);
    $formatted = $module->resolveData([], $context);
    $missing = $module->resolveData([], ReportContext::fromReport(reportForAgreement($agreement, [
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
    $context = ReportContext::fromReport(reportForAgreement($agreement, [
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

it('labels a title page period as full dates, months, custom text, or the report dates', function () {
    $agreement = Agreement::factory()->create();
    $report = reportForAgreement($agreement, [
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
    $context = ReportContext::fromReport(reportForAgreement($agreement));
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
