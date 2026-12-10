<?php

use App\Enums\ActivityAction;
use App\Models\ActivityActionLog;
use App\Models\ActivityCertificationCandidate;
use App\Models\Agreement;
use App\Models\AgreementCertificationCandidate;
use App\Models\CertificateAttestation;
use App\Models\CertificateAward;
use App\Models\CertificateEnrollment;
use App\Models\CertificationCandidate;
use App\Models\CertificationInstrumentSubmission;
use App\Models\Program;

/** @return array{agreement: Agreement, program: Program, candidate: CertificationCandidate, tag: ActivityCertificationCandidate, enrollment: CertificateEnrollment} */
function candidateWithHistory(): array
{
    [, $program] = createProjectWithProgram();
    $agreement = Agreement::factory()->create();
    $agreement->programs()->attach($program);
    $candidate = CertificationCandidate::factory()->create(['name' => 'Rex the Dog']);
    AgreementCertificationCandidate::factory()->create(['agreement_id' => $agreement->id, 'certification_candidate_id' => $candidate->id]);
    $tag = ActivityCertificationCandidate::factory()->create(['certification_candidate_id' => $candidate->id]);
    CertificationInstrumentSubmission::factory()->count(2)->create(['activity_certification_candidate_id' => $tag->id]);
    $enrollment = CertificateEnrollment::factory()->create(['certification_candidate_id' => $candidate->id]);
    CertificateAward::factory()->create(['certificate_enrollment_id' => $enrollment->id]);
    CertificateAttestation::factory()->create(['certificate_enrollment_id' => $enrollment->id]);

    return compact('agreement', 'program', 'candidate', 'tag', 'enrollment');
}

test('a system admin sees what will go, then deletes the candidate and everything linked to it', function () {
    $f = candidateWithHistory();
    $admin = createSystemAdmin();
    $otherTag = ActivityCertificationCandidate::factory()->create(['activity_id' => $f['tag']->activity_id]);

    $this->actingAs($admin)->getJson(route('certification-candidates.delete-impact', $f['candidate']))
        ->assertOk()->assertExactJson(['details' => [
            'Removed from 1 agreement',
            'Untagged from 1 activity (the activities stay)',
            '2 tool or training submissions deleted',
            '1 certificate assignment deleted',
            '1 certificate award deleted',
            '1 coach confirmation deleted',
        ]]);
    $this->getJson(route('certification-candidates.delete-impact', CertificationCandidate::factory()->create()))
        ->assertExactJson(['details' => ['Nothing else is linked to this candidate.']]);

    $this->delete(route('certification-candidates.destroy', $f['candidate']), ['confirmation' => 'rex the dog'])
        ->assertRedirect()->assertSessionHas('error');
    $this->assertModelExists($f['candidate']);

    $this->delete(route('certification-candidates.destroy', $f['candidate']), ['confirmation' => ' Rex the Dog '])
        ->assertRedirect(route('certification-candidates.index'))->assertSessionHas('success');

    $this->assertModelMissing($f['candidate']);
    expect(AgreementCertificationCandidate::where('certification_candidate_id', $f['candidate']->id)->exists())->toBeFalse()
        ->and(CertificationInstrumentSubmission::where('activity_certification_candidate_id', $f['tag']->id)->exists())->toBeFalse()
        ->and(CertificateAward::where('certificate_enrollment_id', $f['enrollment']->id)->exists())->toBeFalse()
        ->and(CertificateAttestation::where('certificate_enrollment_id', $f['enrollment']->id)->exists())->toBeFalse();
    $this->assertModelMissing($f['tag']);
    $this->assertModelMissing($f['enrollment']);
    $this->assertModelExists($f['tag']->activity);
    $this->assertModelExists($otherTag);

    $log = ActivityActionLog::where('activity_id', $f['tag']->activity_id)->sole();
    expect($log->action)->toBe(ActivityAction::Update)
        ->and($log->user_id)->toBe($admin->id)
        ->and($log->note)->toBe('Candidate removed: Rex the Dog (candidate deleted)');
});

test('only system admins can delete a candidate, even when others can edit them', function () {
    $f = candidateWithHistory();
    $programAdmin = createProgramAdmin($f['program']);

    $this->actingAs($programAdmin)->get(route('certification-candidates.edit', $f['candidate']))
        ->assertOk()->assertDontSee('Delete candidate');
    $this->get(route('certification-candidates.index'))->assertOk()->assertDontSee('Delete candidate');
    $this->getJson(route('certification-candidates.delete-impact', $f['candidate']))->assertForbidden();
    $this->delete(route('certification-candidates.destroy', $f['candidate']), ['confirmation' => 'Rex the Dog'])->assertForbidden();
    $this->assertModelExists($f['candidate']);

    $this->actingAs(createSystemAdmin())->get(route('certification-candidates.edit', $f['candidate']))
        ->assertOk()->assertSee('Delete candidate')->assertSee('data-confirm-type="Rex the Dog"', false);
    $this->get(route('certification-candidates.index'))->assertOk()->assertSee('Delete candidate');
});
