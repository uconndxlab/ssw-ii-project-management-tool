<?php

use App\Enums\CertificateRequirementKind;
use App\Enums\CertificateRequirementPhase;
use App\Enums\CertificateTagOutcome;
use App\Enums\ProgramScopeMode;
use App\Models\Activity;
use App\Models\ActivityCertificationCandidate;
use App\Models\ActivityLoggingFieldAnswer;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementActivityHistory;
use App\Models\AgreementCertificationCandidate;
use App\Models\AgreementDeliverable;
use App\Models\Certificate;
use App\Models\CertificateAttestation;
use App\Models\CertificateAward;
use App\Models\CertificateEnrollment;
use App\Models\CertificateRequirement;
use App\Models\CertificationCandidate;
use App\Models\CertificationInstrument;
use App\Models\CertificationInstrumentSubmission;
use App\Models\ContactFamily;
use App\Models\DeliverableContribution;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Report;
use App\Models\SubActivity;
use App\Models\User;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Support\ViewErrorBag;

beforeEach(function () {
    view()->share('errors', new ViewErrorBag);
});

it('builds the certification matrix with quarters, cutoffs, bands, and unenrolled cells', function () {
    $agreement = Agreement::factory()->create();
    $coachingType = ActivityType::factory()->create(['name' => 'Coaching Session']);
    $observationType = ActivityType::factory()->create(['name' => 'Observation']);
    $trainingType = ActivityType::factory()->create(['name' => 'Training']);
    $coaching = Certificate::factory()->create([
        'name' => 'Coaching Certification',
        'sort_order' => 0,
        'program_scope_mode' => ProgramScopeMode::All,
        'renewal_matches_initial' => false,
        'default_window_months' => null,
    ]);
    $training = Certificate::factory()->create([
        'name' => 'Training Certification',
        'sort_order' => 1,
        'program_scope_mode' => ProgramScopeMode::All,
        'renewal_matches_initial' => true,
        'default_window_months' => null,
    ]);

    CertificateRequirement::factory()->activityCount()->create([
        'certificate_id' => $coaching->id,
        'phase' => CertificateRequirementPhase::Initial,
        'label' => 'Observed sessions',
        'activity_type_id' => $coachingType->id,
        'target_count' => 4,
        'sort_order' => 1,
        'window_months' => null,
    ]);
    CertificateRequirement::factory()->activityCount()->renewal()->create([
        'certificate_id' => $coaching->id,
        'label' => 'observed   sessions',
        'activity_type_id' => $coachingType->id,
        'target_count' => 2,
        'sort_order' => 1,
        'window_months' => null,
    ]);
    CertificateRequirement::factory()->activityCount()->create([
        'certificate_id' => $coaching->id,
        'phase' => CertificateRequirementPhase::Initial,
        'label' => 'Live observation',
        'activity_type_id' => $observationType->id,
        'target_count' => 3,
        'sort_order' => 2,
        'window_months' => null,
    ]);
    CertificateRequirement::factory()->activityCount()->renewal()->create([
        'certificate_id' => $coaching->id,
        'label' => 'Follow-up observation',
        'activity_type_id' => $observationType->id,
        'target_count' => 8,
        'sort_order' => 2,
        'window_months' => null,
    ]);
    $orientation = CertificateRequirement::factory()->attestation()->create([
        'certificate_id' => $coaching->id,
        'phase' => CertificateRequirementPhase::Initial,
        'label' => 'Orientation',
        'target_count' => 1,
        'sort_order' => 3,
    ]);
    $ethics = CertificateRequirement::factory()->attestation()->renewal()->create([
        'certificate_id' => $coaching->id,
        'label' => 'Ethics check',
        'activity_type_id' => $coachingType->id,
        'target_count' => 1,
        'sort_order' => 4,
    ]);
    CertificateRequirement::factory()->activityCount()->create([
        'certificate_id' => $training->id,
        'phase' => CertificateRequirementPhase::Initial,
        'label' => 'Training hours',
        'activity_type_id' => $trainingType->id,
        'target_count' => 6,
        'sort_order' => 1,
        'window_months' => null,
    ]);
    CertificateRequirement::factory()->activityCount()->renewal()->create([
        'certificate_id' => $training->id,
        'label' => 'Training hours',
        'activity_type_id' => $trainingType->id,
        'target_count' => 9,
        'sort_order' => 1,
        'window_months' => null,
    ]);

    $ada = CertificationCandidate::factory()->create(['name' => 'Ada Coach']);
    $bea = CertificationCandidate::factory()->create(['name' => 'Bea Coach']);
    $cal = CertificationCandidate::factory()->create(['name' => 'Cal Candidate']);
    foreach ([[$ada, 0], [$bea, 1], [$cal, 2]] as [$candidate, $sort]) {
        AgreementCertificationCandidate::factory()->create([
            'agreement_id' => $agreement->id,
            'certification_candidate_id' => $candidate->id,
            'sort_order' => $sort,
        ]);
    }

    $adaCoaching = CertificateEnrollment::factory()->create([
        'certification_candidate_id' => $ada->id,
        'certificate_id' => $coaching->id,
        'phase' => CertificateRequirementPhase::Initial,
        'cycle' => 1,
    ]);
    $beaCoaching = CertificateEnrollment::factory()->create([
        'certification_candidate_id' => $bea->id,
        'certificate_id' => $coaching->id,
        'phase' => CertificateRequirementPhase::Renewal,
        'cycle' => 2,
    ]);
    CertificateEnrollment::factory()->create([
        'certification_candidate_id' => $ada->id,
        'certificate_id' => $training->id,
        'phase' => CertificateRequirementPhase::Renewal,
        'cycle' => 1,
    ]);
    CertificateAward::factory()->create([
        'certificate_enrollment_id' => $beaCoaching->id,
        'cycle' => 2,
        'awarded_at' => '2026-06-01',
        'revoked_at' => '2026-06-02',
    ]);
    CertificateAward::factory()->create([
        'certificate_enrollment_id' => $beaCoaching->id,
        'cycle' => 1,
        'awarded_at' => '2026-03-31',
        'revoked_at' => null,
    ]);
    CertificateAttestation::factory()->create([
        'certificate_enrollment_id' => $adaCoaching->id,
        'certificate_requirement_id' => $orientation->id,
        'cycle' => 1,
        'satisfied' => true,
        'satisfied_at' => null,
    ]);
    CertificateAttestation::factory()->create([
        'certificate_enrollment_id' => $beaCoaching->id,
        'certificate_requirement_id' => $ethics->id,
        'cycle' => 2,
        'satisfied' => true,
        'satisfied_at' => '2026-10-15',
    ]);

    foreach ([
        ['2025-12-15', 1, false, false],
        ['2026-02-10', 1, false, false],
        ['2026-03-01', 9, true, false],
        ['2026-04-02', 7, false, true],
        ['2026-05-20', 2, false, false],
        ['2026-08-05', 1, false, false],
        ['2026-11-02', 1, false, false],
    ] as [$date, $units, $cancelled, $incomplete]) {
        batchBCountedActivity($ada, $coachingType, $date, $units, $cancelled, $incomplete);
    }
    batchBCountedActivity($ada, $observationType, '2026-01-20', 1, false, false);
    batchBCountedActivity($ada, $trainingType, '2026-01-08', 3, false, false);
    batchBCountedActivity($bea, $coachingType, '2026-03-15', 4, false, false);
    batchBCountedActivity($bea, $coachingType, '2026-04-12', 2, false, false);

    $report = batchBReport($agreement, ['period_start' => '2026-01-01', 'period_end' => '2026-12-31']);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('certification_progress');
    $sanitized = $module->sanitizeConfig([
        'heading' => '   ',
        'year' => '2026',
        'candidates_per_page' => 9,
        'certificate_ids' => [(string) $training->id, 'nope', $training->id, 999999],
        'candidate_ids' => [$ada->id, 'nope', 999999],
    ], $context);

    expect($sanitized['heading'])->toBe('')
        ->and($sanitized['year'])->toBe(2026)
        ->and($sanitized['candidates_per_page'])->toBe(3)
        ->and($sanitized['certificate_ids'])->toBe([$training->id])
        ->and($sanitized['candidate_ids'])->toBe([$ada->id])
        ->and($module->sanitizeConfig(['candidates_per_page' => 0], $context)['candidates_per_page'])->toBe(1)
        ->and($module->defaultConfig($context)['year'])->toBe(2026)
        ->and($module->defaultConfig($context)['candidates_per_page'])->toBe(2)
        ->and($module->label())->toBe('Certification Progress')
        ->and($module->orientation())->toBe('portrait')
        ->and($module->allowsMultiple())->toBeFalse()
        ->and($module->icon())->toBe('bi-award')
        ->and($module->supports($agreement))->toBeTrue()
        ->and($module->supports(Organization::factory()->create()))->toBeFalse();

    $defaults = $module->defaultConfig($context);
    expect($defaults['certificate_ids'])->toEqualCanonicalizing([$training->id, $coaching->id]);
    expect($defaults['candidate_ids'])->toBe([$ada->id, $bea->id, $cal->id]);
    expect($module->sanitizeConfig($defaults, $context))->toBe($defaults);
    $data = $module->resolveData($defaults, $context);
    expect($data['heading'])->toBe('Certification Progress');
    expect($data['available_candidates'])->toBe([
        ['id' => $ada->id, 'name' => 'Ada Coach'],
        ['id' => $bea->id, 'name' => 'Bea Coach'],
        ['id' => $cal->id, 'name' => 'Cal Candidate'],
    ]);
    expect(collect($data['available_certificates'])->pluck('name')->all())->toBe([
        'Coaching Certification',
        'Training Certification',
    ]);
    expect($data['candidate_bands'])->toHaveCount(2);
    expect(collect($data['candidate_bands'][0]['candidates'])->pluck('name')->all())->toBe(['Ada Coach', 'Bea Coach']);
    expect(collect($data['candidate_bands'][1]['candidates'])->pluck('name')->all())->toBe(['Cal Candidate']);
    expect(collect($data['candidate_bands'][0]['sections'])->pluck('heading')->all())->toBe([
        'COACHING CERTIFICATION',
        'TRAINING CERTIFICATION',
    ]);
    expect(collect($data['candidate_bands'][0]['sections'][0]['rows'])->map(fn (array $row): array => [$row['label'], $row['cert'], $row['recert']])->all())->toBe([
        ['Observed sessions', '4', '2'],
        ['Live observation', '3', '8'],
        ['Orientation', '1', 'NA'],
        ['Ethics check', 'NA', '1'],
    ]);
    expect(collect($data['candidate_bands'][0]['sections'][1]['rows'])->map(fn (array $row): array => [$row['label'], $row['cert'], $row['recert']])->all())->toBe([
        ['Training hours', '6', '6'],
    ]);
    expect(batchBMatrixCell($data, 0, 'COACHING CERTIFICATION', 'Observed sessions', 0))->toBe([
        'not_enrolled' => false, 'prev' => 1, 'q1' => 1, 'q2' => 2, 'q3' => 1, 'q4' => 1, 'total' => 6, 'percent' => 100,
    ]);
    expect(batchBMatrixCell($data, 0, 'COACHING CERTIFICATION', 'Observed sessions', 1))->toBe([
        'not_enrolled' => false, 'prev' => 0, 'q1' => 0, 'q2' => 2, 'q3' => 0, 'q4' => 0, 'total' => 2, 'percent' => 100,
    ]);
    expect(batchBMatrixCell($data, 0, 'COACHING CERTIFICATION', 'Live observation', 0)['q1'])->toBe(1);
    expect(batchBMatrixCell($data, 0, 'COACHING CERTIFICATION', 'Live observation', 0)['percent'])->toBe(33);
    expect(batchBMatrixCell($data, 0, 'COACHING CERTIFICATION', 'Orientation', 0))->toMatchArray([
        'not_enrolled' => false, 'prev' => 1, 'total' => 1, 'percent' => 100,
    ]);
    expect(batchBMatrixCell($data, 0, 'COACHING CERTIFICATION', 'Ethics check', 0))->toMatchArray([
        'not_enrolled' => false, 'total' => 0, 'percent' => null,
    ]);
    expect(batchBMatrixCell($data, 0, 'COACHING CERTIFICATION', 'Ethics check', 1))->toMatchArray([
        'not_enrolled' => false, 'q4' => 1, 'total' => 1, 'percent' => 100,
    ]);
    expect(batchBMatrixCell($data, 0, 'TRAINING CERTIFICATION', 'Training hours', 0))->toMatchArray([
        'not_enrolled' => false, 'q1' => 3, 'total' => 3, 'percent' => 50,
    ]);
    expect(batchBMatrixCell($data, 1, 'COACHING CERTIFICATION', 'Observed sessions', 0)['not_enrolled'])->toBeTrue();
    expect($data['footnotes'][0])->toBe('Q1 - Jan. - March, Q2 - Apr. - Jun., Q3 - Jul. - Sep., Q4 - Oct. - Dec. 2026');

    $cutoff = $module->resolveData($defaults, ReportContext::fromReport(
        batchBReport($agreement, ['period_end' => '2026-06-30']),
    ));

    expect(batchBMatrixCell($cutoff, 0, 'COACHING CERTIFICATION', 'Observed sessions', 0))->toMatchArray([
        'prev' => 1, 'q1' => 1, 'q2' => 2, 'q3' => 0, 'q4' => 0, 'total' => 4, 'percent' => 100,
    ]);
    expect(batchBMatrixCell($cutoff, 0, 'COACHING CERTIFICATION', 'Ethics check', 1))->toMatchArray([
        'q4' => 0, 'total' => 0, 'percent' => 0,
    ]);

    $filtered = $module->resolveData([
        'candidate_ids' => [$ada->id],
        'certificate_ids' => [$training->id],
        'candidates_per_page' => 2,
    ], $context);

    expect($filtered['candidate_bands'])->toHaveCount(1);
    expect(collect($filtered['candidate_bands'][0]['candidates'])->pluck('name')->all())->toBe(['Ada Coach']);
    expect(collect($filtered['candidate_bands'][0]['sections'])->pluck('heading')->all())->toBe(['TRAINING CERTIFICATION']);
    expect($filtered['available_candidates'])->toHaveCount(3);
    expect($data['pages'])->toHaveCount(1);
    expect(collect($data['pages'][0])->pluck('candidates')->map(fn (array $candidates): array => array_column($candidates, 'name'))->all())->toBe([
        ['Ada Coach', 'Bea Coach'],
        ['Cal Candidate'],
    ]);

    $html = view($module->printView(), ['block' => ['data' => $data], 'report' => $report])->render();

    expect($html)->toContain('COACHING CERTIFICATION')
        ->toContain('Ada Coach')
        ->toContain('cert-unenrolled')
        ->toContain('Q1 - Jan. - March, Q2 - Apr. - Jun., Q3 - Jul. - Sep., Q4 - Oct. - Dec. 2026')
        ->toContain('denotes any requirements met prior to the current calendar year.')
        ->not->toContain('cert-band-break')
        ->not->toContain('data-page-break')
        ->not->toContain('(continued)');
    expect(substr_count($html, 'Q1 - Jan. - March'))->toBe(1);
});

