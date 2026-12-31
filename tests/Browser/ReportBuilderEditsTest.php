<?php

it('previews and marks a draft, then saves it after a reload', function () {
    [$agreement, $report, $section] = builderReport(['strengths', bulletConfig(['Saved bullet'])]);
    $paper = "[data-canvas-block=\"{$section->id}\"]";
    $page = openSection(openBuilder($agreement, $report), $section)
        ->type('[data-inline-string-input]', 'Draft bullet')
        ->assertSeeIn($paper, 'Draft bullet')
        ->assertVisible('[data-outline-item] [data-unsaved-mark]')
        ->assertVisible('[data-report-canvas] [data-unsaved-mark]')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes');

    $page->refresh()->assertSeeIn($paper, 'Draft bullet')->assertVisible('[data-save-all]');
    expect($section->fresh()->config)->toBe(bulletConfig(['Saved bullet']));

    $page->click('[data-save-all]')->assertMissing('[data-save-all]');
    expect($section->fresh()->config['groups'][0]['items'])->toBe(['Draft bullet']);
});

it('saves only the open section and leaves the other draft marked', function () {
    [$agreement, $report, $strengths, $actions] = builderReport(
        ['strengths', bulletConfig(['Saved strength'])],
        ['action_items', bulletConfig(['Saved action'])],
    );
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My strength');

    openSection($page, $actions)
        ->assertValue('[data-inline-string-input]', 'Saved action')
        ->type('[data-inline-string-input]', 'My action')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved')
        ->assertNotPresent("[data-unsaved-mark=\"{$actions->id}\"]:not([hidden])")
        ->assertVisible("[data-outline-item=\"{$strengths->id}\"] [data-unsaved-mark]")
        ->assertSeeIn("[data-canvas-block=\"{$strengths->id}\"]", 'My strength');

    expect($actions->fresh()->config['groups'][0]['items'])->toBe(['My action']);
    expect($strengths->fresh()->config)->toBe(bulletConfig(['Saved strength']));
});

it('saves every edited section together', function (Closure $save) {
    [$agreement, $report, $strengths, $actions] = builderReport(
        ['strengths', bulletConfig(['Saved strength'])],
        ['action_items', bulletConfig(['Saved action'])],
    );
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type('[data-inline-string-input]', 'My strength');
    openSection($page, $actions)
        ->assertValue('[data-inline-string-input]', 'Saved action')
        ->type('[data-inline-string-input]', 'My action')
        ->assertSeeIn('[data-checks="unsaved"]', '2');

    $save($page)->assertMissing('[data-save-all]')->assertNotPresent('[data-unsaved-mark]:not([hidden])');

    expect($strengths->fresh()->config['groups'][0]['items'])->toBe(['My strength']);
    expect($actions->fresh()->config['groups'][0]['items'])->toBe(['My action']);
})->with([
    'Save all' => [fn ($page) => $page->click('[data-save-all]')],
    'Ctrl+S' => [fn ($page) => $page->keys('[data-inline-string-input]', 'Control+s')],
]);

it('clears the draft when I type the saved value again', function () {
    [$agreement, $report, $section] = builderReport(['strengths', bulletConfig(['Original'])]);

    openSection(openBuilder($agreement, $report), $section)
        ->type('[data-inline-string-input]', 'Changed')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes')
        ->type('[data-inline-string-input]', 'Original')
        ->assertSeeIn('[data-section-status]', 'All changes saved')
        ->assertDisabled('[data-save-section]')
        ->assertMissing('[data-save-all]')
        ->assertNotPresent('[data-unsaved-mark]:not([hidden])');
});

