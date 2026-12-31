<?php

use App\Enums\ActivityAction;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\Report;
use App\Models\ReportBlock;
use App\Models\ReportRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** @return array{Agreement, Report, ReportBlock, ReportBlock} */
function liveReport(): array
{
    $agreement = Agreement::factory()->create(['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
    $report = reportForAgreement($agreement);
    $contacts = ReportBlock::factory()->for($report)->create(['type' => 'contact_list', 'config' => ['heading' => 'Original contacts']]);
    $table = ReportBlock::factory()->for($report)->create(['type' => 'custom_deliverable', 'config' => ['heading' => 'Original table']]);

    return [$agreement, $report, $contacts, $table];
}

it('polls from the first page and updates only the sections that print changed activity data', function (int $year, string $label) {
    $this->travelTo(now()->setDate($year, 6, 1));
    [$agreement, $report, $contacts, $table] = liveReport();
    $admin = createSystemAdmin();
    $scope = [$agreement, $report];
    $preview = route('agreements.report-builder.preview', $scope);
    $type = ActivityType::factory()->create(['name' => 'Monthly Coaching']);
    $activity = reportActivity($agreement, $type, '2026-05-10', [], ['user_id' => $admin->id]);
    $live = $this->actingAs($admin)->get(route('agreements.report-builder.edit', $scope))->assertOk()->viewData('live');
    $poll = ['setup' => $live['setup'], 'known' => $live['stamp'], 'log' => $live['log']];

    expect($live['user'])->toBe($admin->id)
        ->and($live['versions']->all())->toBe([$contacts->id => 1, $table->id => 1])
        ->and($live['settings']['title'])->toBe('Quarterly report');
    $this->postJson($preview, $poll)->assertOk()->assertExactJson(['unchanged' => true, 'stamp' => $live['stamp'], 'log' => $live['log']]);

    $activity->update(['engagement_date' => '2026-05-12']);
    $activity->actionLogs()->create(['action' => ActivityAction::Update, 'user_id' => $admin->id]);
    $other = reportActivity(Agreement::factory()->create(), $type, '2026-05-15', []);
    $last = $other->actionLogs()->create(['action' => ActivityAction::Update]);

    $updated = $this->postJson($preview, $poll)->assertOk()
        ->assertJsonPath('log', $last->id)
        ->assertJsonPath('changes', [$label])
        ->assertJsonPath('waiting.sections', []);
    $before = (array) $live['fingerprints'];
    expect($updated->json('canvas_html'))->toContain('May 12, 2026')->not->toContain('May 10, 2026')
        ->and($updated->json('stamp'))->not->toBe($live['stamp'])
        ->and($updated->json("fingerprints.{$contacts->id}"))->not->toBe($before[$contacts->id])
        ->and($updated->json("fingerprints.{$table->id}"))->toBe($before[$table->id]);

    $activity->actionLogs()->create(['action' => ActivityAction::Delete]);
    $activity->delete();
    $this->postJson($preview, ['setup' => $live['setup'], 'log' => $last->id])->assertOk()
        ->assertJsonPath('changes', [])->assertSee('No activities in this period');
})->with([
    'this year' => [2026, 'Monthly Coaching, May 12 was updated'],
    'another year' => [2027, 'Monthly Coaching, May 12, 2026 was updated'],
]);

$listWrites = [
    'add' => ['POST', 'blocks.store'],
    'duplicate' => ['POST', 'blocks.duplicate'],
    'remove' => ['DELETE', 'blocks.destroy'],
    'reorder' => ['POST', 'blocks.reorder'],
];

it('holds back another edit across a redraw and the next poll', function (string $method, string $action) {
    [$agreement, $report, $contacts, $table] = liveReport();
    $this->actingAs(createSystemAdmin());
    $scope = [$agreement, $report];
    $preview = route('agreements.report-builder.preview', $scope);
    $first = $this->postJson($preview)->assertOk();
    $contacts->forceFill(['config' => ['heading' => 'Someone else saved this'], 'version' => 2])->save();
    $params = match ($action) {
        'blocks.duplicate', 'blocks.destroy', 'blocks.update' => [...$scope, $table],
        default => $scope,
    };
    $data = match ($action) {
        'blocks.store' => ['type' => 'strengths'],
        'blocks.reorder' => ['block_ids' => [$table->id, $contacts->id]],
        'blocks.update' => ['version' => 1, 'config' => ['heading' => 'My table']],
        'update' => ['version' => 1, 'title' => 'My title', 'active_block_id' => $contacts->id],
        'warnings' => ['key' => str_repeat('a', 40), 'ignored' => true],
        default => [],
    };

    $response = $this->json($method, route('agreements.report-builder.'.$action, $params), $data + ['setup' => $first->json('setup')])->assertOk();

    $response->assertJsonPath('waiting.sections', [$contacts->id])
        ->assertJsonPath('waiting.list', null)->assertJsonPath('waiting.settings', false)
        ->assertJsonPath("fingerprints.{$contacts->id}", $first->json("fingerprints.{$contacts->id}"));
    expect($response->json('canvas_html'))->toContain('Original contacts')->not->toContain('Someone else saved this')
        ->and($response->json('outline_html'))->toContain('Original contacts')->not->toContain('Someone else saved this')
        ->and(json_encode([$response->json('editor_html'), $response->json('nav_items')]))->not->toContain('Someone else saved this');
    $this->postJson($preview, ['setup' => $response->json('setup')])->assertOk()
        ->assertJsonPath('waiting.sections', [$contacts->id])
        ->assertJsonPath('stamp', $response->json('stamp'));
    expect($contacts->fresh()->config['heading'])->toBe('Someone else saved this');
})->with($listWrites + [
    'preview' => ['POST', 'preview'],
    'save a different section' => ['PUT', 'blocks.update'],
    'save settings' => ['PATCH', 'update'],
    'ignore a warning' => ['POST', 'warnings'],
]);

it('returns 409 and writes nothing when the list changed before a list write', function (string $method, string $action) {
    [$agreement, $report, $contacts, $table] = liveReport();
    $scope = [$agreement, $report];
    $setup = $this->actingAs(createSystemAdmin())->postJson(route('agreements.report-builder.preview', $scope))->assertOk()->json('setup');
    $contacts->update(['position' => 2]);
    $params = in_array($action, ['blocks.duplicate', 'blocks.destroy'], true) ? [...$scope, $table] : $scope;
    $before = $report->fresh()->revision();

    $this->json($method, route('agreements.report-builder.'.$action, $params), [
        'setup' => $setup,
        'type' => 'strengths',
        'block_ids' => [$contacts->id, $table->id],
    ])->assertConflict()->assertExactJson([
        'message' => 'The section list changed. Refresh it first.',
        'conflict' => true,
        'list' => true,
    ]);

    expect($report->fresh()->revision())->toBe($before);
})->with($listWrites);

it('keeps a removed section available until list refresh and returns 409 for a second removal', function () {
    [$agreement, $report, $contacts] = liveReport();
    $scope = [$agreement, $report, $contacts];
    $payload = ['setup' => $this->actingAs(createSystemAdmin())
        ->postJson(route('agreements.report-builder.preview', [$agreement, $report]))->assertOk()->json('setup')];
    $contacts->delete();

    $this->postJson(route('agreements.report-builder.blocks.edit', $scope), $payload)->assertOk()->assertSee('Original contacts');
    $this->deleteJson(route('agreements.report-builder.blocks.destroy', $scope), $payload)->assertConflict()->assertJsonPath('list', true);
    $this->postJson(route('agreements.report-builder.blocks.duplicate', $scope), $payload)->assertConflict()->assertJsonPath('list', true);
    $this->postJson(route('agreements.report-builder.preview', [$agreement, $report]), $payload + ['refresh' => [$contacts->id]])
        ->assertOk()->assertJsonPath('waiting.list.removed.0.id', $contacts->id)->assertSee('Original contacts');
});

it('saves a visible section while additions and settings wait, but returns 404 for a section outside the setup', function () {
    [$agreement, $report, $contacts] = liveReport();
    $scope = [$agreement, $report];
    $setup = $this->actingAs(createSystemAdmin())->postJson(route('agreements.report-builder.preview', $scope))->assertOk()->json('setup');
    $added = ReportBlock::factory()->for($report)->create(['type' => 'strengths']);
    $report->forceFill(['title' => 'Pending title', 'version' => 2])->save();
    $payload = ['setup' => $setup, 'version' => 1, 'config' => ['heading' => 'My contacts']];

    $this->putJson(route('agreements.report-builder.blocks.update', [...$scope, $added]), $payload)->assertNotFound();
    expect($added->fresh()->version)->toBe(1);

    $response = $this->putJson(route('agreements.report-builder.blocks.update', [...$scope, $contacts]), $payload)
        ->assertOk()->assertJsonPath('waiting.settings', true)->assertJsonPath('waiting.sections', [])
        ->assertJsonPath('waiting.list.added', ['Strengths'])->assertJsonPath('settings.version', 1);
    expect($response->json('canvas_html'))->toContain('My contacts', 'Quarterly report')->not->toContain($added->id, 'Pending title')
        ->and($contacts->fresh()->config['heading'])->toBe('My contacts');
});

it('opens the old form and rejects a stale save with 409 until just that section is refreshed', function () {
    [$agreement, $report, $contacts, $table] = liveReport();
    $scope = [$agreement, $report];
    $preview = route('agreements.report-builder.preview', $scope);
    $first = $this->actingAs(createSystemAdmin())->postJson($preview)->assertOk();
    $payload = ['setup' => $first->json('setup')];
    $contacts->forceFill(['config' => ['heading' => 'New contacts'], 'version' => 2])->save();
    $table->forceFill(['config' => ['heading' => 'New table'], 'version' => 2])->save();

    $this->postJson(route('agreements.report-builder.blocks.edit', [...$scope, $contacts]), $payload)
        ->assertOk()->assertJsonPath('version', 1)->assertSee('Original contacts')->assertDontSee('New contacts')->assertDontSee('New table');
    $this->putJson(route('agreements.report-builder.blocks.update', [...$scope, $contacts]), $payload + [
        'version' => 1, 'config' => ['heading' => 'Stale'],
    ])->assertConflict()->assertJsonPath('conflict', true)->assertJsonMissingPath('list');
    expect($contacts->fresh()->config['heading'])->toBe('New contacts');

    $held = $this->postJson($preview, $payload + ['known' => $first->json('stamp'), 'active_block_id' => $contacts->id])
        ->assertOk()->assertJsonPath('editor.version', 1)->assertJsonPath('waiting.sections', [$contacts->id, $table->id]);
    $refresh = $this->postJson($preview, [
        'setup' => $held->json('setup'), 'refresh' => [$contacts->id], 'active_block_id' => $contacts->id,
    ])->assertOk()->assertJsonPath('editor.version', 2)->assertJsonPath('waiting.sections', [$table->id]);
    expect($refresh->json('canvas_html'))->toContain('New contacts', 'Original table')->not->toContain('New table');
    $this->postJson($preview, ['setup' => $refresh->json('setup'), 'refresh' => ['all']])
        ->assertOk()->assertJsonPath('waiting.sections', [])->assertSee('New table');
});

it('takes list and settings changes separately while keeping a pending section edit', function (bool $reorder) {
    [$agreement, $report, $contacts, $table] = liveReport();
    $removed = ReportBlock::factory()->for($report)->create(['type' => 'strengths', 'config' => ['heading' => 'Leaving']]);
    $preview = route('agreements.report-builder.preview', [$agreement, $report]);
    $setup = $this->actingAs(createSystemAdmin())->postJson($preview)->assertOk()->json('setup');
    $removed->delete();
    $contacts->forceFill(['config' => ['heading' => 'Pending edit'], 'version' => 2, 'position' => $reorder ? 2 : 0])->save();
    $added = ReportBlock::factory()->for($report)->create(['type' => 'contact_details']);
    $report->forceFill(['version' => 2, 'title' => 'Changed title', 'period_end' => null, 'settings_json' => ['exclude_cancelled' => false]])->save();

    $held = $this->postJson($preview, ['setup' => $setup])->assertOk()
        ->assertJsonPath('waiting.settings', true)->assertJsonPath('settings.title', 'Quarterly report')
        ->assertJsonPath('waiting.list.added', ['Contact Details'])
        ->assertJsonPath('waiting.list.removed', [['id' => $removed->id, 'name' => 'Leaving']])
        ->assertJsonPath('waiting.list.reordered', $reorder);
    expect($held->json('canvas_html'))->toContain('Quarterly report', 'Leaving')->not->toContain('Changed title', $added->id);

    $list = $this->postJson($preview, ['setup' => $held->json('setup'), 'refresh' => ['list']])->assertOk()
        ->assertJsonPath('waiting.list', null)->assertJsonPath('waiting.settings', true)->assertJsonPath('waiting.sections', [$contacts->id]);
    expect($list->json('canvas_html'))->toContain('Original contacts', $added->id)->not->toContain('Leaving', 'Pending edit')
        ->and(array_keys($list->json('fingerprints')))->toBe($reorder ? [$table->id, $contacts->id, $added->id] : [$contacts->id, $table->id, $added->id]);

    $settings = $this->postJson($preview, ['setup' => $list->json('setup'), 'refresh' => ['settings']])->assertOk()
        ->assertJsonPath('waiting.settings', false)->assertJsonPath('waiting.sections', [$contacts->id])
        ->assertJsonPath('settings.version', 2)->assertJsonPath('settings.title', 'Changed title')
        ->assertJsonPath('settings.period_start', '2026-05-01')->assertJsonPath('settings.period_end', '')
        ->assertJsonPath('settings.include_cancelled', true)->assertJsonPath('settings.include_internal_only', false)
        ->assertJsonPath('settings.include_not_yet_complete', false);
    expect($settings->json('canvas_html'))->toContain('Changed title', 'Original contacts')->not->toContain('Pending edit');
})->with(['relative order changed' => true, 'same relative order' => false]);

it('keeps fingerprints stable through unsaved drafts and the author’s own reorder', function () {
    [$agreement, $report, $contacts, $table] = liveReport();
    $scope = [$agreement, $report];
    $preview = route('agreements.report-builder.preview', $scope);
    $first = $this->actingAs(createSystemAdmin())->postJson($preview)->assertOk();
    $draft = [
        'setup' => $first->json('setup'),
        'drafts' => json_encode([$contacts->id => 'config[heading]=Draft+heading']),
    ];

    $drawn = $this->postJson($preview, $draft + ['known' => $first->json('stamp')])->assertOk()->assertSee('Draft heading')
        ->assertJsonPath('fingerprints', $first->json('fingerprints'));
    $this->postJson($preview, $draft + ['known' => $drawn->json('stamp')])->assertOk()->assertJsonPath('unchanged', true);
    $moved = $this->postJson(route('agreements.report-builder.blocks.reorder', $scope), $draft + [
        'block_ids' => [$table->id, $contacts->id],
    ])->assertOk()->assertJsonPath('waiting.list', null)->assertJsonPath('waiting.sections', [])->assertJsonPath('waiting.settings', false);
    expect($moved->json('fingerprints'))->toEqual($first->json('fingerprints'))
        ->and($moved->json('stamp'))->not->toBe($drawn->json('stamp'))
        ->and($report->fresh()->blocks->modelKeys())->toBe([$table->id, $contacts->id]);

    $saved = $this->putJson(route('agreements.report-builder.blocks.update', [...$scope, $contacts]), [
        'setup' => $moved->json('setup'), 'version' => 1, 'config' => ['heading' => 'My saved heading'],
    ])->assertOk()->assertJsonPath('version', 2)->assertJsonPath('waiting.sections', []);
    $this->postJson($preview, ['setup' => $saved->json('setup')])->assertOk()
        ->assertJsonPath('waiting.sections', [])->assertSee('My saved heading')->assertDontSee('Draft heading');
});

it('duplicates the held section with any local draft applied', function (?string $draft, string $expected) {
    [$agreement, $report, , $table] = liveReport();
    $scope = [$agreement, $report];
    $setup = $this->actingAs(createSystemAdmin())->postJson(route('agreements.report-builder.preview', $scope))->assertOk()->json('setup');
    $table->forceFill(['config' => ['heading' => 'Other version'], 'version' => 2])->save();

    $response = $this->postJson(route('agreements.report-builder.blocks.duplicate', [...$scope, $table]), [
        'setup' => $setup, 'drafts' => json_encode([$table->id => $draft]),
    ])->assertOk()->assertJsonPath('waiting.sections', [$table->id])->assertJsonPath('waiting.list', null);

    expect($report->blocks()->findOrFail($response->json('block_id'))->config['heading'])->toBe($expected)
        ->and($table->fresh()->config['heading'])->toBe('Other version');
})->with([
    'no draft' => [null, 'Original table'],
    'local draft' => ['config[heading]=My+draft', 'My draft'],
]);

it('falls back to the saved report for a tampered or foreign setup', function () {
    [$agreement, $report, $contacts] = liveReport();
    $preview = route('agreements.report-builder.preview', [$agreement, $report]);
    $setup = $this->actingAs(createSystemAdmin())->postJson($preview)->assertOk()->json('setup');
    $other = reportForAgreement($agreement, ['title' => 'Other report']);
    $foreign = $this->postJson(route('agreements.report-builder.preview', [$agreement, $other]))->assertOk()->json('setup');
    $contacts->forceFill(['version' => 2, 'config' => ['heading' => 'Latest contacts']])->save();

    foreach (['broken'.substr($setup, 6), $foreign] as $invalid) {
        $response = $this->postJson($preview, ['setup' => $invalid])->assertOk()->assertJsonPath('waiting.sections', []);
        expect($response->json('canvas_html'))->toContain('Latest contacts')->not->toContain('Original contacts', 'Other report');
    }
});

it('answers unchanged only until the saved report changes again, also while an edit is waiting', function (Closure $first, Closure $next, int $waitingSections) {
    [$agreement, $report, $contacts, $table] = liveReport();
    $preview = route('agreements.report-builder.preview', [$agreement, $report]);
    $setup = $this->actingAs(createSystemAdmin())->postJson($preview)->assertOk()->json('setup');
    $first($report, $contacts, $table);
    $seen = $this->postJson($preview, ['setup' => $setup])->assertOk()->assertJsonMissingPath('unchanged');
    $poll = ['setup' => $setup, 'known' => $seen->json('stamp')];

    $this->postJson($preview, $poll)->assertOk()
        ->assertExactJson(['unchanged' => true, 'stamp' => $seen->json('stamp'), 'log' => $seen->json('log')]);

    $next($report, $contacts, $table);
    $this->postJson($preview, $poll)->assertOk()
        ->assertJsonMissingPath('unchanged')
        ->assertJsonPath('waiting.sections', array_slice([$contacts->id, $table->id], 0, $waitingSections));

    // A refresh takes what is saved now, not the version that was first reported.
    $this->postJson($preview, ['setup' => $setup, 'refresh' => ['all']])->assertOk()
        ->assertJsonPath('waiting', ['sections' => [], 'list' => null, 'settings' => false])
        ->assertSee('Newest')->assertDontSee('Newer');
})->with([
    'the waiting section is saved again' => [
        fn (Report $report, ReportBlock $contacts, ReportBlock $table) => $contacts->forceFill(['version' => 2, 'config' => ['heading' => 'Newer']])->save(),
        fn (Report $report, ReportBlock $contacts, ReportBlock $table) => $contacts->forceFill(['version' => 3, 'config' => ['heading' => 'Newest']])->save(),
        1,
    ],
    'another section is saved too' => [
        fn (Report $report, ReportBlock $contacts, ReportBlock $table) => $contacts->forceFill(['version' => 2, 'config' => ['heading' => 'Waiting contacts']])->save(),
        fn (Report $report, ReportBlock $contacts, ReportBlock $table) => $table->forceFill(['version' => 2, 'config' => ['heading' => 'Newest']])->save(),
        2,
    ],
    'the waiting settings are saved again' => [
        fn (Report $report, ReportBlock $contacts, ReportBlock $table) => $report->forceFill(['version' => 2, 'title' => 'Newer'])->save(),
        fn (Report $report, ReportBlock $contacts, ReportBlock $table) => $report->forceFill(['version' => 3, 'title' => 'Newest'])->save(),
        0,
    ],
]);

it('works out an unchanged section once while another one is outdated', function () {
    [$agreement, $report] = liveReport();
    $notes = ReportBlock::factory()->for($report)->create(['type' => 'strengths', 'config' => ['heading' => 'Original notes']]);
    $preview = route('agreements.report-builder.preview', [$agreement, $report]);
    $setup = $this->actingAs(createSystemAdmin())->postJson($preview)->assertOk()->json('setup');
    $activityQueries = 0;
    DB::listen(function (QueryExecuted $query) use (&$activityQueries): void {
        $activityQueries += str_contains($query->sql, 'engagement_date') ? 1 : 0;
    });
    $this->postJson($preview, ['setup' => $setup])->assertOk()->assertJsonPath('waiting.sections', []);
    $current = $activityQueries;
    $activityQueries = 0;
    $notes->forceFill(['version' => 2, 'config' => ['heading' => 'Newest notes']])->save();

    $held = $this->postJson($preview, ['setup' => $setup])->assertOk()->assertJsonPath('waiting.sections', [$notes->id]);

    expect($current)->toBeGreaterThan(0)
        ->and($activityQueries)->toBe($current)
        ->and($held->json('canvas_html'))->toContain('Original notes')->not->toContain('Newest notes')
        ->and($held->json('waiting.list'))->toBeNull();
});

it('checks and exports the newest sections even when the canvas still shows an older version', function () {
    Storage::fake();
    [$agreement, $report, $contacts, $table] = liveReport();
    $scope = [$agreement, $report];
    $preview = route('agreements.report-builder.preview', $scope);
    $setup = $this->actingAs(createSystemAdmin())->postJson($preview)->assertOk()->json('setup');
    $contacts->forceFill(['version' => 2, 'config' => ['heading' => 'Newest contacts']])->save();
    $revision = $report->fresh()->revision();

    $drafts = json_encode([$contacts->id => 'config[heading]=Stale+draft', $table->id => 'config[heading]=Current+draft']);
    $check = $this->postJson($preview, ['setup' => $setup, 'drafts' => $drafts])->assertOk();
    expect($check->json('canvas_html'))->toContain('Stale draft', 'Current draft')->not->toContain('Newest contacts')
        ->and($check->json('export_html'))->toContain('1. Newest contacts', '2. Current draft', 'name="revision" value="'.$revision.'"')
        ->not->toContain('Stale draft');

    $export = $this->post(route('agreements.report-builder.export', $scope), ['setup' => $setup, 'revision' => $revision]);
    $export->assertOk()->assertDownload();
    $request = ReportRequest::query()->sole();
    Storage::assertExists($request->file_path);
    expect($export->streamedContent())->toStartWith('%PDF')
        ->and($request->snapshot_json['blocks'][0]['config']['heading'])->toBe('Newest contacts')
        ->and($request->snapshot_json['blocks'][1]['config']['heading'])->toBe('Original table');
});