it('counts tool and training submissions once per eligible submission', function () {
    $agreement = Agreement::factory()->create();
    $certificate = Certificate::factory()->create([
        'name' => 'Tool Certification',
        'program_scope_mode' => ProgramScopeMode::All,
        'default_window_months' => null,
    ]);
    $tool = CertificationInstrument::factory()->create();
    $training = CertificationInstrument::factory()->create();
    CertificateRequirement::factory()->toolSubmission($tool)->create([
        'certificate_id' => $certificate->id,
        'label' => 'Observation tool',
        'target_count' => 2,
        'requires_passing' => true,
        'window_months' => null,
    ]);
    CertificateRequirement::factory()->create([
        'certificate_id' => $certificate->id,
        'kind' => CertificateRequirementKind::TrainingSections,
        'certification_instrument_id' => $training->id,
        'label' => 'Training sections',
        'target_count' => 1,
        'requires_passing' => true,
        'phase' => CertificateRequirementPhase::Initial,
        'window_months' => null,
    ]);
    $candidate = CertificationCandidate::factory()->create(['name' => 'Dee Candidate']);
    AgreementCertificationCandidate::factory()->create([
        'agreement_id' => $agreement->id,
        'certification_candidate_id' => $candidate->id,
    ]);
    CertificateEnrollment::factory()->create([
        'certification_candidate_id' => $candidate->id,
        'certificate_id' => $certificate->id,
        'phase' => CertificateRequirementPhase::Initial,
        'cycle' => 1,
    ]);

    $passed = batchBCountedActivity($candidate, ActivityType::factory()->create(), '2026-02-10', 5, false, false);
    CertificationInstrumentSubmission::factory()->create([
        'activity_certification_candidate_id' => $passed->id,
        'certification_instrument_id' => $tool->id,
        'outcome' => CertificateTagOutcome::Passed,
    ]);
    $failed = batchBCountedActivity($candidate, ActivityType::factory()->create(), '2026-05-02', 1, false, false);
    CertificationInstrumentSubmission::factory()->create([
        'activity_certification_candidate_id' => $failed->id,
        'certification_instrument_id' => $tool->id,
        'outcome' => CertificateTagOutcome::NotPassed,
    ]);
    $sections = batchBCountedActivity($candidate, ActivityType::factory()->create(), '2026-08-03', 4, false, false);
    CertificationInstrumentSubmission::factory()->create([
        'activity_certification_candidate_id' => $sections->id,
        'certification_instrument_id' => $training->id,
        'outcome' => CertificateTagOutcome::Passed,
    ]);

    $context = ReportContext::fromReport(batchBReport($agreement));
    $module = app(ReportModuleRegistry::class)->get('certification_progress');
    $data = $module->resolveData(['candidates_per_page' => 1] + $module->defaultConfig($context), $context);

    expect(batchBMatrixCell($data, 0, 'TOOL CERTIFICATION', 'Observation tool', 0))->toMatchArray([
        'q1' => 1, 'q2' => 0, 'total' => 1, 'percent' => 50,
    ]);
    expect(batchBMatrixCell($data, 0, 'TOOL CERTIFICATION', 'Training sections', 0))->toMatchArray([
        'q3' => 1, 'total' => 1, 'percent' => 100,
    ]);
});

