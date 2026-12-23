<?php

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
use App\Models\CertificateEnrollment;
use App\Models\CertificationCandidate;
use App\Models\ContactFamily;
use App\Models\DeliverableContribution;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Report;
use App\Models\User;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;

/**
 * @param  array<string, mixed>  $overrides
 */
function reportForAgreement(Agreement $agreement, array $overrides = [], bool $annualDefaults = false): Report
{
    return Report::factory()->forAgreement($agreement)->create(array_replace([
        'period_start' => $annualDefaults ? '2026-01-01' : '2026-05-01',
        'period_end' => $annualDefaults ? '2026-12-31' : '2026-06-30',
        'title' => $annualDefaults ? 'Batch report' : 'Quarterly report',
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function reportContribution(Agreement $agreement, AgreementDeliverable $deliverable, Activity $activity, array $overrides = []): DeliverableContribution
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

    if ($overrides !== []) {
        $overrides += [
            'credited_units' => null,
            'credited_hours' => null,
            'credited_allotted_hours' => null,
            'credited_allotted_days' => null,
        ];
    }

    return DeliverableContribution::query()->create(array_replace([
        'agreement_activity_history_id' => $history->id,
        'agreement_deliverable_id' => $deliverable->id,
        'agreement_id' => $agreement->id,
        'activity_id' => $activity->id,
        'contribution_kind' => 'completion',
        'source_assignment_type' => 'contact',
        'counted_attribution_basis' => 'contact',
        'cancelled' => false,
        'not_yet_complete' => false,
    ], $overrides));
}

function countedActivity(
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
function reportActivity(Agreement $agreement, ActivityType $type, string $date, array $organizationIds, array $overrides = []): Activity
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

/**
 * @param  array<string, mixed>  $overrides
 */
function reportLoggingField(Agreement $agreement, string $name, string $slug, int $sort, array $overrides = []): LoggingField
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

function reportAnswer(Activity $activity, LoggingField $field, string $value): void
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
function matrixCell(array $data, int $band, string $heading, string $label, int $candidateIndex): array
{
    $section = collect($data['candidate_bands'][$band]['sections'])->firstWhere('heading', $heading);
    $row = collect(is_array($section) ? $section['rows'] : [])->firstWhere('label', $label);
    $cell = is_array($row) ? ($row['cells'][$candidateIndex] ?? null) : null;

    if (! is_array($cell)) {
        throw new RuntimeException("Missing matrix cell [{$heading} / {$label}].");
    }

    return $cell;
}

function publicationReport(bool $withContactsAndCertification = false): Report
{
    $agreement = Agreement::factory()->create([
        'name' => $withContactsAndCertification ? 'Batch Harbor Agreement' : 'Harbor Agreement',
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
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $program->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
        'target_quantity' => 4,
        'sort_order' => 1,
    ]);

    if ($withContactsAndCertification) {
        $organization = Organization::factory()->create(['name' => 'Harbor Clinic']);
        $agreement->organizations()->attach($organization->id, ['payor_source' => false, 'recipient' => false]);
        $activity = reportActivity($agreement, $type, '2026-05-04', [$organization->id], ['user_id' => $person->id]);
        reportContribution($agreement, $deliverable, $activity);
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
        $summary = reportLoggingField($agreement, 'Visit summary', 'visit-summary', 1);
        reportAnswer($activity, $summary, 'Harbor summary line');
    } else {
        $activity = Activity::factory()->for($type)->hasAttached($agreement)->create([
            'user_id' => $person->id,
            'engagement_date' => '2026-05-12',
            'completion_count' => 2,
        ]);
        reportContribution($agreement, $deliverable, $activity, ['credited_units' => 2]);
    }

    $report = reportForAgreement($agreement, ['title' => $agreement->name], annualDefaults: $withContactsAndCertification);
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
