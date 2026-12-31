<?php

use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\ContactFamily;
use App\Models\Program;
use App\Models\Report;
use App\Models\User;

it('previews the title period, flags reversed dates beside the field and restores the report dates', function () {
    [$agreement, $report, $title] = builderReport(['title_page']);
    $agreement->users()->attach(User::factory()->create());
    $paper = "[data-canvas-block=\"{$title->id}\"]";
    $issue = '[data-field-name="config.period"] [data-issue-note]';

    openSection(openBuilder($agreement, $report), $title)
        ->assertMissing('[data-people-picker]')
        ->select('[data-people-source]', 'custom')
        ->assertVisible('[data-people-picker]')
        ->select('[data-period-display]', 'months')
        ->assertSeeIn($paper, 'May – June 2026')
        ->select('[data-period-display]', 'custom')
        ->fill('[data-period-start]', '2026-05-15')
        ->assertAttribute('[data-period-custom] input', 'placeholder', 'May 15, 2026 – June 30, 2026')
        ->select('[data-period-display]', 'full')
        ->fill('[data-period-end]', '2026-05-10')
        ->assertSeeIn($issue, 'The end date is before the start date')
        ->click('[data-period-editor] [data-reset-note]:not([hidden]) [data-reset-default]')
        ->assertValue('[data-period-start]', '2026-05-01')
        ->assertValue('[data-period-end]', '2026-06-30')
        ->assertNotPresent($issue)
        ->assertSeeIn($paper, 'May 1, 2026 – June 30, 2026');
});

it('keeps the printed and saved program lists in step with bullet edits', function (string $type) {
    [$agreement, $report, $block] = builderReport([$type, bulletConfig(['Keep this'])]);
    $program = Program::factory()->create(['name' => 'Harbor']);
    $agreement->programs()->attach($program);
    $group = "[data-group=\"program-{$program->id}\"]";
    $paper = "[data-canvas-block=\"{$block->id}\"]";
    $page = openSection(openBuilder($agreement, $report), $block)
        ->click('[data-add-group-menu] [data-bs-toggle="dropdown"]')
        ->click("[data-add-group=\"program-{$program->id}\"]")
        ->click("{$group} [data-inline-string-add]")
        ->type("{$group} [data-inline-string-input]", 'First visit')
        ->click("{$group} [data-inline-string-add]")
        ->type("{$group} [data-inline-string-row]:last-child [data-inline-string-input]", 'Second visit')
        ->assertSeeIn($paper, 'First visit')
        ->assertSeeIn($paper, 'Second visit')
        ->click("{$group} [data-inline-string-row]:first-child [data-inline-string-remove]")
        ->assertDontSeeIn($paper, 'First visit')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    expect($block->fresh()->config['groups'][1])->toMatchArray(['program_id' => $program->id, 'items' => ['Second visit']]);

    $page->click("{$group} [data-remove-group]")
        ->assertDontSeeIn($paper, 'Second visit')
        ->assertSeeIn($paper, 'Keep this')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    expect($block->fresh()->config['groups'])->toBe(bulletConfig(['Keep this'])['groups']);
})->with(['strengths', 'action_items']);

it('remembers hidden activity ticks but saves only the chosen level of detail', function () {
    [$agreement, $report, $table] = builderReport(['custom_deliverable', ['activity_type_ids' => [], 'activity_family_ids' => []]]);
    $family = ContactFamily::factory()->create();
    $type = ActivityType::factory()->create(['contact_family_id' => $family->id]);
    reportActivity($agreement, $type, '2026-05-10', []);

    openSection(openBuilder($agreement, $report), $table)
        ->assertSeeIn('[data-checklist-count]', '0 of 2')
        ->click('[data-checklist-all]')
        ->assertSeeIn('[data-checklist-count]', '2 of 2')
        ->click('[data-depth="0"]')
        ->assertNotChecked('[data-depth="1"]')
        ->click('[data-depth="1"]')
        ->assertChecked('[data-depth="0"]')
        ->click('[name="row_detail"][value="0"]')
        ->assertMissing('[data-depth="1"]')
        ->assertSeeIn('[data-checklist-count]', '1 of 1')
        ->click('[name="row_detail"][value="1"]')
        ->assertChecked('[data-depth="1"]')
        ->click('[name="row_detail"][value="0"]')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    expect($table->fresh()->config)->activity_family_ids->toBe([$family->id])->activity_type_ids->toBe([]);
});

it('names a former team member and clears the error when the pick is removed', function () {
    $person = User::factory()->create(['name' => 'Riley Staff']);
    [$agreement, $report, $title] = builderReport(['title_page', [
        'people_source' => 'custom',
        'selected_user_ids' => [$person->id],
        'pick_names' => ['selected_user_ids' => [$person->id => $person->name]],
    ]]);

    openSection(openBuilder($agreement, $report), $title)
        ->assertSeeIn('[data-missing-picks]', 'Riley Staff')
        ->assertAttributeContains('[data-paper-label] [data-edit-field][aria-label*="Riley Staff"]', 'aria-label', 'Riley Staff is no longer on this agreement')
        ->click('[data-missing-pick] [data-remove-missing]')
        ->assertMissing('[data-missing-picks]')
        ->assertNotPresent('[data-paper-label] [aria-label*="Riley Staff"]')
        ->click('[data-save-section]')
        ->assertSeeIn('[data-section-status]', 'All changes saved');

    expect($title->fresh()->config['selected_user_ids'])->toBe([]);
});