it('cross-tabulates provider contacts, cancellations, end dates, and totals', function () {
    $agreement = Agreement::factory()->create();
    $coaching = ActivityType::factory()->create(['name' => 'Coaching Session']);
    $email = ActivityType::factory()->create(['name' => 'Email Contacts']);
    $meeting = ActivityType::factory()->create(['name' => 'Organization Meeting']);
    $workshop = ActivityType::factory()->create(['name' => 'Workshop']);
    $alpha = Organization::factory()->create(['name' => 'Alpha Clinic']);
    $beta = Organization::factory()->create(['name' => 'Beta House']);
    $gamma = Organization::factory()->create(['name' => 'Gamma Quiet']);
    $delta = Organization::factory()->create(['name' => 'Delta Outreach']);
    foreach ([$alpha, $beta, $gamma] as $organization) {
        $agreement->organizations()->attach($organization->id, ['payor_source' => false, 'recipient' => false]);
    }

    batchBActivity($agreement, $coaching, '2026-02-01', [$alpha->id], ['completion_count' => 4]);
    batchBActivity($agreement, $coaching, '2026-03-01', [$alpha->id]);
    batchBActivity($agreement, $email, '2026-02-02', [$alpha->id, $beta->id], ['completion_count' => 8]);
    batchBActivity($agreement, $coaching, '2026-04-01', [$alpha->id], ['cancelled' => true]);
    batchBActivity($agreement, $workshop, '2026-04-15', [$alpha->id], ['cancelled' => true]);
    batchBActivity($agreement, $meeting, '2026-05-01', [$beta->id]);
    batchBActivity($agreement, $email, '2026-05-20', [$delta->id]);
    batchBActivity($agreement, $coaching, '2026-05-21', []);
    batchBActivity($agreement, $coaching, '2025-12-01', [$alpha->id]);

    $report = batchBReport($agreement, ['period_start' => '2026-01-01', 'period_end' => '2026-06-30']);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('contacts_by_provider');
    $defaults = $module->defaultConfig($context);

    expect($defaults['activity_type_ids'])->toBe([$coaching->id, $email->id, $meeting->id, $workshop->id]);
    expect($defaults['include_cancelled_column'])->toBeTrue();
    expect($defaults['cancelled_column_label'])->toBe('');
    expect($defaults['show_end_date_column'])->toBeFalse();
    expect($defaults['include_empty_organizations'])->toBeTrue();
    expect($module->resolveData(['cancelled_column_label' => '  '], $context)['cancelled_column_label'])->toBe('Cancelled');

    $config = $module->sanitizeConfig([
        'activity_type_ids' => [$email->id, $coaching->id],
        'include_cancelled_column' => true,
        'cancelled_column_label' => 'Called off',
        'show_end_date_column' => true,
        'end_date_column_sublabel' => 'No longer coaching',
        'organization_end_dates' => [
            $alpha->id => '',
            $beta->id => '2026-08-15',
            $delta->id => '2026-02-30',
            'nope' => '2026-04-01',
        ],
        'include_empty_organizations' => false,
    ], $context);
    $data = $module->resolveData($config, $context);

    expect($config['activity_type_ids'])->toBe([$email->id, $coaching->id]);
    expect($config['organization_end_dates'])->toBe([$beta->id => '2026-08-15']);
    expect($config['end_date_column_sublabel'])->toBe('');
    expect(collect($data['columns'])->pluck('name')->all())->toBe(['Coaching Session', 'Email Contacts']);
    expect(collect($data['available_activity_types'])->pluck('name')->all())->toContain('Workshop');
    expect(collect($data['rows'])->pluck('name')->all())->toBe(['Alpha Clinic', 'Beta House', 'Delta Outreach']);
    expect(collect($data['rows'])->firstWhere('name', 'Alpha Clinic'))->toMatchArray([
        'counts' => [$coaching->id => 2, $email->id => 1],
        'cancelled' => 2,
        'end_date' => '',
    ]);
    expect(collect($data['rows'])->firstWhere('name', 'Beta House')['counts'])->toBe([
        $coaching->id => 0,
        $email->id => 1,
    ]);
    expect(collect($data['rows'])->firstWhere('name', 'Delta Outreach')['counts'][$email->id])->toBe(1);
    expect($data['column_totals'])->toBe([$coaching->id => 2, $email->id => 3]);
    expect($data['cancelled_total'])->toBe(2);

    $withEmpty = $module->resolveData([
        'activity_type_ids' => [$coaching->id, $email->id],
        'include_empty_organizations' => true,
        'include_cancelled_column' => true,
    ], $context);

    expect(collect($withEmpty['rows'])->pluck('name')->all())->toBe([
        'Alpha Clinic',
        'Beta House',
        'Delta Outreach',
        'Gamma Quiet',
    ]);
    expect($withEmpty['column_totals'])->toBe($data['column_totals']);

    $all = $module->resolveData($defaults, $context);

    expect(collect($all['columns'])->pluck('name')->all())->toBe([
        'Coaching Session',
        'Email Contacts',
        'Organization Meeting',
        'Workshop',
    ]);
    expect($all['column_totals'][$workshop->id])->toBe(0);
    expect(collect($all['rows'])->firstWhere('name', 'Beta House')['counts'][$meeting->id])->toBe(1);

    $html = view($module->printView(), ['block' => ['data' => $data], 'report' => $report])->render();

    expect($html)->toContain('Called off', 'Aug 15, 2026', 'No longer coaching', 'Alpha Clinic');
    $editor = view($module->editorView(), ['block' => ['id' => 'providers', 'module' => $module, 'config' => $config, 'data' => $data]])->render();
    expect($editor)->toContain('type="date" name="config[organization_end_dates]['.$beta->id.']" value="2026-08-15"')
        ->toContain('2 of 4');
    expect($module->orientation())->toBe('portrait');
    expect($module->icon())->toBe('bi-building');
});

