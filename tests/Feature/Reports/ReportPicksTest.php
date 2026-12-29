<?php

use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementCertificationCandidate;
use App\Models\Certificate;
use App\Models\CertificateEnrollment;
use App\Models\CertificationCandidate;
use App\Models\LoggingField;
use App\Models\ReportRequest;
use App\Models\SubActivity;
use App\Models\User;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use Illuminate\Support\Facades\Storage;

/**
 * Puts a record named "Gone Pick" on the agreement for one kind of section.
 *
 * @return array{0: int, 1: Closure(): mixed} Its id, and what takes it away again.
 */
function removablePick(string $field, Agreement $agreement): array
{
    $activity = Activity::factory()->hasAttached($agreement)->create();

    switch ($field) {
        case 'selected_user_ids':
            $person = User::factory()->create(['name' => 'Gone Pick']);
            $agreement->users()->attach($person);

            return [$person->id, fn () => $agreement->users()->detach($person)];
        case 'activity_type_ids':
            $type = ActivityType::factory()->create(['name' => 'Gone Pick']);
            $logged = Activity::factory()->for($type)->hasAttached($agreement)->create();

            return [$type->id, fn () => $logged->delete()];
        case 'sub_activity_ids':
            $sub = SubActivity::factory()->create(['name' => 'Gone Pick', 'activity_type_id' => $activity->activity_type_id]);
            $activity->update(['sub_activity_id' => $sub->id]);

            return [$sub->id, function () use ($activity, $sub): void {
                $activity->update(['sub_activity_id' => null]);
                $sub->delete();
            }];
        case 'extra_logging_field_ids':
            $loggingField = LoggingField::factory()->create(['name' => 'Gone Pick']);
            $agreement->loggingFields()->attach($loggingField);

            return [$loggingField->id, fn () => $agreement->loggingFields()->detach($loggingField)];
        default:
            $candidate = CertificationCandidate::factory()->create(['name' => $field === 'candidate_ids' ? 'Gone Pick' : 'Ada']);
            $certificate = Certificate::factory()->create(['name' => $field === 'certificate_ids' ? 'Gone Pick' : 'Coaching']);
            $link = AgreementCertificationCandidate::factory()->create([
                'agreement_id' => $agreement->id,
                'certification_candidate_id' => $candidate->id,
            ]);
            $enrollment = CertificateEnrollment::factory()->create([
                'certification_candidate_id' => $candidate->id,
                'certificate_id' => $certificate->id,
            ]);

            return $field === 'candidate_ids'
                ? [$candidate->id, fn () => $link->delete()]
                : [$certificate->id, function () use ($enrollment, $certificate): void {
                    $enrollment->delete();
                    $certificate->delete();
                }];
    }
}

it('keeps a missing pick by name and refuses the export until it is removed', function (string $section, string $field, array $extra = []) {
    Storage::fake();
    $agreement = Agreement::factory()->create();
    [$id, $takeAway] = removablePick($field, $agreement);
    $report = reportForAgreement($agreement);
    $config = $extra + [$field => [$id]];
    $block = $report->blocks()->create(app(ReportModuleRegistry::class)->makeBlock($section, ReportContext::fromReport($report), $config));
    $update = route('agreements.report-builder.blocks.update', [$agreement, $report, $block]);
    $export = route('agreements.report-builder.export', [$agreement, $report]);
    $takeAway();

    // Saving something else in the section must not lose it.
    $saved = $this->actingAs(createSystemAdmin())
        ->putJson($update, ['version' => $block->refresh()->version, 'config' => $config + ['heading' => 'Something else']])
        ->assertOk();

    expect($block->refresh()->config[$field])->toContain($id)
        ->and($saved->json('editor_html'))->toContain('data-missing-picks', 'aria-label="Remove Gone Pick"')
        // The page still prints, so the problem is noted beside it instead of taking its place.
        ->and($saved->json('canvas_html'))->toContain('report-page-note is-stop', 'Gone Pick is no longer on this agreement')
        ->and($saved->json('canvas_html'))->not->toContain('report-missing-card')
        // One cause, one row: no second "nothing chosen" warning. Contact details has no activities here, which is its own.
        ->and(substr_count($saved->json('export_html'), 'data-check-section'))->toBe($section === 'contact_details' ? 2 : 1);
    $this->postJson($export)->assertJsonValidationErrors(['blocks' => 'Gone Pick is no longer on this agreement']);
    expect(ReportRequest::query()->count())->toBe(0);

    $removed = $this->putJson($update, ['version' => $block->version, 'config' => [$field => []] + $config])->assertOk();

    expect($block->refresh()->config[$field])->not->toContain($id)
        ->and($removed->json('canvas_html'))->not->toContain('report-page-note is-stop');
    $this->post($export)->assertDownload();
})->with([
    'person' => ['title_page', 'selected_user_ids', ['people_source' => 'custom']],
    'activity type' => ['contacts_by_provider', 'activity_type_ids'],
    'sub-activity' => ['custom_deliverable', 'sub_activity_ids'],
    'logging field' => ['contact_details', 'extra_logging_field_ids'],
    'certificate' => ['certification_progress', 'certificate_ids'],
    'candidate' => ['certification_progress', 'candidate_ids'],
]);

it('lists several missing picks in one note, even when a deleted one was saved without its name', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Workshop']);
    $block = reportForAgreement($agreement)->blocks()->create([
        'type' => 'contacts_by_provider',
        'config' => ['activity_type_ids' => [$type->id, 999999]],
    ]);

    $canvas = $this->actingAs(createSystemAdmin())
        ->postJson(route('agreements.report-builder.preview', [$agreement, $block->report]))
        ->assertOk()->json('canvas_html');

    expect($canvas)->toContain('2 activity types are no longer on this agreement', 'Workshop and Deleted activity type. Remove them from this section.');
});

it('never lets a request add a pick the agreement does not offer', function () {
    $agreement = Agreement::factory()->create();
    $outsider = User::factory()->create(['name' => 'Omar Outsider']);
    $report = reportForAgreement($agreement);
    $block = $report->blocks()->create(['type' => 'title_page', 'config' => ['people_source' => 'custom']]);

    $response = $this->actingAs(createSystemAdmin())
        ->putJson(route('agreements.report-builder.blocks.update', [$agreement, $report, $block]), [
            'version' => $block->refresh()->version,
            'config' => ['people_source' => 'custom', 'selected_user_ids' => [$outsider->id], 'pick_names' => ['selected_user_ids' => [$outsider->id => 'Forged']]],
        ])->assertOk();

    expect($block->refresh()->config['selected_user_ids'])->toBe([])
        ->and($response->json('canvas_html').$response->json('editor_html'))->not->toContain('Omar Outsider', 'Forged');
});
