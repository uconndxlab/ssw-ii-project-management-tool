<?php

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\Certificate;
use App\Models\DeliverableContribution;
use App\Models\Program;
use App\Models\Report;
use App\Models\ReportBlock;
use App\Models\User;
use App\Support\Reports\ReportPdfRenderer;
use Database\Seeders\ReportBuilderDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('preserves existing work and reuses the two demo drafts and their immutable export', function () {
    $disk = Storage::fake();
    config(['reports.pdf_driver' => 'mpdf']);
    $actor = User::factory()->systemAdmin()->create(['email' => 'admin@example.com']);
    $existing = Agreement::factory()->create();
    $activity = Activity::factory()->for($actor)->hasAttached($existing)->create();
    $program = Program::factory()->create(['name' => 'NWIC']);
    $certificate = Certificate::factory()->forProgram($program)->create(['name' => 'Coaching Certification']);
    $originalUser = $actor->fresh()->getRawOriginal();
    $originalCertificate = $certificate->fresh()->getRawOriginal();

    $this->seed(ReportBuilderDemoSeeder::class);
    $agreement = Agreement::where('name', 'West Virginia Wraparound & FOCUS — Report Demo')->sole();
    $full = $agreement->reports()->where('title', 'West Virginia Wraparound & FOCUS — 2026 Sample Report')->sole();
    $blank = $agreement->reports()->where('title', 'West Virginia Report — Blank Draft')->sole();
    $export = $agreement->reportRequests()->sole();
    expect($agreement->principalInvestigators()->sole()->is($actor))->toBeTrue();
    expect($agreement->programs()->get()->modelKeys())->toContain($program->id);
    expect($agreement->activities()->count())->toBe(36);
    expect($agreement->activities()->whereYear('engagement_date', 2025)->count())->toBe(4);
    expect($agreement->reports()->count())->toBe(2);
    expect($blank->blocks)->toBeEmpty();
    expect($export->report_id)->toBe($full->id);
    expect($export->snapshot_json['blocks'])->toEqual(
        $full->blocks->map(fn (ReportBlock $block): array => $block->only('id', 'type', 'config'))->all()
    );
    $disk->assertExists($export->file_path);
    $originalPdf = $disk->get($export->file_path);
    expect($originalPdf)->toStartWith('%PDF');

    $counts = fn (): array => collect([
        'agreements', 'users', 'programs', 'projects', 'states', 'organizations', 'contact_families',
        'activity_types', 'sub_activities', 'logging_fields', 'agreement_deliverables', 'deliverable_user',
        'activities', 'activity_agreement', 'activity_participant_times', 'activity_logging_field_answers',
        'agreement_activity_histories', 'deliverable_contributions', 'user_certification_duties',
        'certification_candidates', 'agreement_certification_candidates', 'certificates', 'certification_instruments',
        'certificate_requirements', 'certification_roles', 'certificate_enrollments', 'activity_certification_candidates',
        'certification_instrument_submissions', 'certificate_attestations', 'reports', 'report_blocks', 'report_requests',
    ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();

    // A scratchpad can already contain a client's work when the seeder runs again.
    $saved = $blank->blocks()->create($full->blocks[0]->only('type', 'config'));
    $before = $counts();
    $this->seed(ReportBuilderDemoSeeder::class);

    expect($counts())->toBe($before);
    expect($blank->fresh()->blocks->sole()->only('id', 'type', 'config'))->toBe($saved->only('id', 'type', 'config'));
    expect($export->fresh()->snapshot_json)->toBe($export->snapshot_json);
    expect($disk->allFiles())->toBe([$export->file_path]);
    expect($disk->get($export->file_path))->toBe($originalPdf);
    expect($existing->activities()->sole()->is($activity))->toBeTrue();
    expect($certificate->fresh()->getRawOriginal())->toBe($originalCertificate);
    expect($certificate->requirements()->count())->toBe(0);
    expect($actor->fresh()->getRawOriginal())->toBe($originalUser);
});

it('renders every module from real demo evidence into a portrait PDF', function () {
    Storage::fake();
    config(['reports.pdf_driver' => 'mpdf']);
    $this->seed(ReportBuilderDemoSeeder::class);

    $report = Report::where('title', 'West Virginia Wraparound & FOCUS — 2026 Sample Report')->sole();
    $renderer = app(ReportPdfRenderer::class);
    $blocks = collect($renderer->resolveBlocks($report));
    expect($blocks->pluck('type')->all())->toBe([
        'title_page', 'deliverable', 'deliverable', 'deliverable', 'custom_deliverable',
        'certification_progress', 'contacts_by_provider', 'strengths', 'action_items', 'contact_list', 'contact_details',
    ]);
    $data = $blocks->pluck('data', 'type');
    expect($data['title_page']['people'])->toBe(['Dr. Elena Vance', 'Marcus Holloway', 'Priya Nair']);
    expect($data['title_page']['resolved_source_note'])->toBeNull();

    foreach ($blocks->where('type', 'deliverable')->values() as $index => $block) {
        $progress = $block['data'];
        expect(collect($progress['monthly_totals'])->filter()->count())->toBeGreaterThan(1);
        expect($progress['target'])->toEqual([18, 24, 40][$index]);
        expect($progress['unit_label'])->toBe(['Days', 'Completions', 'Hours'][$index]);
        expect(DeliverableContribution::where('agreement_deliverable_id', $progress['deliverable']['id'])
            ->sum(['credited_allotted_days', 'credited_units', 'credited_hours'][$index]))->toBeGreaterThan(0);
    }

    $bands = $data['certification_progress']['candidate_bands'];
    expect($bands)->toHaveCount(2);
    foreach ($bands as $band) {
        expect($band['candidates'])->toHaveCount(2);
        $sections = collect($band['sections'])->keyBy('heading');
        $coaching = collect($sections['COACHING CERTIFICATION (REPORT DEMO)']['rows'])->keyBy('label');
        expect($coaching)->toHaveCount(6);
        foreach (['prev', 'q1', 'q2', 'q3', 'q4', 'total', 'percent'] as $column) {
            expect(array_sum(array_column($coaching['Monthly Coaching']['cells'], $column)))->toBeGreaterThan(0);
        }
        foreach (['SAS (9/12; 75%)', 'COMET (Doc Review)', 'CREST', 'InnovatePractice Registration'] as $label) {
            expect(array_sum(array_column($coaching[$label]['cells'], 'total')))->toBeGreaterThan(0);
        }
        $training = $sections['TRAINING CERTIFICATION (REPORT DEMO)']['rows'];
        expect($training)->toHaveCount(3);
        foreach ($band['candidates'] as $index => $candidate) {
            $enrolled = in_array($candidate['name'], ['Taylor Morgan', 'Avery Chen'], true);
            foreach ($training as $row) {
                expect($row['cells'][$index]['not_enrolled'])->toBe(! $enrolled);
                if ($enrolled) {
                    expect($row['cells'][$index]['total'])->toBeGreaterThan(0);
                }
            }
        }
    }

    $providers = $data['contacts_by_provider'];
    expect($providers['rows'])->toHaveCount(5);
    expect($providers['cancelled_total'])->toBe(3);
    expect($providers['cancelled_column_label'])->toBe('Cancelled by WV');
    expect($providers['show_end_date_column'])->toBeTrue();
    expect(collect($providers['rows'])->firstWhere('name', 'Shenandoah Community Partners')['end_date'])->toBe('Aug 15, 2026');
    $strengths = $data['strengths']['groups'];
    $actions = $data['action_items']['groups'];
    expect(array_column($strengths, 'label'))->toBe(['System', 'NWIC', 'FOCUS']);
    expect(array_column($actions, 'label'))->toBe(['System', 'NWIC', 'FOCUS']);
    foreach ($strengths as $group) {
        expect($group['items'])->not->toBeEmpty();
    }
    foreach ($actions as $group) {
        expect($group['items'])->not->toBeEmpty();
    }

    expect($data['contact_list']['show_model'])->toBeTrue();
    expect(array_column($data['contact_list']['rows'], 'model'))->toContain('NWIC', 'FOCUS', 'FOCUS, NWIC');
    $entries = collect($data['contact_details']['entries']);
    expect($entries)->toHaveCount(27);
    $opening = $entries->firstWhere('date', 'Jan 8, 2026');
    expect($opening['attendees'])->toContain('Dr. Elena Vance', 'Robin Ellis');
    expect($opening['summary'])->toContain('Family partners demonstrated a first team meeting.');
    expect(array_column($opening['extra_fields'], 'value', 'label'))->toEqual([
        'Level of Support' => 'Targeted', 'Key Follow-Up Topics' => 'Fidelity Review, Workforce Onboarding',
    ]);

    $binary = $renderer->renderPdfBinary($report);
    expect($binary)->toStartWith('%PDF')
        ->toContain('/MediaBox [0 0 612.000 792.000]')
        ->not->toContain('/MediaBox [0 0 792.000 612.000]');
    expect(preg_match_all('~/Type\s*/Page\b~', $binary))->toBeGreaterThanOrEqual(9);

    $report->settings_json = ['exclude_cancelled' => false, 'exclude_internal_only' => false, 'exclude_not_yet_complete' => false];
    $contactBlock = $report->blocks->firstWhere('type', 'contact_list');
    expect($renderer->resolveBlock($report, $contactBlock)['data']['rows'])->toHaveCount(32);
});
