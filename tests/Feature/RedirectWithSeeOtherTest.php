<?php

use App\Models\State;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\TokenMismatchException;

test('deleting a record answers 303', function () {
    $state = State::factory()->create();

    $this->actingAs(createSystemAdmin())
        ->delete(route('states.destroy', $state))
        ->assertStatus(303)
        ->assertRedirect(route('states.index'));

    $this->assertModelMissing($state);
});

test('updating a record answers 303', function (string $method) {
    $state = State::factory()->create();

    $this->actingAs(createSystemAdmin())
        ->call($method, route('states.update', $state), ['name' => 'Renamed'])
        ->assertStatus(303);

    expect($state->refresh()->name)->toBe('Renamed');
})->with(['PUT', 'PATCH']);

test('an update that fails validation answers 303', function () {
    $state = State::factory()->create();

    $this->actingAs(createSystemAdmin())
        ->from(route('states.edit', $state))
        ->put(route('states.update', $state), ['name' => ''])
        ->assertStatus(303)
        ->assertRedirect(route('states.edit', $state))
        ->assertSessionHasErrors('name');
});

test('a delete that the exception handler redirects before it reaches the app answers 303', function () {
    $state = State::factory()->create();
    $this->mock(PreventRequestForgery::class)->shouldReceive('handle')->andThrow(new TokenMismatchException);
    app(ExceptionHandler::class)->respondUsing(fn () => redirect('/login'));

    $this->delete(route('states.destroy', $state))
        ->assertStatus(303)
        ->assertRedirect('/login');

    $this->assertModelExists($state);
});

test('creating a record still answers 302', function () {
    $this->actingAs(createSystemAdmin())
        ->post(route('states.store'), ['name' => 'New state'])
        ->assertFound();

    $this->assertDatabaseHas('states', ['name' => 'New state']);
});
