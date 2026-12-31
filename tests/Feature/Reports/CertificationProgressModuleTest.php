<?php

use App\Enums\CertificateRequirementKind;
use App\Enums\CertificateRequirementPhase;
use App\Enums\CertificateTagOutcome;
use App\Enums\ProgramScopeMode;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementCertificationCandidate;
use App\Models\Certificate;
use App\Models\CertificateAttestation;
use App\Models\CertificateAward;
use App\Models\CertificateEnrollment;
use App\Models\CertificateRequirement;
use App\Models\CertificationCandidate;
use App\Models\CertificationInstrument;
use App\Models\CertificationInstrumentSubmission;
use App\Models\Organization;
use App\Models\Report;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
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
        countedActivity($ada, $coachingType, $date, $units, $cancelled, $incomplete);
    }
    countedActivity($ada, $observationType, '2026-01-20', 1, false, false);
    countedActivity($ada, $trainingType, '2026-01-08', 3, false, false);
    countedActivity($bea, $coachingType, '2026-03-15', 4, false, false);
    countedActivity($bea, $coachingType, '2026-04-12', 2, false, false);

    $report = reportForAgreement($agreement, ['period_start' => '2026-01-01', 'period_end' => '2026-12-31'], annualDefaults: true);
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
    expect(matrixCell($data, 0, 'COACHING CERTIFICATION', 'Observed sessions', 0))->toBe([
        'not_enrolled' => false, 'prev' => 1, 'q1' => 1, 'q2' => 2, 'q3' => 1, 'q4' => 1, 'total' => 6, 'percent' => 100,
    ]);
    expect(matrixCell($data, 0, 'COACHING CERTIFICATION', 'Observed sessions', 1))->toBe([
        'not_enrolled' => false, 'prev' => 0, 'q1' => 0, 'q2' => 2, 'q3' => 0, 'q4' => 0, 'total' => 2, 'percent' => 100,
    ]);
    expect(matrixCell($data, 0, 'COACHING CERTIFICATION', 'Live observation', 0)['q1'])->toBe(1);
    expect(matrixCell($data, 0, 'COACHING CERTIFICATION', 'Live observation', 0)['percent'])->toBe(33);
    expect(matrixCell($data, 0, 'COACHING CERTIFICATION', 'Orientation', 0))->toMatchArray([
        'not_enrolled' => false, 'prev' => 1, 'total' => 1, 'percent' => 100,
    ]);
    expect(matrixCell($data, 0, 'COACHING CERTIFICATION', 'Ethics check', 0))->toMatchArray([
        'not_enrolled' => false, 'total' => 0, 'percent' => null,
    ]);
    expect(matrixCell($data, 0, 'COACHING CERTIFICATION', 'Ethics check', 1))->toMatchArray([
        'not_enrolled' => false, 'q4' => 1, 'total' => 1, 'percent' => 100,
    ]);
    expect(matrixCell($data, 0, 'TRAINING CERTIFICATION', 'Training hours', 0))->toMatchArray([
        'not_enrolled' => false, 'q1' => 3, 'total' => 3, 'percent' => 50,
    ]);
    expect(matrixCell($data, 1, 'COACHING CERTIFICATION', 'Observed sessions', 0)['not_enrolled'])->toBeTrue();
    expect($data['footnotes'][0])->toBe('Q1 - Jan. - March, Q2 - Apr. - Jun., Q3 - Jul. - Sep., Q4 - Oct. - Dec. 2026');

    $cutoff = $module->resolveData($defaults, ReportContext::fromReport(
        reportForAgreement($agreement, ['period_end' => '2026-06-30'], annualDefaults: true),
    ));

    expect(matrixCell($cutoff, 0, 'COACHING CERTIFICATION', 'Observed sessions', 0))->toMatchArray([
        'prev' => 1, 'q1' => 1, 'q2' => 2, 'q3' => 0, 'q4' => 0, 'total' => 4, 'percent' => 100,
    ]);
    expect(matrixCell($cutoff, 0, 'COACHING CERTIFICATION', 'Ethics check', 1))->toMatchArray([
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
    expect($data)->not->toHaveKey('pages');
    expect($data['candidate_bands'])->toHaveCount(2);
    expect(collect($data['candidate_bands'])->pluck('candidates')->map(fn (array $candidates): array => array_column($candidates, 'name'))->all())->toBe([
        ['Ada Coach', 'Bea Coach'],
        ['Cal Candidate'],
    ]);

    $html = view($module->printView(), ['block' => ['data' => $data], 'report' => $report])->render();
    $sections = 0;
    foreach ($data['candidate_bands'] as $band) {
        $sections += count($band['sections']);
    }
    $visible = preg_replace('/<template\b.*?<\/template>/s', '', $html);

    expect($html)->toContain('COACHING CERTIFICATION')
        ->toContain('Ada Coach')
        ->toContain('cert-unenrolled')
        ->toContain('Q1 - Jan. - March, Q2 - Apr. - Jun., Q3 - Jul. - Sep., Q4 - Oct. - Dec. 2026')
        ->toContain('denotes any requirements met prior to the current calendar year.')
        ->not->toContain('cert-band-break');
    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, 'data-page-continued'))->toBe(1);
    expect(substr_count($html, '<tbody>'))->toBe($sections);
    expect(substr_count($html, 'Q1 - Jan. - March'))->toBe(1);
    expect($visible)->not->toContain('(continued)');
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

    $passed = countedActivity($candidate, ActivityType::factory()->create(), '2026-02-10', 5, false, false);
    CertificationInstrumentSubmission::factory()->create([
        'activity_certification_candidate_id' => $passed->id,
        'certification_instrument_id' => $tool->id,
        'outcome' => CertificateTagOutcome::Passed,
    ]);
    $failed = countedActivity($candidate, ActivityType::factory()->create(), '2026-05-02', 1, false, false);
    CertificationInstrumentSubmission::factory()->create([
        'activity_certification_candidate_id' => $failed->id,
        'certification_instrument_id' => $tool->id,
        'outcome' => CertificateTagOutcome::NotPassed,
    ]);
    $sections = countedActivity($candidate, ActivityType::factory()->create(), '2026-08-03', 4, false, false);
    CertificationInstrumentSubmission::factory()->create([
        'activity_certification_candidate_id' => $sections->id,
        'certification_instrument_id' => $training->id,
        'outcome' => CertificateTagOutcome::Passed,
    ]);

    $context = ReportContext::fromReport(reportForAgreement($agreement, annualDefaults: true));
    $module = app(ReportModuleRegistry::class)->get('certification_progress');
    $data = $module->resolveData(['candidates_per_page' => 1] + $module->defaultConfig($context), $context);

    expect(matrixCell($data, 0, 'TOOL CERTIFICATION', 'Observation tool', 0))->toMatchArray([
        'q1' => 1, 'q2' => 0, 'total' => 1, 'percent' => 50,
    ]);
    expect(matrixCell($data, 0, 'TOOL CERTIFICATION', 'Training sections', 0))->toMatchArray([
        'q3' => 1, 'total' => 1, 'percent' => 100,
    ]);
});