it('prints a single empty state when no certificates, candidates or activity types are selected', function (string $type, string $field, string $message) {
    $report = batchBPublicationReport();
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

it('shows the program model by default and can hide it', function () {
    $agreement = Agreement::factory()->create();
    $harbor = Program::factory()->create(['name' => 'Harbor Program']);
    $inland = Program::factory()->create(['name' => 'Inland']);
    $agreement->programs()->attach($harbor);
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    $sub = SubActivity::factory()->create(['name' => 'Home visit', 'activity_type_id' => $type->id]);
    $north = Organization::factory()->create(['name' => 'North Clinic']);
    $south = Organization::factory()->create(['name' => 'South Clinic']);
    $activity = batchBActivity($agreement, $type, '2026-05-12', [$south->id, $north->id], ['sub_activity_id' => $sub->id]);
    $activity->programs()->attach([$harbor->id]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $harbor->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
    ]);
    batchBContribution($agreement, $deliverable, $activity);
    $other = Agreement::factory()->create();
    $elsewhere = Program::factory()->create(['name' => 'Elsewhere']);
    $otherDeliverable = AgreementDeliverable::factory()->for($other)->completionByContact()->create([
        'program_id' => $elsewhere->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
    ]);
    batchBContribution($other, $otherDeliverable, $activity);
    batchBActivity($agreement, $type, '2026-06-01', []);
    batchBActivity($agreement, $type, '2025-12-31', [])->programs()->attach($inland);

    $report = batchBReport($agreement);
    $module = app(ReportModuleRegistry::class)->get('contact_list');
    $context = ReportContext::fromReport($report);

    expect($module->defaultConfig($context)['show_model_column'])->toBeTrue();
    expect($module->sanitizeConfig(['show_model_column' => 'nope'], $context)['show_model_column'])->toBeTrue();
    expect($module->sanitizeConfig(['show_model_column' => '0'], $context)['show_model_column'])->toBeFalse();
    $single = $module->resolveData([], $context);
    expect($single['show_model'])->toBeTrue();
    expect($module->orientation())->toBe('portrait');
    expect($module->icon())->toBe('bi-table');

    expect($single['rows'][0])->toMatchArray([
        'date' => 'May 12, 2026',
        'deliverable' => 'Coaching (Harbor Program)',
        'contact' => 'Coaching › Home visit',
        'organizations' => 'North Clinic, South Clinic',
    ]);
    expect($single['rows'][0]['deliverable'])->not->toContain('Elsewhere');
    expect($single['rows'][1])->toMatchArray([
        'date' => 'Jun 1, 2026',
        'deliverable' => 'Families',
        'contact' => 'Coaching',
        'organizations' => '',
    ]);

    $activity->programs()->attach($inland);
    $shown = $module->resolveData([], $context);

    expect($shown['show_model'])->toBeTrue();
    expect($shown['rows'][0]['model'])->toBe('Harbor Program, Inland');

    $hidden = $module->resolveData(['show_organizations' => false, 'show_model_column' => false], $context);
    $html = view($module->printView(), ['block' => ['data' => $hidden], 'report' => $report])->render();

    expect($hidden['show_model'])->toBeFalse();
    expect($hidden['show_organizations'])->toBeFalse();
    expect($hidden['pages'])->toHaveCount(1);
    expect($html)->toContain('Coaching (Harbor Program)')
        ->toContain('Contact List')
        ->not->toContain('>Organizations<')
        ->not->toContain('>Model<')
        ->not->toContain('data-page-break')
        ->not->toContain('1 of');
});

it('matches attendee and summary fields and formats extra logging answers', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Coaching']);
    $sub = SubActivity::factory()->create(['name' => 'Home visit', 'activity_type_id' => $type->id]);
    $riley = User::factory()->create(['name' => 'Riley Staff']);
    $pat = User::factory()->create(['name' => 'Pat Participant']);
    $org = Organization::factory()->create(['name' => 'Harbor Clinic']);
    $activity = batchBActivity($agreement, $type, '2026-05-04', [$org->id], [
        'user_id' => $riley->id,
        'sub_activity_id' => $sub->id,
    ]);
    $activity->participants()->attach([$pat->id, $riley->id]);

    $people = batchBLoggingField($agreement, 'People present', 'external-attendees', 0);
    $session = batchBLoggingField($agreement, 'Session attendees', 'session-attendees', 1);
    $summary = batchBLoggingField($agreement, 'Visit summary', 'visit-summary', 2);
    $topic = batchBLoggingField($agreement, 'Topic', 'topic', 3, [
        'field_type' => LoggingField::FIELD_TYPE_SELECT,
        'options_json' => [
            ['id' => 'coach', 'label' => 'Coaching'],
            ['id' => 'train', 'label' => 'Training'],
        ],
    ]);
    $modes = batchBLoggingField($agreement, 'Modes', 'modes', 4, [
        'field_type' => LoggingField::FIELD_TYPE_MULTISELECT,
        'options_json' => [
            ['id' => 'in-person', 'label' => 'In person'],
            ['id' => 'virtual', 'label' => 'Virtual'],
        ],
    ]);
    $handout = batchBLoggingField($agreement, 'Handout', 'handout', 5, ['field_type' => 'document']);
    $followUp = batchBLoggingField($agreement, 'Follow up', 'follow-up', 6, ['field_type' => LoggingField::FIELD_TYPE_CHECKBOX]);
    $notes = batchBLoggingField($agreement, 'Notes', 'notes', 8);
    $parking = LoggingField::factory()->create(['name' => 'Parking', 'slug' => 'parking', 'sort_order' => 7]);

    batchBAnswer($activity, $people, 'Guest Coach');
    batchBAnswer($activity, $summary, 'Harbor summary line');
    batchBAnswer($activity, $topic, 'coach');
    ActivityLoggingFieldAnswer::factory()->multiselect(['virtual', 'in-person'])->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $modes->id,
        'context_type' => 'agreement',
        'context_id' => $agreement->id,
    ]);
    ActivityLoggingFieldAnswer::factory()->document('reports/agenda.pdf', 'agenda.pdf')->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $handout->id,
        'context_type' => 'agreement',
        'context_id' => $agreement->id,
    ]);
    ActivityLoggingFieldAnswer::factory()->boolean(true)->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $followUp->id,
        'context_type' => 'agreement',
        'context_id' => $agreement->id,
    ]);
    batchBAnswer($activity, $notes, '   ');
    batchBAnswer($activity, $parking, 'Lot B');

    $report = batchBReport($agreement);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('contact_details');
    $defaults = $module->defaultConfig($context);

    expect($defaults['attendees_field_id'])->toBe($people->id);
    expect($defaults['summary_field_id'])->toBe($summary->id);
    expect($defaults['extra_logging_field_ids'])->toBe([]);
    expect($defaults['attendees_field_id'])->not->toBe($session->id);
    expect($module->sanitizeConfig(['attendees_field_id' => ''], $context)['attendees_field_id'])->toBeNull();
    expect($module->icon())->toBe('bi-card-text');
    expect($module->orientation())->toBe('portrait');

    $data = $module->resolveData([
        'attendees_field_id' => $people->id,
        'summary_field_id' => $summary->id,
        'include_internal_staff_in_attendees' => true,
        'extra_logging_field_ids' => [$followUp->id, $topic->id, $notes->id, $modes->id, $handout->id],
    ], $context);

    expect(collect($data['available_logging_fields'])->pluck('name')->all())->toContain('Parking', 'People present');
    expect($data['entries'])->toHaveCount(1);
    expect($data['entries'][0])->toMatchArray([
        'date' => 'May 4, 2026',
        'title' => 'Coaching › Home visit',
        'organizations' => 'Harbor Clinic',
        'attendees' => 'Riley Staff, Pat Participant, Guest Coach',
        'summary' => 'Harbor summary line',
    ]);
    expect($data['entries'][0]['extra_fields'])->toBe([
        ['label' => 'Topic', 'value' => 'Coaching'],
        ['label' => 'Modes', 'value' => 'Virtual, In person'],
        ['label' => 'Handout', 'value' => 'agenda.pdf'],
        ['label' => 'Follow up', 'value' => 'Yes'],
        ['label' => 'Notes', 'value' => '—'],
    ]);

    $withoutStaff = $module->resolveData([
        'attendees_field_id' => $people->id,
        'summary_field_id' => $summary->id,
        'include_internal_staff_in_attendees' => false,
    ], $context);

    expect($withoutStaff['entries'][0]['attendees'])->toBe('Guest Coach');
    expect($withoutStaff['entries'][0]['extra_fields'])->toBe([]);

    $html = view($module->printView(), ['block' => ['data' => $data], 'report' => $report])->render();

    expect($html)->toContain('Harbor summary line', 'agenda.pdf', 'Riley Staff, Pat Participant, Guest Coach', '<th>Notes</th>', '<td>—</td>');
});

