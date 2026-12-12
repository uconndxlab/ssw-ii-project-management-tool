<?php

use App\Models\Activity;
use App\Models\LoggingField;
use App\Models\SubActivity;

it('validates and stores a date logging field answer', function () {
    $f = certificationActivityFixture();
    $sub = SubActivity::factory()->for($f['type'])->create();
    $field = LoggingField::factory()->create(['field_type' => 'date']);
    $sub->subActivityLoggingFields()->attach($field, ['is_required' => true]);
    $payload = $f['payload'] + ['sub_activity_id' => $sub->id];

    $this->actingAs($f['actor'])
        ->post(route('activities.store'), $payload + ['sub_activity_logging_values' => [$field->id => '12/11/2026']])
        ->assertSessionHasErrors('sub_activity_logging_values.'.$field->id);

    $this->post(route('activities.store'), $payload + ['sub_activity_logging_values' => [$field->id => '2026-12-11']])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('activity_logging_field_answers', ['logging_field_id' => $field->id, 'value_text' => '2026-12-11']);
    $this->get(route('activities.edit', Activity::sole()))
        ->assertOk()
        ->assertSee('type="date"', false);
});
