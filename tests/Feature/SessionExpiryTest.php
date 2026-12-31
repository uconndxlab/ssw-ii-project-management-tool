<?php

use App\Models\Agreement;
use App\Models\AgreementAttachment;
use App\Models\User;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

/** Laravel skips the token check in tests, so the expired form is played here. */
function expireToken(): void
{
    Route::matched(fn () => throw new TokenMismatchException('CSRF token mismatch.'));
}

test('signing in returns to the page that asked for it', function () {
    $user = User::factory()->systemAdmin()->create(['password' => Hash::make('password')]);
    $url = route('agreements.show', [Agreement::factory()->create(), 'tab' => 'reports']);

    $this->get($url)->assertRedirect(route('login'));

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect($url);
});

test('only the person who signed in last on this browser returns to the page, anyone else starts on Home', function () {
    [$me, $other] = User::factory()->systemAdmin()->count(2)->create(['password' => Hash::make('password')]);
    $url = route('agreements.index', ['search' => 'my search']);
    $signIn = fn (User $user) => $this->post('/login', ['email' => $user->email, 'password' => 'password'])
        ->assertCookie('last_user', (string) $user->id);

    $signIn($me);
    auth()->logout();
    $this->withCookie('last_user', (string) $me->id)->get($url)->assertRedirect(route('login'));
    $signIn($me)->assertRedirect($url);

    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
    $signIn($other)->assertRedirect('/')->assertSessionMissing('url.intended');
});

test('signing in after logging out starts on Home', function () {
    $user = User::factory()->create(['password' => Hash::make('password')]);

    $this->actingAs($user)->post(route('logout'))->assertRedirect('/login');
    $this->get(route('login'))->assertDontSee('data-signed-out', false);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
});

test('filtering a table while signed out sends the whole page to login, not just the table', function () {
    $page = route('agreements.index', ['search' => 'abc']);

    // The table's own request only gets told to reload the page. A redirect would put the login form inside the table.
    $this->withHeader('HX-Request', 'true')->get($page)
        ->assertUnauthorized()
        ->assertHeader('HX-Refresh', 'true')
        ->assertDontSee('password');

    // The reload goes to login, and signing in returns to the page.
    $this->flushHeaders()->get($page)
        ->assertRedirect(route('login'))
        ->assertSessionHas('url.intended', $page);
});

test('the session check answers who is signed in, and refuses when nobody is', function () {
    $this->getJson(route('session'))->assertUnauthorized();

    $user = User::factory()->create();
    $this->actingAs($user)->getJson(route('session'))
        ->assertOk()
        ->assertExactJson(['user' => $user->id, 'token' => csrf_token()]);
});

test('a form sent after the session ended goes to login and then back to the form', function () {
    $user = User::factory()->create(['password' => Hash::make('password')]);
    $form = route('profile.edit');

    $matched = false;
    Route::matched(function () use (&$matched) {
        if (! $matched) {
            $matched = true;
            throw new TokenMismatchException('CSRF token mismatch.');
        }
    });
    $this->from($form)->put(route('profile.password.update'))->assertRedirect(route('login'));

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect($form);
});

test('a form with an old token keeps what was typed, except passwords', function () {
    expireToken();

    $this->actingAs(User::factory()->create())
        ->from(route('profile.edit'))
        ->put(route('profile.password.update'), ['name' => 'Typed', 'current_password' => 'secret', 'password' => 'secret', 'password_confirmation' => 'secret'])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('error', 'This page was open too long, so nothing was saved. Check it and try again.');

    expect(session()->getOldInput())->toBe(['name' => 'Typed']);
});

test('a login page left open too long asks to try again', function () {
    expireToken();

    $this->from(route('login'))->post('/login', ['email' => 'person@example.com', 'password' => 'secret'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'This page was open too long, so nothing was saved. Check it and try again.'])
        ->assertSessionMissing('url.intended');

    expect(session()->getOldInput())->toBe(['email' => 'person@example.com']);
});

test('an expired form sent from another site never leads back to that site', function (bool $signedIn, string $site) {
    expireToken();
    if ($signedIn) {
        $this->actingAs(User::factory()->create());
    }

    $response = $this->from($site.'/profile')->put(route('profile.password.update'));

    if ($signedIn) {
        $response->assertRedirect(route('dashboard'));
    } else {
        $response->assertRedirect(route('login'))->assertSessionHas('url.intended', route('dashboard'));
    }
})->with(['signed in' => true, 'signed out' => false])->with([
    'another site' => 'https://evil.example',
    'another service on the same server' => fn () => 'http://'.parse_url(config('app.url'), PHP_URL_HOST).':8443',
]);

test('signing in after a refused download returns to the page with the link', function () {
    $user = User::factory()->systemAdmin()->create(['password' => Hash::make('password')]);
    $attachment = AgreementAttachment::factory()->create();
    $page = route('agreements.show', $attachment->agreement);

    $this->from($page)->get(route('agreements.attachments.download', [$attachment->agreement, $attachment]))->assertRedirect(route('login'));

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect($page);
});

test('background requests from a deactivated account do not receive the login page', function () {
    $user = User::factory()->create(['active' => false]);

    $this->actingAs($user)->getJson(route('session'))->assertUnauthorized();
    $this->actingAs($user)->withHeader('HX-Request', 'true')->get(route('agreements.index'))
        ->assertUnauthorized()
        ->assertHeader('HX-Refresh', 'true');
});

test('background requests with an old token reload the page or answer with JSON', function () {
    expireToken();
    $this->actingAs(User::factory()->create());

    $this->withHeader('HX-Request', 'true')->delete(route('recent.clear'))->assertStatus(419)->assertHeader('HX-Refresh', 'true');
    $this->flushHeaders()->deleteJson(route('recent.clear'))->assertStatus(419)->assertHeaderMissing('HX-Refresh');
});

test('the page skips the expiry warning only when "Remember me" can really sign the person in again', function () {
    $user = User::factory()->create(['password' => Hash::make('password')]);
    $this->actingAs($user)->get(route('dashboard'))
        ->assertSee('data-minutes="120"', false)
        ->assertDontSee('data-remembered', false);

    $this->withCookie(auth()->getRecallerName(), "{$user->id}|{$user->getRememberToken()}|hash")
        ->get(route('dashboard'))->assertSee('data-remembered', false);

    // Logging out on another device replaces the token, so this cookie no longer works.
    $user->forceFill(['remember_token' => 'replaced'])->save();
    $this->get(route('dashboard'))->assertDontSee('data-remembered', false);
});
