<?php

use App\Models\Agreement;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

/** Pretends the session was last used this many minutes ago, then has the page look at the clock. */
function idleFor(AwaitableWebpage|PendingAwaitablePage $page, int $minutes): AwaitableWebpage|PendingAwaitablePage
{
    $page->script("localStorage.setItem('app-session-used', document.querySelector('[name=app-session]').dataset.user + ':' + (Date.now() - {$minutes} * 60000))");
    $page->script("document.dispatchEvent(new Event('visibilitychange'))");

    return $page;
}

/** Minutes since the session was last used, as the page knows it. */
const MINUTES_IDLE = 'Math.floor((Date.now() - Number(localStorage.getItem("app-session-used").split(":")[1])) / 60000)';

/** How often the page asked the server to extend the session. */
const SESSION_REQUESTS = 'performance.getEntriesByType("resource").filter((entry) => new URL(entry.name).pathname === "/session").length';

const SIGNED_OUT = 'You were signed out. Sign in to continue.';

it('warns before the session ends and stays signed in when I ask', function () {
    $this->actingAs(createSystemAdmin());

    $page = idleFor(visit(route('activities.create', absolute: false)), 116)
        ->assertSeeIn('[data-confirm-dialog]', 'Are you still there?')
        ->assertDontSeeIn('[data-confirm-dialog]', 'unsaved')
        ->assertSeeIn('[data-confirm-dialog] .app-confirm-actions button:last-child', 'Stay signed in')
        ->click('Stay signed in')
        ->assertMissing('[data-confirm-dialog]')
        ->assertScript(MINUTES_IDLE.' === 0');

    $page->assertPathIs('/activities/create')->assertNoJavaScriptErrors();
});

it('mentions unsaved changes, and signs me out when I ask', function () {
    $this->actingAs(createSystemAdmin());

    $page = visit(route('activities.create', absolute: false))->typeSlowly('#completion_count', '2');
    idleFor($page, 116)
        ->assertSeeIn('[data-confirm-dialog]', 'Your unsaved changes will be lost.')
        ->click('[data-confirm-accept]')
        ->assertPathIs('/login')
        ->assertDontSee(SIGNED_OUT);

    $this->assertGuest();
});

it('closes the warning when another tab was used', function () {
    $this->actingAs(createSystemAdmin());

    $page = idleFor(visit('/'), 116)->assertVisible('[data-confirm-dialog]');
    idleFor($page, 0)->assertMissing('[data-confirm-dialog]')->assertPathIs('/');
});

it('puts the warning in place of another open question', function () {
    $this->actingAs(createSystemAdmin());

    $page = visit(route('activities.create', absolute: false))
        ->typeSlowly('#completion_count', '2')
        ->click('.app-rail a[href$="/agreements"]')
        ->assertSeeIn('[data-confirm-dialog]', 'Leave without saving?');
    idleFor($page, 116)
        ->assertSeeIn('[data-confirm-dialog]', 'Are you still there?')
        ->assertPathIs('/activities/create');
});

it('keeps the session alive while I type', function () {
    $this->actingAs(createSystemAdmin());

    $page = idleFor(visit(route('activities.create', absolute: false)), 30);
    $page->assertScript(MINUTES_IDLE.' === 30')
        ->assertScript(SESSION_REQUESTS.' === 0')
        ->typeSlowly('#completion_count', '2')
        ->assertScript(SESSION_REQUESTS.' === 1')
        ->assertScript(MINUTES_IDLE.' === 0')
        ->assertMissing('[data-confirm-dialog]');
});

it('does not keep an unused session alive when the browser storage is full', function () {
    $this->actingAs(createSystemAdmin());

    $page = visit('/')->assertScript(SESSION_REQUESTS.' === 0');
    $page->script(<<<'JS'
        () => {
            localStorage.removeItem('app-session-used');
            Storage.prototype.setItem = () => { throw new Error('Full'); };
            document.dispatchEvent(new Event('visibilitychange'));
        }
        JS);
    $page->assertScript(SESSION_REQUESTS.' === 1');
    // Long enough for the answer, after which the page knows the session was just used.
    $page->wait(1);
    $page->script("document.dispatchEvent(new Event('visibilitychange'))");
    $page->wait(1)->assertScript(SESSION_REQUESTS.' === 1');
});

it('goes to login once the session has ended, and back to the page after signing in', function () {
    $user = createSystemAdmin();
    $path = route('agreements.edit', Agreement::factory()->create(), absolute: false);
    $this->actingAs($user);

    $page = visit($path)->typeSlowly('#name', 'x');
    auth()->logout();
    idleFor($page, 121)->assertPathIs('/login')->assertSee(SIGNED_OUT);

    signInAgain($page, $user)->assertPathIs($path);
});

