<?php

it('adds a section at the bottom of the list and preview and opens its editor', function () {
    [$agreement, $report, $title] = builderReport(['title_page']);
    $page = openBuilder($agreement, $report)
        ->click('.report-outline-foot [data-add-toggle]')
        ->click('[data-add-menu] [data-add-block-type="strengths"]')
        ->assertVisible('[data-outline-item][data-block-type="strengths"]:last-child [data-outline-jump][aria-current="true"]')
        ->assertVisible('[data-block-editor-form] .report-module-editor');

    $addedId = $page->attribute('[data-outline-item][data-block-type="strengths"]', 'data-outline-item');
    $page->assertVisible("[data-report-canvas] > [data-canvas-block=\"{$addedId}\"]:last-child");

    expect($report->blocks()->pluck('id')->all())->toBe([$title->id, $addedId]);
    expect($report->blocks()->findOrFail($addedId)->type)->toBe('strengths');
});

it('inserts a custom deliverable table between two sections from the flyout', function (bool $keyboard) {
    [$agreement, $report, $title, $strengths] = builderReport(['title_page'], ['strengths', bulletConfig(['One strength'])]);
    $insert = "[data-outline-item=\"{$title->id}\"] [data-add-toggle]";
    $deliverable = '[data-add-menu] [data-add-flyout]';
    $flyout = '[data-add-flyout-menu]';
    $oneDeliverable = "{$flyout} [data-add-block-type=\"deliverable\"]";
    $customTable = "{$flyout} [data-add-block-type=\"custom_deliverable\"]";
    $page = openBuilder($agreement, $report)->click($insert);

    if ($keyboard) {
        $page->keys($deliverable, 'ArrowRight')
            ->assertVisible($flyout)
            ->assertFocused($oneDeliverable)
            ->keys($oneDeliverable, 'Escape')
            ->assertMissing($flyout)
            ->assertFocused($deliverable)
            ->keys($deliverable, 'ArrowRight')
            ->assertFocused($oneDeliverable)
            ->keys($oneDeliverable, 'ArrowDown')
            ->assertFocused($customTable)
            ->keys($customTable, 'Enter');
    } else {
        $page->click($deliverable)
            ->assertVisible($flyout)
            ->click($customTable);
    }

    $row = '[data-outline-item][data-block-type="custom_deliverable"]:nth-child(2)';
    $page->assertVisible("{$row} [data-outline-jump][aria-current=\"true\"]")
        ->assertVisible('[data-block-editor-form] .report-module-editor');
    $addedId = $page->attribute($row, 'data-outline-item');
    $page->assertVisible("[data-report-canvas] > [data-canvas-block=\"{$addedId}\"]:nth-child(2)");

    expect($report->blocks()->pluck('id')->all())->toBe([$title->id, $addedId, $strengths->id]);
    expect($report->blocks()->findOrFail($addedId)->type)->toBe('custom_deliverable');
})->with([
    'mouse' => [false],
    'keyboard' => [true],
]);

it('lists the title page as already in the report and disables adding it again', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['One strength'])]);
    $add = '.report-outline-foot [data-add-toggle]';
    $title = '[data-add-block-type="title_page"]';
    $alreadyAdded = '[data-add-menu] [data-add-already]';
    $page = openBuilder($agreement, $report)
        ->click($add)
        ->click("[data-add-available] {$title}")
        ->assertVisible('[data-outline-item][data-block-type="title_page"] [data-outline-jump][aria-current="true"]')
        ->click($add)
        ->assertSeeIn($alreadyAdded, 'Already in report')
        ->assertSeeIn($alreadyAdded, 'Title Page')
        ->assertDisabled("{$alreadyAdded} {$title}")
        ->assertNotPresent("[data-add-available] {$title}");

    $addedId = $page->attribute('[data-outline-item][data-block-type="title_page"]', 'data-outline-item');
    expect($report->blocks()->pluck('id')->all())->toBe([$strengths->id, $addedId]);
});

it('duplicates the previewed edits directly below their source and opens the copy', function () {
    [$agreement, $report, $table, $strengths] = builderReport(
        ['custom_deliverable', ['heading' => 'Saved heading']],
        ['strengths', bulletConfig(['One strength'])],
    );
    $heading = '[data-block-editor-form] [name="config[heading]"]';
    $row = '[data-outline-item][data-block-type="custom_deliverable"]:nth-child(2)';
    $page = openSection(openBuilder($agreement, $report), $table)
        ->type($heading, 'My unsaved heading')
        ->assertSeeIn("[data-canvas-block=\"{$table->id}\"]", 'My unsaved heading')
        ->click("[data-outline-item=\"{$table->id}\"] button[data-bs-toggle=\"dropdown\"][aria-label^=\"Section actions\"]")
        ->click("[data-duplicate-block=\"{$table->id}\"]")
        ->assertVisible("{$row} [data-outline-jump][aria-current=\"true\"]")
        ->assertValue($heading, 'My unsaved heading');

    $copyId = $page->attribute($row, 'data-outline-item');
    $page->assertSeeIn("[data-report-canvas] > [data-canvas-block=\"{$copyId}\"]:nth-child(2)", 'My unsaved heading')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    expect($report->blocks()->pluck('id')->all())->toBe([$table->id, $copyId, $strengths->id]);
    expect($report->blocks()->findOrFail($copyId)->config['heading'])->toBe('My unsaved heading');
    expect($table->fresh()->config['heading'])->toBe('Saved heading');
});