it('reserves space for unanswered logging fields on each contact detail card', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Coaching']);
    $notes = batchBLoggingField($agreement, 'Notes', 'notes', 1);
    $topic = batchBLoggingField($agreement, 'Topic', 'topic', 2);
    foreach (range(1, 6) as $day) {
        batchBActivity($agreement, $type, sprintf('2026-05-%02d', $day), []);
    }
    $context = ReportContext::fromReport(batchBReport($agreement));
    $module = app(ReportModuleRegistry::class)->get('contact_details');

    $all = $module->sanitizeConfig(['extra_logging_field_ids' => [$notes->id, $topic->id]], $context);
    expect($all['extra_logging_field_ids'])->toBe([$notes->id, $topic->id]);
    $data = $module->resolveData($all, $context);

    $none = $module->resolveData(['extra_logging_field_ids' => []], $context);
    expect($none['entries'][0]['extra_fields'])->toBe([]);
    expect($module->sanitizeConfig(['extra_logging_field_ids' => [999999]], $context)['extra_logging_field_ids'])->toBe([]);
    $html = view($module->printView(), ['block' => ['data' => $none]])->render();
    expect(substr_count($html, 'No additional logging fields selected.'))->toBe(1);

    expect($module->resolveData([], $context)['pages'])->toHaveCount(1);
    expect($data['pages'])->toHaveCount(2);
    expect($data['pages'][1][0]['extra_fields'])->toBe([
        ['label' => 'Notes', 'value' => '—'],
        ['label' => 'Topic', 'value' => '—'],
    ]);
});

