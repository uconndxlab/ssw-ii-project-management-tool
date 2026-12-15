<?php

use App\Models\Agreement;
use App\Models\Organization;
use App\Models\Program;
use App\Models\State;

it('sorts index tables alphabetically regardless of capitalization', function (string $direction, array $expected) {
    Agreement::factory()->create(['name' => 'zeta agreement']);
    Agreement::factory()->create(['name' => 'Beta agreement']);
    Agreement::factory()->create(['name' => 'alpha agreement']);

    $this->actingAs(createSystemAdmin())
        ->get(route('agreements.index', ['sort' => 'name', 'direction' => $direction]))
        ->assertOk()
        ->assertSeeInOrder($expected);
})->with([
    'ascending' => ['asc', ['alpha agreement', 'Beta agreement', 'zeta agreement']],
    'descending' => ['desc', ['zeta agreement', 'Beta agreement', 'alpha agreement']],
]);

it('sorts by a related name regardless of capitalization', function () {
    [$project, $program] = createProjectWithProgram();
    $program->update(['name' => 'beta program']);
    $capitalProgram = Program::factory()->create(['name' => 'Zeta Program']);
    $lowerOrganization = Organization::factory()->create(['name' => 'lower org']);
    $lowerOrganization->programs()->attach($program);
    $capitalOrganization = Organization::factory()->create(['name' => 'Capital org']);
    $capitalOrganization->programs()->attach($capitalProgram);

    $this->actingAs(createSystemAdmin())
        ->get(route('organizations.index', ['sort' => 'programs', 'direction' => 'asc']))
        ->assertOk()
        ->assertSeeInOrder(['lower org', 'Capital org']);
});

it('sorts in-page lists regardless of capitalization', function () {
    $organization = Organization::factory()->create();
    $organization->states()->attach([
        State::factory()->create(['name' => 'zeta state'])->id,
        State::factory()->create(['name' => 'Beta state'])->id,
        State::factory()->create(['name' => 'alpha state'])->id,
    ]);

    $this->actingAs(createSystemAdmin())
        ->get(route('organizations.show', $organization))
        ->assertOk()
        ->assertSeeInOrder(['alpha state', 'Beta state', 'zeta state']);
});
