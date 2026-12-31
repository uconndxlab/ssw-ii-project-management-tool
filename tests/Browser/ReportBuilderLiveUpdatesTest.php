<?php

use App\Enums\ActivityAction;
use App\Models\Activity;
use App\Models\ActivityType;
use App\Models\ReportBlock;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

/** Changes what an activity prints and logs it, as saving its form does. */
function moveActivity(Activity $activity, string $date): void
{
    $activity->update(['engagement_date' => $date]);
    $activity->actionLogs()->create(['action' => ActivityAction::Update]);
}

it('keeps my bullets when someone else changed the same list, shows theirs, and gives theirs on discard', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $paper = "[data-canvas-block=\"{$strengths->id}\"]";
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn($paper, 'My bullet');

    someoneSaves($strengths, bulletConfig(['Their bullet', 'Their second bullet']));
    checkForUpdates($page)
        ->assertSeeIn('[data-outdated-notice]', 'A newer version was saved')
        ->assertDisabled('[data-save-section]')
        ->assertSeeIn($paper, 'My bullet')
        ->assertDontSeeIn($paper, 'Their bullet')
        ->click('[data-outdated-notice] [data-refresh-section]')
        ->assertSeeIn('[data-merge-notice]', 'You both changed Strengths by program. Yours is shown.')
        ->assertSeeIn('[data-merge-theirs]', 'Their second bullet')
        ->assertValue('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn($paper, 'My bullet')
        ->assertEnabled('[data-save-section]')
        ->click('[data-discard-section]')
        ->click('[data-confirm-accept]')
        ->assertSeeIn($paper, 'Their second bullet')
        ->assertDontSeeIn($paper, 'My bullet')
        ->assertCount('[data-block-editor-form] [data-inline-string-input]', 2)
        ->assertSeeIn('[data-section-status]', 'All changes saved');
});

it('lays my edit on top of a different field someone else changed', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $paper = "[data-canvas-block=\"{$strengths->id}\"]";
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn($paper, 'My bullet');

    someoneSaves($strengths, bulletConfig(['Saved bullet'], 'Their heading'));
    checkForUpdates($page)
        ->click('[data-outdated-notice] [data-refresh-section]')
        ->assertSeeIn('[data-merge-notice]', 'Refreshed, with your edits on top')
        ->assertMissing('[data-merge-theirs]')
        ->assertSeeIn($paper, 'Their heading')
        ->assertSeeIn($paper, 'My bullet')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    expect($strengths->fresh()->config)
        ->heading->toBe('Their heading')
        ->groups->{0}->items->toBe(['My bullet']);
});

it('leaves my pages alone when someone else saves a section, until I refresh it', function () {
    [$agreement, $report, $strengths, $actions] = builderReport(
        ['strengths', bulletConfig(['Saved strength'])],
        ['action_items', bulletConfig(['Saved action'])],
    );
    $paper = "[data-canvas-block=\"{$actions->id}\"]";
    $page = openBuilder($agreement, $report);

    someoneSaves($actions, bulletConfig(['Newer action']));
    checkForUpdates($page)
        ->assertSeeIn('.app-toast', 'Section 2 was edited')
        ->assertSeeIn("[data-outdated-tab=\"{$actions->id}\"]", 'Outdated')
        ->assertMissing("[data-outdated-tab=\"{$strengths->id}\"]")
        ->assertSeeIn($paper, 'Saved action')
        ->assertDontSeeIn($paper, 'Newer action')
        ->click('.app-toast .btn')
        ->assertSeeIn($paper, 'Newer action')
        ->assertMissing("[data-outdated-tab=\"{$actions->id}\"]")
        ->assertMissing("[data-updated-tab=\"{$actions->id}\"]");
});