it('repeats the contact list heading and header when the rows fill another page', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    $organization = Organization::factory()->create([
        'name' => 'Shenandoah Valley Regional Family Support and Training Collaborative',
    ]);
    foreach (range(1, 28) as $day) {
        batchBActivity($agreement, $type, sprintf('2026-05-%02d', min($day, 28)), [$organization->id]);
    }

    $report = batchBReport($agreement);
    $data = app(ReportModuleRegistry::class)->get('contact_list')->resolveData([], ReportContext::fromReport($report));
    $html = view('reports.modules.print.contact-list', [
        'block' => ['data' => $data],
        'report' => $report,
    ])->render();

    expect(count($data['pages']))->toBeGreaterThan(1);
    expect(collect($data['pages'])->flatten(1))->toHaveCount(28);
    expect(substr_count($html, '<thead>'))->toBe(count($data['pages']));
    expect(substr_count($html, 'data-page-break'))->toBe(count($data['pages']) - 1);
    expect($html)->toContain('Contact List <span class="section-page-count">1 of '.count($data['pages']))
        ->toContain('Contact List (continued)');
});

it('keeps a contact list of short one-line rows on a single page', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    foreach (range(1, 25) as $day) {
        batchBActivity($agreement, $type, sprintf('2026-05-%02d', $day), []);
    }

    $data = app(ReportModuleRegistry::class)->get('contact_list')
        ->resolveData([], ReportContext::fromReport(batchBReport($agreement)));

    expect($data['pages'])->toHaveCount(1);
});