it('renders each certification band once and keeps the continued heading in the template', function () {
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
    $report = reportForAgreement(Agreement::factory()->create(), annualDefaults: true);
    $html = view('reports.modules.print.certification-progress', [
        'block' => ['data' => [
            'heading' => 'Certification Progress',
            'candidate_bands' => [$band, $band],
            'footnotes' => [
                'Q1 - Jan. - March, Q2 - Apr. - Jun., Q3 - Jul. - Sep., Q4 - Oct. - Dec. 2026',
                '"Prev." denotes any requirements met prior to the current calendar year.',
            ],
        ]],
        'report' => $report,
    ])->render();
    $visible = preg_replace('/<template\b.*?<\/template>/s', '', $html);

    expect(substr_count($html, 'class="matrix cert-matrix"'))->toBe(2);
    expect(substr_count($html, '<tbody>'))->toBe(2);
    expect(substr_count($html, '<thead'))->toBe(2);
    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, 'data-page-continued'))->toBe(1);
    expect(substr_count($html, 'Observed sessions'))->toBe(2);
    expect(substr_count($html, 'Q1 - Jan. - March'))->toBe(1);
    expect($html)->toContain('Certification Progress (continued)')
        ->not->toContain('cert-band-break');
    expect($visible)->not->toContain('(continued)');
});

it('uses the current year when a certification report has no period end', function () {
    $this->travelTo('2024-03-01');
    $agreement = Agreement::factory()->create();
    $module = app(ReportModuleRegistry::class)->get('certification_progress');
    $report = Report::factory()->forAgreement($agreement)->create(['period_end' => null]);

    expect($module->defaultConfig(ReportContext::fromReport($report))['year'])->toBe(2024);
});

it('starts on the nearest year of the agreement when the report ends outside it', function (string $periodEnd, int $year) {
    $agreement = Agreement::factory()->create(['start_date' => '2025-01-01', 'end_date' => '2026-12-31']);
    $module = app(ReportModuleRegistry::class)->get('certification_progress');
    $report = Report::factory()->forAgreement($agreement)->create(['period_start' => null, 'period_end' => $periodEnd]);

    expect($module->defaultConfig(ReportContext::fromReport($report))['year'])->toBe($year);
})->with([
    'before' => ['2024-06-30', 2025],
    'after' => ['2027-06-30', 2026],
]);