it('redraws changed activity data by itself and keeps it marked until I mark it as viewed', function () {
    $this->travelTo('2026-06-15 12:00:00');
    [$agreement, $report, $contacts, $strengths] = builderReport(['contact_list'], ['strengths', bulletConfig(['Saved bullet'])]);
    $activity = reportActivity($agreement, ActivityType::factory()->create(['name' => 'Monthly Coaching']), '2026-05-10', []);
    $paper = "[data-canvas-block=\"{$contacts->id}\"]";
    $tab = "[data-updated-tab=\"{$contacts->id}\"]";
    $page = openBuilder($agreement, $report)->assertSeeIn($paper, 'May 10, 2026');

    moveActivity($activity, '2026-05-12');
    checkForUpdates($page)
        ->assertSeeIn('.app-toast', 'Monthly Coaching, May 12 was updated')
        ->assertSeeIn($paper, 'May 12, 2026')
        ->assertSeeIn($tab, 'Updated')
        ->assertMissing("[data-updated-tab=\"{$strengths->id}\"]");
    openSection($page, $contacts)
        ->assertVisible('[data-updated-notice]')
        ->assertSeeIn($tab, 'Updated')
        ->refresh()
        ->assertSeeIn($tab, 'Updated')
        ->click("{$tab} [data-mark-viewed]")
        ->assertMissing($tab)
        ->refresh()
        ->assertVisible('[data-builder-checks]')
        ->assertMissing($tab);
});

it('marks what changed while the report was closed', function () {
    [$agreement, $report, $contacts] = builderReport(['contact_list']);
    $activity = reportActivity($agreement, ActivityType::factory()->create(), '2026-05-10', []);
    $page = openBuilder($agreement, $report)->assertMissing("[data-updated-tab=\"{$contacts->id}\"]");

    moveActivity($activity, '2026-05-12');
    $page->refresh()->assertSeeIn("[data-updated-tab=\"{$contacts->id}\"]", 'Updated');
});

it('keeps an unviewed activity update marked after refreshing someone else’s edit', function () {
    [$agreement, $report, $contacts] = builderReport(['contact_list']);
    $activity = reportActivity($agreement, ActivityType::factory()->create(), '2026-05-10', []);
    $page = openBuilder($agreement, $report);

    moveActivity($activity, '2026-05-12');
    checkForUpdates($page)->assertVisible("[data-updated-tab=\"{$contacts->id}\"]");
    someoneSaves($contacts, ['heading' => 'Their heading']);
    checkForUpdates($page)
        ->assertVisible("[data-outdated-tab=\"{$contacts->id}\"]")
        ->assertVisible("[data-updated-tab=\"{$contacts->id}\"]")
        ->click("[data-outdated-tab=\"{$contacts->id}\"] [data-refresh-section]")
        ->assertSeeIn("[data-canvas-block=\"{$contacts->id}\"]", 'Their heading')
        ->assertMissing("[data-outdated-tab=\"{$contacts->id}\"]")
        ->assertVisible("[data-updated-tab=\"{$contacts->id}\"]");
});

it('says so when a section I am editing is removed, warns before losing my edits, and then exports again', function () {
    [$agreement, $report, $strengths, $actions] = builderReport(
        ['strengths', bulletConfig(['Saved strength'])],
        ['action_items', bulletConfig(['Saved action'])],
    );
    $page = openSection(openBuilder($agreement, $report), $actions)->type('[data-inline-string-input]', 'My action');

    $actions->delete();
    checkForUpdates($page)
        ->assertSeeIn('[data-outdated-notice]', 'This section was removed')
        ->assertSeeIn('[data-list-notice]', '1 removed')
        ->assertValue('[data-inline-string-input]', 'My action')
        ->click('[data-outdated-notice] [data-refresh-section]')
        ->assertSeeIn('#app-confirm-message', 'Your unsaved edits to 2. Action Items will be lost.')
        ->assertSeeIn('#app-confirm-details', 'Removed: Action Items')
        ->click('[data-confirm-accept]')
        ->assertNotPresent("[data-outline-item=\"{$actions->id}\"]")
        ->assertMissing('[data-list-notice]')
        ->click('[data-export-button]')
        ->assertSeeIn("[data-canvas-block=\"{$strengths->id}\"]", 'Saved strength')
        ->assertMissing('[data-check-unsaved]')
        ->assertEnabled('[data-export-submit]');
});