it('splits a contact list of short rows onto two landscape pages', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    foreach (range(1, 25) as $day) {
        batchBActivity($agreement, $type, sprintf('2026-05-%02d', $day), []);
    }

    $portraitReport = batchBReport($agreement);
    $landscapeReport = batchBReport($agreement);
    $portraitReport->blocks()->createMany([
        ['type' => 'title_page', 'config' => []],
        ['type' => 'contact_list', 'config' => ['orientation' => 'portrait']],
    ]);
    $landscapeReport->blocks()->createMany([
        ['type' => 'title_page', 'config' => []],
        ['type' => 'contact_list', 'config' => ['orientation' => 'landscape']],
    ]);
    $renderer = app(ReportPdfRenderer::class);

    $portrait = collect($renderer->resolveBlocks($portraitReport))->firstWhere('type', 'contact_list');
    $landscape = collect($renderer->resolveBlocks($landscapeReport))->firstWhere('type', 'contact_list');

    expect($portrait['data']['pages'])->toHaveCount(1);
    expect(collect($portrait['data']['pages'])->flatten(1))->toHaveCount(25);
    expect($landscape['data']['pages'])->toHaveCount(2);
    expect(collect($landscape['data']['pages'])->flatten(1))->toHaveCount(25);
    expect(count($landscape['data']['pages'][0]))->toBeLessThan(25);
});

it('keeps each contact detail entry on one page and repeats the heading', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Coaching']);
    $summary = batchBLoggingField($agreement, 'Visit summary', 'visit-summary', 1);
    $paragraph = 'The visit covered the family goal, the coaching plan, and the next steps for the caregiver. ';
    foreach (range(1, 6) as $day) {
        $activity = batchBActivity($agreement, $type, sprintf('2026-06-%02d', $day), []);
        batchBAnswer($activity, $summary, str_repeat($paragraph, 8).'Entry '.$day.'.');
    }

    $report = batchBReport($agreement);
    $module = app(ReportModuleRegistry::class)->get('contact_details');
    $data = $module->resolveData([
        'summary_field_id' => $summary->id,
    ], ReportContext::fromReport($report));
    $html = view($module->printView(), [
        'block' => ['data' => $data],
        'report' => $report,
    ])->render();

    expect($data['entries'])->toHaveCount(6);
    expect(count($data['pages']))->toBeGreaterThan(1);
    expect(collect($data['pages'])->flatten(1))->toHaveCount(6);
    expect(substr_count($html, 'class="detail-card"'))->toBe(6);
    expect(substr_count($html, 'data-page-break'))->toBe(count($data['pages']) - 1);
    expect($html)->toContain('Contact Details (continued)')
        ->toContain('Entry 1.')
        ->toContain('Entry 6.');
    foreach ($data['pages'] as $page) {
        expect($page)->not->toBeEmpty();
    }
});

it('repeats the certification heading when a later band starts a new page', function () {
    $cell = [
        'not_enrolled' => false,
        'prev' => 0,
        'q1' => 1,
        'q2' => 0,
        'q3' => 0,
        'q4' => 0,
        'total' => 1,
        'percent' => 50,
    ];
    $band = [
        'candidates' => [['id' => 1, 'name' => 'Ada Coach']],
        'sections' => [[
            'heading' => 'COACHING CERTIFICATION',
            'rows' => [[
                'label' => 'Observed sessions',
                'cert' => '4',
                'recert' => '2',
                'cells' => [$cell],
            ]],
        ]],
    ];
    $report = batchBReport(Agreement::factory()->create());
    $html = view('reports.modules.print.certification-progress', [
        'block' => ['data' => [
            'heading' => 'Certification Progress',
            'candidate_bands' => [$band, $band],
            'pages' => [[$band], [$band]],
            'footnotes' => [
                'Q1 - Jan. - March, Q2 - Apr. - Jun., Q3 - Jul. - Sep., Q4 - Oct. - Dec. 2026',
                '"Prev." denotes any requirements met prior to the current calendar year.',
            ],
        ]],
        'report' => $report,
    ])->render();

    expect(substr_count($html, '<thead>'))->toBe(2);
    expect(substr_count($html, 'data-page-break'))->toBe(1);
    expect(substr_count($html, 'Q1 - Jan. - March'))->toBe(1);
    expect($html)->toContain('Certification Progress <span class="section-page-count">1 of 2')
        ->toContain('Certification Progress (continued)')
        ->toContain('2 of 2')
        ->not->toContain('cert-band-break');
});

