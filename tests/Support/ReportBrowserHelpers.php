<?php

use App\Models\Agreement;
use App\Models\Report;
use App\Models\ReportBlock;
use App\Models\User;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

/** Fills in the login page the browser was sent to. Factory users all have the password "password". */
function signInAgain(AwaitableWebpage|PendingAwaitablePage $page, User $user): AwaitableWebpage|PendingAwaitablePage
{
    return $page->type('#email', $user->email)
        ->type('#password', 'password')
        ->click('Login')
        ->assertNotPresent('#password');
}

/**
 * A 2026 agreement and its report with these sections, in this order.
 *
 * @param  array{0: string, 1?: array<string, mixed>}  ...$sections  Type and config.
 * @return array{0: Agreement, 1: Report, 2: ReportBlock, 3: ReportBlock, 4: ReportBlock}
 */
function builderReport(array ...$sections): array
{
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    $report = reportForAgreement($agreement);
    $blocks = array_map(
        fn (array $section): ReportBlock => ReportBlock::factory()->for($report)->create(['type' => $section[0], 'config' => $section[1] ?? []]),
        $sections,
    );

    return [$agreement, $report, ...$blocks];
}

/**
 * Settings of a Strengths or Action Items section with one list.
 *
 * @param  list<string>  $items
 * @return array{heading: string, groups: list<array<string, mixed>>}
 */
function bulletConfig(array $items, string $heading = ''): array
{
    return ['heading' => $heading, 'groups' => [['key' => 'system', 'label' => 'System', 'program_id' => null, 'items' => $items]]];
}

/** Opens the builder as a system admin, once its script is ready. */
function openBuilder(Agreement $agreement, Report $report): AwaitableWebpage|PendingAwaitablePage
{
    test()->actingAs(createSystemAdmin());

    return visit(route('agreements.report-builder.edit', [$agreement, $report], absolute: false))
        ->assertVisible('[data-builder-checks]');
}

/** Opens a section's editor from the section list. */
function openSection(AwaitableWebpage|PendingAwaitablePage $page, ReportBlock $block): AwaitableWebpage|PendingAwaitablePage
{
    return $page->click("[data-outline-jump=\"{$block->id}\"]")
        ->assertAttribute("[data-outline-jump=\"{$block->id}\"]", 'aria-current', 'true')
        ->assertVisible('[data-block-editor-form] .report-module-editor');
}

/**
 * Saves a section as another person would, behind the open page's back.
 *
 * @param  array<string, mixed>  $config
 */
function someoneSaves(ReportBlock $block, array $config): void
{
    $block->refresh()->forceFill(['config' => $config, 'version' => $block->version + 1])->save();
}

/**
 * Runs the 30-second check now and waits for its answer. The page skips a check while it is busy, so this keeps asking
 * for `$patience` milliseconds, then fails.
 */
function checkForUpdates(AwaitableWebpage|PendingAwaitablePage $page, int $patience = 4000): AwaitableWebpage|PendingAwaitablePage
{
    $checked = $page->script(<<<JS
        () => new Promise((resolve) => {
            const send = window.fetch;
            const ask = setInterval(() => document.dispatchEvent(new Event('visibilitychange')), 50);
            const stop = () => {
                clearInterval(ask);
                clearTimeout(limit);
                window.fetch = send;
            };
            const limit = setTimeout(() => {
                stop();
                resolve(false);
            }, {$patience});
            window.fetch = (url, options) => {
                const answer = send(url, options);
                if (options?.body?.has?.('known')) {
                    stop();
                    // The page reads the answer first; this runs after it has.
                    answer.then((response) => response.clone().text()).finally(() => setTimeout(() => resolve(true), 50));
                }
                return answer;
            };
        })
        JS);
    expect($checked)->toBeTrue('The page never checked for updates.');

    return $page;
}
