<?php

use App\Models\ActivityType;
use App\Models\ReportRequest;
use Illuminate\Support\Facades\Storage;

it('exports a ready report, closes the dialog and counts the download', function () {
    Storage::fake();
    [$agreement, $report] = builderReport(['strengths', bulletConfig(['Saved strength'])]);

    openBuilder($agreement, $report)
        ->assertSeeIn('[data-builder-activity]', '0 exports')
        ->click('[data-export-button]')
        ->assertVisible('[data-check-ready]')
        ->assertSeeIn('[data-check-ready]', 'Ready to export')
        ->click('[data-export-submit]')
        ->assertMissing('[data-export-dialog]')
        ->assertSeeIn('[data-builder-activity]', '1 export, last')
        ->assertEnabled('[data-export-button]');

    $export = ReportRequest::query()->sole();
    expect($export->report_id)->toBe($report->id);
    Storage::assertExists($export->file_path);
});

it('blocks export until Save all in the dialog saves the draft', function () {
    [$agreement, $report, $section] = builderReport(['strengths', bulletConfig(['Original'])]);

    openSection(openBuilder($agreement, $report), $section)
        ->type('[data-inline-string-input]', 'Ready for print')
        ->click('[data-export-button]')
        ->assertSeeIn('[data-check-unsaved]', '1 section has unsaved changes')
        ->assertDisabled('[data-export-submit]')
        ->click('[data-check-save]')
        ->assertMissing('[data-check-unsaved]')
        ->assertVisible('[data-check-ready]')
        ->assertEnabled('[data-export-submit]');

    expect($section->fresh()->config['groups'][0]['items'])->toBe(['Ready for print']);
});

it('exports the newest saved section and marks the refreshed page Updated', function (Closure $review) {
    Storage::fake();
    [$agreement, $report, $section] = builderReport(['strengths', bulletConfig(['Original'])]);
    $paper = "[data-canvas-block=\"{$section->id}\"]";
    $page = openBuilder($agreement, $report);

    $review($page, $section);
    $page->assertVisible('[data-check-waiting]')
        ->assertSeeIn('[data-check-waiting]', 'The PDF will differ from your pages')
        ->assertSeeIn('[data-check-waiting]', '1. Strengths')
        ->assertSeeIn($paper, 'Original')
        ->assertEnabled('[data-export-submit]');
    $this->assertDatabaseCount(ReportRequest::class, 0);

    $page->click('[data-export-submit]')
        ->assertMissing('[data-export-dialog]')
        ->assertSeeIn($paper, 'Newer strength')
        ->assertSeeIn("[data-updated-tab=\"{$section->id}\"]", 'Updated')
        ->assertMissing("[data-outdated-tab=\"{$section->id}\"]")
        ->assertEnabled('[data-export-button]');

    expect(ReportRequest::query()->sole()->snapshot_json['blocks'][0]['config'])->toBe(bulletConfig(['Newer strength']));
})->with([
    'changed before opening the dialog' => [function ($page, $section) {
        someoneSaves($section, bulletConfig(['Newer strength']));
        $page->click('[data-export-button]');
    }],
    'changed after opening, requiring a second press' => [function ($page, $section) {
        $page->click('[data-export-button]')->assertVisible('[data-check-ready]');
        someoneSaves($section, bulletConfig(['Newer strength']));
        $page->click('[data-export-submit]')
            ->assertSeeIn('[data-check-status]', 'The report just changed. Check it, then export again.')
            ->assertVisible('[data-export-dialog]');
    }],
]);

it('lists changed activity data until I mark all as viewed in the dialog', function () {
    [$agreement, $report, $contacts] = builderReport(['contact_list']);
    $activity = reportActivity($agreement, ActivityType::factory()->create(), '2026-05-10', []);
    $paper = "[data-canvas-block=\"{$contacts->id}\"]";
    $page = openBuilder($agreement, $report)->assertSeeIn($paper, 'May 10, 2026');

    $activity->update(['engagement_date' => '2026-05-12']);
    $page->click('[data-export-button]')
        ->assertVisible('[data-check-updates]')
        ->assertSeeIn('[data-check-updates]', 'Updated, not viewed yet')
        ->assertSeeIn('[data-check-updates]', '1. Contact List')
        ->assertSeeIn($paper, 'May 12, 2026')
        ->click('[data-mark-all]')
        ->assertMissing('[data-check-updates]')
        ->assertMissing("[data-updated-tab=\"{$contacts->id}\"]")
        ->assertEnabled('[data-export-submit]');
});

it('shows activity data that changed after opening the dialog before it exports', function () {
    Storage::fake();
    [$agreement, $report, $contacts] = builderReport(['contact_list']);
    $activity = reportActivity($agreement, ActivityType::factory()->create(), '2026-05-10', []);
    $page = openBuilder($agreement, $report)
        ->click('[data-export-button]')
        ->assertEnabled('[data-export-submit]');

    $activity->update(['engagement_date' => '2026-05-12']);
    $page->click('[data-export-submit]')
        ->assertSeeIn('[data-check-status]', 'The report just changed. Check it, then export again.')
        ->assertSeeIn('[data-check-updates]', '1. Contact List')
        ->assertSeeIn("[data-canvas-block=\"{$contacts->id}\"]", 'May 12, 2026');
    $this->assertDatabaseCount(ReportRequest::class, 0);

    $page->click('[data-export-submit]')->assertMissing('[data-export-dialog]')->assertSeeIn('[data-builder-activity]', '1 export, last');
    $this->assertDatabaseCount(ReportRequest::class, 1);
});

it('blocks export and takes me to the invalid period in its section', function () {
    [$agreement, $report, $title] = builderReport(['title_page', [
        'period_start' => '2026-06-01',
        'period_end' => '2026-05-01',
        'custom_people' => ['Ada'],
    ]]);

    openBuilder($agreement, $report)
        ->click('[data-export-button]')
        ->assertSeeIn('[data-check-fixes]', 'The end date is before the start date')
        ->assertDisabled('[data-export-submit]')
        ->click("[data-check-section=\"{$title->id}\"][data-check-field=\"period\"]")
        ->assertMissing('[data-export-dialog]')
        ->assertAttribute("[data-outline-jump=\"{$title->id}\"]", 'aria-current', 'true')
        ->assertFocused('[data-period-start]');
});

it('allows export before, during and after ignoring a warning', function () {
    [$agreement, $report] = builderReport(['strengths']);
    $page = openBuilder($agreement, $report)
        ->click('[data-export-button]')
        ->assertSeeIn('[data-check-warnings]', 'Nothing is listed')
        ->assertEnabled('[data-export-submit]')
        ->click('[data-check-warnings] [data-ignore-warning]')
        ->assertVisible('[data-check-ignored]')
        ->assertMissing('[data-check-warnings]')
        ->assertEnabled('[data-export-submit]');

    expect($report->fresh()->ignored_warnings)->toHaveCount(1);

    $page->click('[data-check-ignored] summary')
        ->click('[data-check-ignored] [data-ignore-warning]')
        ->assertSeeIn('[data-check-warnings]', 'Nothing is listed')
        ->assertMissing('[data-check-ignored]')
        ->assertEnabled('[data-export-submit]');

    expect($report->fresh()->ignored_warnings)->toBe([]);
});

it('disables export when the report has no sections', function () {
    [$agreement, $report] = builderReport();
    $this->actingAs(createSystemAdmin());

    visit(route('agreements.report-builder.edit', [$agreement, $report], absolute: false))
        ->assertSeeIn('[data-outline-empty]', 'No sections yet.')
        ->assertDisabled('[data-export-button]');
});
