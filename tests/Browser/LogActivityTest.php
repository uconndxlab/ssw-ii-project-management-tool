<?php

use Amp\DeferredFuture;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Route;

it('shows unsaved changes after an edit', function () {
    $this->actingAs(createSystemAdmin());

    visit(route('activities.create', absolute: false))
        ->assertSeeNothingIn('[data-header-main] [data-form-status]')
        ->typeSlowly('#completion_count', '2')
        ->assertSeeIn('[data-header-main] [data-form-status]', 'Unsaved changes');
});

it('does not show unsaved changes when the type list loads after a click, only after an edit', function () {
    $this->actingAs(createSystemAdmin());
    $typeListMayLoad = new DeferredFuture;
    Route::matched(function (RouteMatched $event) use ($typeListMayLoad) {
        if ($event->route->named('activity-types.by-family')) {
            $typeListMayLoad->getFuture()->await();
        }
    });

    $page = visit(route('activities.create', absolute: false))->click('#engagement_date');
    // Added after the form's own listener, so it runs once the form has handled the type list.
    $page->script(<<<'JS'
        document.getElementById('contact_family_id').addEventListener('htmx:afterRequest', (event) => {
            event.target.dataset.typeListHandled = 'true';
        });
        JS);
    $typeListMayLoad->complete();

    $page->assertDataAttribute('#contact_family_id', 'type-list-handled', 'true')
        ->assertSeeNothingIn('[data-header-main] [data-form-status]')
        ->typeSlowly('#completion_count', '2')
        ->assertSeeIn('[data-header-main] [data-form-status]', 'Unsaved changes');
});