it('loads the login page instead of putting it inside a table', function () {
    Agreement::factory()->create();
    $this->actingAs(createSystemAdmin());

    $page = visit(route('agreements.index', absolute: false))->assertPresent('#agreements-table');
    auth()->logout();
    $page->typeSlowly('input[aria-label="Search agreements"]', 'abc')
        ->assertPathIs('/login')
        ->assertSee(SIGNED_OUT)
        ->assertNotPresent('.app-rail');
});

it('carries on when I signed in again elsewhere, with the new form token', function () {
    $user = createSystemAdmin();
    $this->actingAs($user);

    $page = visit(route('activities.create', absolute: false))->fill('#completion_count', '2');
    $page->script('document.querySelectorAll("[name=_token]").forEach((input) => { input.value = "old"; })');
    $page->script('document.querySelector("[name=csrf-token]").content = "old"');
    idleFor($page, 121)
        ->assertScript('document.querySelector("[name=csrf-token]").content !== "old"')
        ->assertScript('[...document.querySelectorAll("[name=_token]")].every((input) => input.value === document.querySelector("[name=csrf-token]").content)')
        ->assertScript(MINUTES_IDLE.' === 0')
        ->assertValue('#completion_count', '2');
});

it('goes to Home when someone else signed in elsewhere', function () {
    $signedInAs = 'document.querySelector("[name=app-session]").dataset.user';
    $this->actingAs($me = createSystemAdmin());
    $page = visit(route('agreements.index', ['search' => 'my search'], absolute: false))->assertScript($signedInAs, (string) $me->id);

    // Their tab used the session just now.
    $this->actingAs($other = createSystemAdmin());
    $page->script("localStorage.setItem('app-session-used', '{$other->id}:' + Date.now())");
    $page->script("document.dispatchEvent(new Event('visibilitychange'))");
    $page->assertPathIs('/')->assertScript($signedInAs, (string) $other->id);
});

it('cannot be used while it checks whether someone else signed in', function () {
    $this->actingAs(createSystemAdmin());

    $page = visit('/')->assertScript('document.body.inert === false');
    $page->script(<<<'JS'
        () => {
            const fetch = window.fetch;
            window.fetch = (...request) => new Promise((resolve) => { window.answer = () => resolve(fetch(...request)); });
            localStorage.setItem('app-session-used', '0:' + Date.now());
            document.dispatchEvent(new Event('visibilitychange'));
        }
        JS);
    $page->assertScript('document.body.inert === true');
    $page->script('window.answer()');
    $page->assertScript('document.body.inert === false');
});

it('loads the page again on Back after filtering a table, and still warns', function () {
    Agreement::factory()->create(['name' => 'Kept agreement']);
    $this->actingAs(createSystemAdmin());

    $page = visit(route('agreements.index', absolute: false))
        ->assertSeeIn('#agreements-table', 'Kept agreement')
        ->typeSlowly('input[aria-label="Search agreements"]', 'zzz')
        ->assertDontSeeIn('#agreements-table', 'Kept agreement')
        ->assertScript('localStorage.getItem("htmx-history-cache") === null');
    $page->script('window.beforeBack = true; history.back()');
    $page->assertScript('window.beforeBack === undefined')
        ->assertSeeIn('#agreements-table', 'Kept agreement');

    idleFor($page, 116)->assertSeeIn('[data-confirm-dialog]', 'Are you still there?');
});

it('goes back to its page when I sign in from another tab, and to Home when someone else does', function (bool $samePerson) {
    $me = createSystemAdmin();
    $path = route('agreements.edit', Agreement::factory()->create(), absolute: false);

    $page = signInAgain(visit($path)->assertPathIs('/login'), $me)->assertPathIs($path);
    auth()->logout();
    $page->navigate($path)->assertPathIs('/login');

    $this->actingAs($user = $samePerson ? $me : createSystemAdmin());
    // The browser sends this event when another tab writes to the storage.
    $page->script("window.dispatchEvent(new StorageEvent('storage', { key: 'app-session-used', newValue: '{$user->id}:' + Date.now() }))");

    $page->assertPathIs($samePerson ? $path : '/');
})->with(['me' => true, 'someone else' => false]);

it('says nothing on a first visit to the login page', function () {
    visit('/login')->assertDontSee(SIGNED_OUT)->assertVisible('#email');
});
