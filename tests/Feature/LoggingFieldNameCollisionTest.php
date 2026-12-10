<?php

use App\Models\LoggingField;

test('a name that only differs by case or punctuation is rejected instead of crashing', function (string $name) {
    LoggingField::factory()->create(['name' => 'Reason for delay', 'slug' => null]);

    $this->actingAs(createSystemAdmin())
        ->post(route('logging-fields.store'), ['name' => $name, 'field_type' => 'text', 'program_scope_mode' => 'all'])
        ->assertSessionHasErrors(['name' => 'This name is too close to the existing logging field “Reason for delay”. Use a different name.']);

    expect(LoggingField::count())->toBe(1);
})->with(['Reason for delay:', 'reason for delay']);

test('renaming onto another field slug is rejected, renaming a field to its own slug is allowed', function () {
    LoggingField::factory()->create(['name' => 'Reason for delay', 'slug' => null]);
    $field = LoggingField::factory()->create(['name' => 'Delay notes', 'slug' => null]);
    $admin = createSystemAdmin();
    $payload = fn (string $name) => ['name' => $name, 'field_type' => 'text', 'program_scope_mode' => 'all', 'is_active' => true];

    $this->actingAs($admin)->put(route('logging-fields.update', $field), $payload('Reason for delay:'))
        ->assertSessionHasErrors('name');
    expect($field->fresh()->name)->toBe('Delay notes');

    $this->put(route('logging-fields.update', $field), $payload('Delay Notes:'))->assertSessionHasNoErrors();
    expect($field->fresh()->name)->toBe('Delay Notes:');
});