it('navigates sections, remembers collapsed groups on reload and closes on Escape', function () {
    [$agreement, $report, $title, $list] = builderReport(['title_page'], ['strengths', bulletConfig(['One'])]);
    openSection(openBuilder($agreement, $report), $title)
        ->click('[data-editor-group="period"] > summary')
        ->click('[data-drawer-next]')
        ->assertValue('[data-inline-string-input]', 'One')
        ->click('[data-drawer-prev]')
        ->assertPresent('[data-editor-group="period"]:not([open])')
        ->select('[data-drawer-block-select]', (string) $list->id)
        ->assertValue('[data-inline-string-input]', 'One')
        ->select('[data-drawer-block-select]', (string) $title->id)
        ->assertPresent('[data-period-editor]')
        ->refresh()
        ->assertPresent('[data-editor-group="period"]:not([open])')
        ->keys('[data-drawer-block-select]', 'Escape')
        ->assertMissing('#report-block-drawer');
});

it('refuses a backwards report period and explains the error beside the end date', function () {
    [$agreement, $report] = builderReport(['title_page']);
    $page = openBuilder($agreement, $report)
        ->click('[data-open-settings]')
        ->type('#report-settings-title', 'Summer review')
        ->fill('#report-settings-period-start', '2026-07-01')
        ->click('[data-settings-form] [type="submit"]')
        ->assertSeeIn('[data-settings-form] [data-field-name="period_end"]', 'The period end must be on or after the period start.')
        ->assertFocused('#report-settings-period-end')
        ->assertNotPresent('.app-toast');

    expect($report->refresh()->title)->toBe('Quarterly report')
        ->and($report->period_start->toDateString())->toBe('2026-05-01');

    $page->fill('#report-settings-period-end', '2026-08-31')
        ->click('[data-settings-form] [type="submit"]')
        ->assertSeeIn('[data-builder-title]', 'Summer review')
        ->assertNotPresent('[data-settings-form] [data-field-error]');
});

it('applies saved settings to the pages and open editor', function () {
    [$agreement, $report, $title] = builderReport(['title_page'], ['strengths', bulletConfig(['One'])]);
    openSection(openBuilder($agreement, $report), $title)
        ->click('[data-open-settings]')
        ->type('#report-settings-title', 'Summer review')
        ->fill('#report-settings-period-start', '2026-07-01')
        ->fill('#report-settings-period-end', '2026-08-31')
        ->click('[data-settings-form] [type="submit"]')
        ->assertSeeIn('[data-builder-title]', 'Summer review')
        ->assertSeeIn('[data-page-footer]', 'Summer review')
        ->assertSeeIn('[data-report-canvas]', 'July 1, 2026 – August 31, 2026')
        ->assertValue('[data-period-start]', '2026-07-01')
        ->assertValue('[data-period-end]', '2026-08-31');

    expect($report->refresh()->title)->toBe('Summer review')
        ->and($report->period_start->toDateString())->toBe('2026-07-01')
        ->and($report->period_end->toDateString())->toBe('2026-08-31');
});

it('asks before discarding settings and offers to reload a newer save without overwriting it', function () {
    [$agreement, $report] = builderReport(['title_page']);
    $page = openBuilder($agreement, $report)
        ->click('[data-open-settings]')
        ->type('#report-settings-title', 'My title')
        ->click('[data-settings-form] button[type="button"][aria-label="Close"]')
        ->assertSeeIn('#app-confirm-message', 'Your unsaved changes to the report settings will be lost.')
        ->click('[data-confirm-close]')
        ->assertValue('#report-settings-title', 'My title');

    $report->refresh()->forceFill(['title' => 'Their title', 'version' => $report->version + 1])->save();
    $page->click('[data-settings-form] [type="submit"]')
        ->assertSeeIn('[data-confirm-accept]', 'Reload')
        ->click('[data-confirm-accept]')
        ->assertSeeIn('[data-builder-title]', 'Their title');

    expect($report->fresh()->title)->toBe('Their title');
});

it('counts selected starter sections and opens the new report with only those sections', function () {
    $agreement = Agreement::factory()->create();
    $this->actingAs(createSystemAdmin());
    $page = visit(route('agreements.show', $agreement, absolute: false))
        ->click('Reporting')
        ->click('[data-bs-target="#report-new-modal"]')
        ->type('#report-new-title', 'Selected sections');

    $page->assertSeeIn('#report-new-modal [data-checklist-count]', '5 of 5')
        ->click('#report-new-modal [data-checklist-all]')
        ->assertSeeIn('#report-new-modal [data-checklist-count]', '0 of 5')
        ->click('#report-new-modal input[value="strengths"]')
        ->click('#report-new-modal input[value="action_items"]')
        ->assertSeeIn('#report-new-modal [data-checklist-count]', '2 of 5')
        ->click('#report-new-modal [type="submit"]')
        ->assertSeeIn('[data-builder-title]', 'Selected sections')
        ->assertCount('[data-outline-item]', 2);

    expect(Report::sole()->blocks()->pluck('type')->all())->toBe(['strengths', 'action_items']);
});