it('holds back a section someone added, and refuses list changes until the list is refreshed', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openBuilder($agreement, $report);

    $added = ReportBlock::factory()->for($report)->create(['type' => 'action_items', 'config' => bulletConfig(['Their action'])]);
    checkForUpdates($page)
        ->assertSeeIn('[data-list-notice]', 'Section list changed')
        ->assertNotPresent("[data-canvas-block=\"{$added->id}\"]")
        ->click('.report-outline-foot [data-add-toggle]')
        ->assertSeeIn('.app-toast', 'The section list changed. Refresh it first.')
        ->assertMissing('.report-outline-foot .report-add-menu')
        ->click('[data-list-notice] button')
        ->assertSeeIn('#app-confirm-details', 'Added: Action Items')
        ->click('[data-confirm-accept]')
        ->assertSeeIn("[data-canvas-block=\"{$added->id}\"]", 'Their action')
        ->assertSeeIn("[data-updated-tab=\"{$added->id}\"]", 'Added')
        ->assertMissing("[data-updated-tab=\"{$strengths->id}\"]");
});

it('still saves my section while the section list is outdated', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet');

    $added = ReportBlock::factory()->for($report)->create(['type' => 'action_items', 'config' => bulletConfig(['Their action'])]);
    checkForUpdates($page)
        ->assertSeeIn('[data-list-notice]', 'Section list changed')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved')
        ->assertSeeIn('[data-list-notice]', 'Section list changed')
        ->assertNotPresent("[data-canvas-block=\"{$added->id}\"]");

    expect($strengths->fresh()->config['groups'][0]['items'])->toBe(['My bullet']);
});

it('lists new changes in the export dialog while it is open', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openBuilder($agreement, $report)
        ->click('[data-export-button]')
        ->assertVisible('[data-check-ready]');

    someoneSaves($strengths, bulletConfig(['Newer bullet']));
    checkForUpdates($page)
        ->assertSeeIn('[data-export-dialog] [data-check-waiting]', '1. Strengths')
        ->assertMissing('[data-check-ready]');
});

it('takes a new order at once, without asking and without marks', function () {
    [$agreement, $report, $strengths, $actions] = builderReport(['strengths', bulletConfig(['One'])], ['action_items', bulletConfig(['Two'])]);
    $page = openBuilder($agreement, $report);

    $strengths->update(['position' => 1]);
    $actions->update(['position' => 0]);
    checkForUpdates($page)
        ->assertSeeIn('[data-list-notice]', 'reordered')
        ->click('[data-list-notice] button')
        ->assertAttribute('[data-outline-item]:first-child', 'data-outline-item', $actions->id)
        ->assertMissing('[data-list-notice]')
        ->assertMissing("[data-updated-tab=\"{$strengths->id}\"]")
        ->assertMissing("[data-updated-tab=\"{$actions->id}\"]");
});

it('holds back changed report settings until they are refreshed', function () {
    [$agreement, $report] = builderReport(['strengths', bulletConfig(['One'])]);
    $page = openBuilder($agreement, $report);

    $report->forceFill(['title' => 'Their title', 'version' => 2])->save();
    checkForUpdates($page)
        ->assertSeeIn('[data-list-notice]', 'Report settings changed')
        ->assertSeeIn('[data-builder-title]', 'Quarterly report')
        ->click('[data-list-notice] button')
        ->assertSeeIn('[data-builder-title]', 'Their title')
        ->assertValue('#report-settings-title', 'Their title')
        ->assertMissing('[data-list-notice]');
});

it('never marks my own save as an update', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    checkForUpdates($page)
        ->assertSeeIn("[data-canvas-block=\"{$strengths->id}\"]", 'My bullet')
        ->assertMissing("[data-updated-tab=\"{$strengths->id}\"]")
        ->assertMissing("[data-outdated-tab=\"{$strengths->id}\"]");
});

it('goes to login when I was signed out, and has my edits when I sign back in', function (Closure $notice) {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn("[data-canvas-block=\"{$strengths->id}\"]", 'My bullet');
    $user = auth()->user();

    auth()->logout();
    $notice($page);
    $page->assertPathIs('/login')->assertSee('You were signed out. Sign in to continue.');

    signInAgain($page, $user)
        ->assertValue('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes');
    expect($strengths->fresh()->config)->toBe(bulletConfig(['Saved bullet']));
})->with([
    'saving' => [fn ($page) => $page->click('[data-save-section]')],
    'typing' => [fn ($page) => $page->type('[data-inline-string-input]', 'My bullet')->keys('[data-inline-string-input]', ['End', '!', 'Backspace'])],
    'the 30-second check' => [fn ($page) => $page->script("setInterval(() => document.dispatchEvent(new Event('visibilitychange')), 50)")],
]);

