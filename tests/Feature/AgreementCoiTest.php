<?php

use App\Models\Agreement;

it('saves COI approval only when COI is required', function (array $input, bool $required, bool $approved) {
    [$project, $program] = createProjectWithProgram();
    $agreement = Agreement::factory()->create(['coi_required' => true, 'coi_approved' => true]);

    $this->actingAs(createSystemAdmin())
        ->put(route('agreements.update', $agreement), agreementStorePayload($project, $program, $input))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($agreement->fresh())
        ->coi_required->toBe($required)
        ->coi_approved->toBe($approved);
})->with([
    'required and approved' => [['coi_required' => 1, 'coi_approved' => 1], true, true],
    'required, pending' => [['coi_required' => 1, 'coi_approved' => 0], true, false],
    'not required clears approval' => [['coi_required' => 0, 'coi_approved' => 1], false, false],
]);

it('shows the COI status on the agreement page', function (array $attributes, string $status) {
    $agreement = Agreement::factory()->create($attributes);

    $this->actingAs(createSystemAdmin())
        ->get(route('agreements.show', $agreement))
        ->assertOk()
        ->assertSeeText($status);
})->with([
    [['coi_required' => false], 'Not required'],
    [['coi_required' => true, 'coi_approved' => false], 'Not yet approved'],
    [['coi_required' => true, 'coi_approved' => true], 'Approved'],
]);

it('copies the COI status when duplicating an agreement', function () {
    $agreement = Agreement::factory()->create(['coi_required' => true, 'coi_approved' => true]);

    $this->actingAs(createSystemAdmin())
        ->post(route('agreements.duplicate', $agreement))
        ->assertRedirect();

    expect(Agreement::query()->whereKeyNot($agreement->id)->sole())
        ->coi_required->toBeTrue()
        ->coi_approved->toBeTrue();
});