it('uses the current year when a certification report has no period end', function () {
    $this->travelTo('2024-03-01');
    $agreement = Agreement::factory()->create();
    $module = app(ReportModuleRegistry::class)->get('certification_progress');
    $report = Report::factory()->forAgreement($agreement)->create(['period_end' => null]);

    expect($module->defaultConfig(ReportContext::fromReport($report))['year'])->toBe(2024);
});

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

    $blocks = $registry->starterBlocks(ReportContext::fromReport(batchBReport($agreement)));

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
    $bareBlocks = $registry->starterBlocks(ReportContext::fromReport(batchBReport($bare)));

    expect(array_column($bareBlocks, 'type'))->toBe([
        'title_page',
        'strengths',
        'action_items',
        'contact_list',
        'contact_details',
    ]);
});

it('renders the agreement modules to html and an mpdf document', function () {
    $report = batchBPublicationReport();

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

it('renders drawer fields for the batch B modules', function () {
    $report = batchBPublicationReport();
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

/**
 * @param  array<string, mixed>  $overrides
 */
function batchBReport(Agreement $agreement, array $overrides = []): Report
{
    return Report::factory()->forAgreement($agreement)->create(array_replace([
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
        'title' => 'Batch report',
    ], $overrides));
}

function batchBCountedActivity(
    CertificationCandidate $candidate,
    ActivityType $type,
    string $date,
    int $units,
    bool $cancelled,
    bool $incomplete,
): ActivityCertificationCandidate {
    $activity = Activity::factory()->create([
        'activity_type_id' => $type->id,
        'engagement_date' => $date,
        'completion_count' => 99,
        'cancelled' => $cancelled,
        'not_yet_complete' => $incomplete,
    ]);

    return ActivityCertificationCandidate::factory()->create([
        'activity_id' => $activity->id,
        'certification_candidate_id' => $candidate->id,
        'completion_units' => $units,
    ]);
}

/**
 * @param  list<int>  $organizationIds
 * @param  array<string, mixed>  $overrides
 */
function batchBActivity(Agreement $agreement, ActivityType $type, string $date, array $organizationIds, array $overrides = []): Activity
{
    $activity = Activity::factory()->create(array_replace([
        'activity_type_id' => $type->id,
        'engagement_date' => $date,
        'completion_count' => 1,
        'cancelled' => false,
        'not_yet_complete' => false,
    ], $overrides));
    $activity->agreements()->attach($agreement);
    if ($organizationIds !== []) {
        $activity->organizations()->attach($organizationIds);
    }

    return $activity;
}

function batchBContribution(Agreement $agreement, AgreementDeliverable $deliverable, Activity $activity): DeliverableContribution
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

    return DeliverableContribution::query()->create([
        'agreement_activity_history_id' => $history->id,
        'agreement_deliverable_id' => $deliverable->id,
        'agreement_id' => $agreement->id,
        'activity_id' => $activity->id,
        'contribution_kind' => 'completion',
        'source_assignment_type' => 'contact',
        'counted_attribution_basis' => 'contact',
        'cancelled' => false,
        'not_yet_complete' => false,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function batchBLoggingField(Agreement $agreement, string $name, string $slug, int $sort, array $overrides = []): LoggingField
{
    $field = LoggingField::factory()->forAgreements()->create(array_replace([
        'name' => $name,
        'slug' => $slug,
        'sort_order' => $sort,
        'field_type' => 'text',
    ], $overrides));
    $agreement->loggingFields()->attach($field->id, ['is_required' => false, 'sort_order' => $sort]);

    return $field;
}

function batchBAnswer(Activity $activity, LoggingField $field, string $value): void
{
    ActivityLoggingFieldAnswer::factory()->text($value)->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $field->id,
        'context_type' => 'agreement',
        'context_id' => $activity->agreements()->value('agreements.id'),
    ]);
}

/**
 * @param  array<string, mixed>  $data
 * @return array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}
 */
function batchBMatrixCell(array $data, int $band, string $heading, string $label, int $candidateIndex): array
{
    $section = collect($data['candidate_bands'][$band]['sections'])->firstWhere('heading', $heading);
    $row = collect(is_array($section) ? $section['rows'] : [])->firstWhere('label', $label);
    $cell = is_array($row) ? ($row['cells'][$candidateIndex] ?? null) : null;

    if (! is_array($cell)) {
        throw new RuntimeException("Missing matrix cell [{$heading} / {$label}].");
    }

    return $cell;
}

function batchBPublicationReport(): Report
{
    $agreement = Agreement::factory()->create([
        'name' => 'Batch Harbor Agreement',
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
    $organization = Organization::factory()->create(['name' => 'Harbor Clinic']);
    $agreement->programs()->attach($program);
    $agreement->users()->attach($person);
    $agreement->organizations()->attach($organization->id, ['payor_source' => false, 'recipient' => false]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $program->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
        'target_quantity' => 4,
        'sort_order' => 1,
    ]);
    $activity = batchBActivity($agreement, $type, '2026-05-04', [$organization->id], ['user_id' => $person->id]);
    batchBContribution($agreement, $deliverable, $activity);
    $candidate = CertificationCandidate::factory()->create(['name' => 'Casey Candidate']);
    AgreementCertificationCandidate::factory()->create([
        'agreement_id' => $agreement->id,
        'certification_candidate_id' => $candidate->id,
    ]);
    $certificate = Certificate::factory()->create([
        'name' => 'Batch Certificate',
        'program_scope_mode' => ProgramScopeMode::All,
    ]);
    CertificateEnrollment::factory()->create([
        'certification_candidate_id' => $candidate->id,
        'certificate_id' => $certificate->id,
    ]);
    $summary = batchBLoggingField($agreement, 'Visit summary', 'visit-summary', 1);
    batchBAnswer($activity, $summary, 'Harbor summary line');

    $report = batchBReport($agreement, ['title' => 'Batch Harbor Agreement']);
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