it('does not show my edits to someone else who signs in after me', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn("[data-canvas-block=\"{$strengths->id}\"]", 'My bullet');

    auth()->logout();
    $page->click('[data-save-section]')->assertPathIs('/login');

    signInAgain($page, createSystemAdmin())->assertVisible('[data-builder-checks]');
    openSection($page, $strengths)
        ->assertValue('[data-inline-string-input]', 'Saved bullet')
        ->assertSeeIn('[data-section-status]', 'All changes saved')
        ->assertDontSee('My bullet');
});

it('asks to try again when its form token is old, and then saves', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn("[data-canvas-block=\"{$strengths->id}\"]", 'My bullet');

    // Laravel skips this check in tests, so it is played here: the old token is refused every time.
    $refused = false;
    Route::matched(function (RouteMatched $event) use (&$refused) {
        if ($event->request->isMethod('PUT') && $event->request->header('X-CSRF-TOKEN') === 'old') {
            $refused = true;
            throw new TokenMismatchException('CSRF token mismatch.');
        }
    });
    $page->script('document.querySelector("[name=csrf-token]").content = "old"');
    $page->click('[data-save-section]')
        ->assertSeeIn('.app-toast', 'Try again.')
        ->assertValue('[data-inline-string-input]', 'My bullet')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    expect($refused)->toBeTrue();
    expect($strengths->fresh()->config['groups'][0]['items'])->toBe(['My bullet']);
});

it('asks before a link leaves with unsaved edits, and drops them when I discard', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My bullet')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes')
        ->click('a.report-builder-back')
        ->assertSeeIn('[data-confirm-dialog]', 'Leave without saving?')
        ->click('Keep editing')
        ->assertValue('[data-inline-string-input]', 'My bullet')
        ->click('a.report-builder-back')
        ->click('[data-confirm-accept]')
        ->assertPathIs(route('agreements.show', $agreement, absolute: false));

    $page->script('history.back()');
    $page->assertPathIs(route('agreements.report-builder.edit', [$agreement, $report], absolute: false))
        ->assertVisible('[data-builder-checks]');
    openSection($page, $strengths)
        ->assertValue('[data-inline-string-input]', 'Saved bullet')
        ->assertSeeIn('[data-section-status]', 'All changes saved')
        ->assertDontSee('My bullet');
});

it('says in the expiry warning that changed report settings will be lost', function () {
    [$agreement, $report] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openBuilder($agreement, $report)
        ->click('[data-open-settings]')
        ->type('#report-settings-title', 'New title');

    $page->script("localStorage.setItem('app-session-used', document.querySelector('[name=app-session]').dataset.user + ':' + (Date.now() - 116 * 60000))");
    $page->script("document.dispatchEvent(new Event('visibilitychange'))");
    $page->assertSeeIn('[data-confirm-dialog]', 'Your unsaved changes to the report settings will be lost.')
        ->assertDontSeeIn('[data-confirm-dialog]', 'Keep this tab open')
        ->click('Stay signed in')
        ->assertValue('#report-settings-title', 'New title');
});

it('says that the report is gone when someone deleted it', function () {
    [$agreement, $report] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openBuilder($agreement, $report);

    $report->delete();
    checkForUpdates($page)->assertSeeIn('.app-toast', 'This report was deleted or you no longer have access.');
});

it('stops checking after ten idle minutes and checks again as soon as I move', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $page = openBuilder($agreement, $report);
    $page->script(<<<'JS'
        () => {
            const now = Date.now;
            Date.now = () => now() + 600000;
        }
        JS);

    expect(fn () => checkForUpdates($page, 1000))->toThrow(Exception::class, 'The page never checked for updates.');
    someoneSaves($strengths, bulletConfig(['Newer bullet']));
    $page->hover('[data-report-canvas]')->assertVisible("[data-outdated-tab=\"{$strengths->id}\"]");
});