it('keeps the last section on cancel, closes its editor on removal, and adds again from the empty preview', function () {
    [$agreement, $report, $strengths] = builderReport(['strengths', bulletConfig(['One strength'])]);
    $row = "[data-outline-item=\"{$strengths->id}\"]";
    $paper = "[data-canvas-block=\"{$strengths->id}\"]";
    $actions = "{$row} button[data-bs-toggle=\"dropdown\"][aria-label^=\"Section actions\"]";
    $remove = "[data-remove-block=\"{$strengths->id}\"]";
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->click($actions)
        ->click($remove)
        ->assertSeeIn('[data-confirm-dialog]', 'Remove section?')
        ->click('[data-confirm-dialog] [value="cancel"]')
        ->assertMissing('[data-confirm-dialog]')
        ->assertVisible($row)
        ->assertSeeIn($paper, 'One strength')
        ->assertVisible('[data-block-editor-form] .report-module-editor');

    expect($report->blocks()->pluck('id')->all())->toBe([$strengths->id]);

    $page->click($actions)
        ->click($remove)
        ->assertSeeIn('[data-confirm-dialog]', 'Remove section?')
        ->click('[data-confirm-accept]')
        ->assertSeeIn('[data-outline-empty]', 'No sections yet.')
        ->assertSeeIn('[data-report-canvas]', 'This report is empty')
        ->assertNotPresent($row)
        ->assertNotPresent($paper)
        ->assertMissing('#report-block-drawer');

    $this->assertModelMissing($strengths);

    $page->click('[data-report-canvas] button[data-bs-toggle="dropdown"]')
        ->click('[data-report-canvas] [data-add-menu] [data-add-block-type="title_page"]')
        ->assertVisible('[data-outline-item][data-block-type="title_page"] [data-outline-jump][aria-current="true"]')
        ->assertVisible('[data-block-editor-form] .report-module-editor')
        ->assertVisible('[data-report-canvas] > [data-canvas-block][data-block-type="title_page"]')
        ->assertNotPresent('[data-outline-empty]');

    expect($report->blocks()->pluck('type')->all())->toBe(['title_page']);
});

it('moves a section with the keyboard, keeps its focus and saves the renumbered order', function (string $type, string $key) {
    [$agreement, $report, $strengths, $actions] = builderReport(
        ['strengths', bulletConfig(['One strength'])],
        ['action_items', bulletConfig(['One action'])],
    );
    $moved = $type === 'strengths' ? $strengths : $actions;
    $jump = "[data-outline-jump=\"{$moved->id}\"]";
    $first = "[data-outline-item=\"{$actions->id}\"]:first-child";
    $second = "[data-outline-item=\"{$strengths->id}\"]:nth-child(2)";

    openBuilder($agreement, $report)
        ->keys($jump, $key)
        ->assertVisible('#app-live:text-is("Section order saved")')
        ->assertFocused($jump)
        ->assertSeeIn("{$first} .report-outline-index", '1')
        ->assertSeeIn("{$second} .report-outline-index", '2')
        ->assertSeeIn("[data-report-canvas] > [data-canvas-block=\"{$actions->id}\"]:first-child [data-paper-label]", '1 · Action Items')
        ->assertSeeIn("[data-report-canvas] > [data-canvas-block=\"{$strengths->id}\"]:nth-child(2) [data-paper-label]", '2 · Strengths');

    expect($report->blocks()->pluck('id')->all())->toBe([$actions->id, $strengths->id]);
})->with([
    'Alt+ArrowDown' => ['strengths', 'Alt+ArrowDown'],
    'Alt+ArrowUp' => ['action_items', 'Alt+ArrowUp'],
]);

it('keeps a draft in another section through adding, moving and removing sections', function () {
    [$agreement, $report, $strengths, $actions] = builderReport(
        ['strengths', bulletConfig(['Saved strength'])],
        ['action_items', bulletConfig(['Saved action'])],
    );
    $paper = "[data-canvas-block=\"{$strengths->id}\"]";
    $bullet = '[data-block-editor-form] [data-inline-string-input]';
    $page = openSection(openBuilder($agreement, $report), $strengths)
        ->type($bullet, 'My unsaved strength')
        ->assertSeeIn($paper, 'My unsaved strength')
        ->click('.report-outline-foot [data-add-toggle]')
        ->click('[data-add-menu] [data-add-block-type="title_page"]')
        ->assertVisible('[data-outline-item][data-block-type="title_page"] [data-outline-jump][aria-current="true"]')
        ->assertSeeIn($paper, 'My unsaved strength');

    $addedId = $page->attribute('[data-outline-item][data-block-type="title_page"]', 'data-outline-item');
    expect($report->blocks()->pluck('id')->all())->toBe([$strengths->id, $actions->id, $addedId]);

    $page->keys("[data-outline-jump=\"{$actions->id}\"]", 'Alt+ArrowDown')
        ->assertVisible("[data-report-canvas] > [data-canvas-block=\"{$actions->id}\"]:last-child")
        ->assertSeeIn($paper, 'My unsaved strength');

    expect($report->blocks()->pluck('id')->all())->toBe([$strengths->id, $addedId, $actions->id]);

    $page->click("[data-outline-item=\"{$actions->id}\"] button[data-bs-toggle=\"dropdown\"][aria-label^=\"Section actions\"]")
        ->click("[data-remove-block=\"{$actions->id}\"]")
        ->click('[data-confirm-accept]')
        ->assertNotPresent("[data-canvas-block=\"{$actions->id}\"]")
        ->assertSeeIn($paper, 'My unsaved strength');
    openSection($page, $strengths)
        ->assertValue($bullet, 'My unsaved strength')
        ->assertSeeIn('[data-section-status]', 'Unsaved changes');

    expect($report->blocks()->pluck('id')->all())->toBe([$strengths->id, $addedId]);
    expect($strengths->fresh()->config)->toBe(bulletConfig(['Saved strength']));
});