it('keeps the edit until I confirm discard, then restores the saved bullet', function () {
    [$agreement, $report, $section] = builderReport(['strengths', bulletConfig(['Original'])]);
    $paper = "[data-canvas-block=\"{$section->id}\"]";

    openSection(openBuilder($agreement, $report), $section)
        ->type('[data-inline-string-input]', 'Changed')
        ->assertSeeIn($paper, 'Changed')
        ->click('[data-discard-section]')
        ->assertSeeIn('[data-confirm-dialog] [value="cancel"]', 'Keep editing')
        ->click('[data-confirm-dialog] [value="cancel"]')
        ->assertValue('[data-inline-string-input]', 'Changed')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes')
        ->click('[data-discard-section]')
        ->click('[data-confirm-accept]')
        ->assertValue('[data-inline-string-input]', 'Original')
        ->assertSeeIn($paper, 'Original')
        ->assertMissing('[data-save-all]');

    expect($section->fresh()->config)->toBe(bulletConfig(['Original']));
});

it('keeps my draft and the newer saved version when Save discovers a conflict', function () {
    [$agreement, $report, $section] = builderReport(['strengths', bulletConfig(['Original'])]);
    $page = openSection(openBuilder($agreement, $report), $section)
        ->type('[data-inline-string-input]', 'Mine')
        ->assertSeeIn("[data-canvas-block=\"{$section->id}\"]", 'Mine');

    someoneSaves($section, bulletConfig(['Theirs']));
    $page->assertEnabled('[data-save-section]')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-outdated-notice]', 'A newer version was saved')
        ->assertDisabled('[data-save-section]')
        ->assertValue('[data-inline-string-input]', 'Mine')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes');

    expect($section->fresh()->config)->toBe(bulletConfig(['Theirs']));
});

it('names the section and keeps the rejected end date', function () {
    $config = ['agreement_title' => 'Spring review', 'period_start' => '2026-05-15', 'period_end' => '2026-06-01'];
    [$agreement, $report, $section] = builderReport(['title_page', $config]);

    openSection(openBuilder($agreement, $report), $section)
        ->type('[data-period-end]', '2026-05-10')
        ->click('[data-save-section]')
        ->assertSeeIn('.app-toast', "1. Spring review wasn't saved. The end date is before the start date.")
        ->assertNotPresent('.app-toast .btn-outline-primary')
        ->assertValue('[data-period-end]', '2026-05-10')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes');

    expect($section->fresh()->config)->toBe($config);
});

it('explains a refused certification year beside the field and saves once it is fixed', function () {
    [$agreement, $report, $section] = builderReport(['certification_progress', ['year' => 1900]]);
    $issue = '[data-field-name="config.year"] [data-issue-note]';

    $page = openSection(openBuilder($agreement, $report), $section)
        ->assertSeeIn($issue, 'The year is outside the agreement. Use 2026.')
        ->assertAttributeContains('[name="config[year]"]', 'class', 'is-invalid')
        ->type('[name="config[year]"]', '202')
        ->click('[data-save-section]')
        ->assertSeeIn('.app-toast', "wasn't saved. The year is outside the agreement.")
        ->assertValue('[name="config[year]"]', '202');
    expect($section->fresh()->config['year'])->toBe(1900);

    $page->type('[name="config[year]"]', '2026')
        ->assertNotPresent($issue)
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');
    expect($section->fresh()->config['year'])->toBe(2026);
});

it('goes to the refused dates from another section', function () {
    [$agreement, $report, $titlePage, $strengths] = builderReport(
        ['title_page', ['agreement_title' => 'Spring review', 'period_start' => '2026-05-15', 'period_end' => '2026-06-01']],
        ['strengths', bulletConfig(['Saved strength'])],
    );
    $page = openSection(openBuilder($agreement, $report), $titlePage)->type('[data-period-end]', '2026-05-10');

    openSection($page, $strengths)
        ->assertValue('[data-inline-string-input]', 'Saved strength')
        ->click('[data-save-all]')
        ->assertSeeIn('.app-toast', "1. Spring review wasn't saved.")
        ->click('.app-toast .btn-outline-primary')
        ->assertValue('[data-period-end]', '2026-05-10')
        ->assertScript('document.activeElement.closest("[data-field-name=\"config.period\"]") !== null')
        ->assertNotPresent('.app-toast');
});
