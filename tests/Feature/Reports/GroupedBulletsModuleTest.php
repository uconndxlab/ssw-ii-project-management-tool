<?php

use App\Models\Activity;
use App\Models\Agreement;
use App\Models\Program;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use Illuminate\Support\ViewErrorBag;

beforeEach(function () {
    view()->share('errors', new ViewErrorBag);
});

it('cleans grouped bullet lines and drops a program that is not on the agreement', function () {
    $agreement = Agreement::factory()->create();
    $program = Program::factory()->create(['name' => 'Foster Program']);
    $linked = Program::factory()->create(['name' => 'Linked Program']);
    $outsider = Program::factory()->create(['name' => 'Outsider Program']);
    $agreement->programs()->attach($program);
    $activity = Activity::factory()->hasAttached($agreement)->create();
    $activity->programs()->attach($linked);
    $report = reportForAgreement($agreement);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('strengths');

    $clean = $module->sanitizeConfig([
        'heading' => '  Notes ',
        'groups' => [
            ['label' => '   ', 'items' => ['Kept bullet']],
            [
                'key' => 'system',
                'label' => ' System ',
                'program_id' => 'abc',
                'items' => ['  Clear ', ' ', 'Also clear'],
            ],
            [
                'label' => '   ',
                'program_id' => (string) $program->id,
                'items' => ['Visit'],
            ],
            [
                'label' => 'Outsider Program',
                'program_id' => $outsider->id,
                'items' => ['Nope'],
            ],
        ],
    ], $context);

    expect($clean['heading'])->toBe('Notes');
    expect($clean['groups'])->toHaveCount(4);
    expect($clean['groups'][0]['label'])->toBe('System');
    expect($clean['groups'][0]['items'])->toBe(['Kept bullet']);
    expect($clean['groups'][1]['program_id'])->toBeNull();
    expect($clean['groups'][1]['items'])->toBe(['Clear', 'Also clear']);
    expect($clean['groups'][2]['key'])->toBe('program-'.$program->id);
    expect($clean['groups'][2]['label'])->toBe('Foster Program');
    expect($clean['groups'][2]['program_id'])->toBe($program->id);
    expect($clean['groups'][3]['program_id'])->toBeNull();
    expect($clean['groups'][3]['label'])->toBe('Outsider Program');
    expect($module->sanitizeConfig([], $context)['groups'][0]['key'])->toBe('system');
    expect($module->sanitizeConfig(['heading' => 'Strengths'], $context)['heading'])->toBe('');

    $data = $module->resolveData($clean, $context);

    expect($data['has_any_items'])->toBeTrue();
    expect($data['available_programs']->pluck('name')->all())->toBe(['Foster Program', 'Linked Program']);

    $actions = app(ReportModuleRegistry::class)->get('action_items');
    $actionClean = $actions->sanitizeConfig([
        'groups' => [
            ['label' => 'System', 'items' => "Call the site\n\nSend the note"],
        ],
    ], $context);

    expect($actionClean['heading'])->toBe('');
    expect($actionClean['groups'][0]['items'])->toBe(['Call the site', 'Send the note']);
    expect($actions->resolveData($actionClean, $context)['heading'])->toBe('Action Items');
});

it('renders strengths and action items on separate pages and skips a blank group', function () {
    $agreement = Agreement::factory()->create();
    $report = reportForAgreement($agreement, ['title' => 'Notes']);
    $registry = app(ReportModuleRegistry::class);
    $strengths = $registry->get('strengths');
    $actions = $registry->get('action_items');
    $context = ReportContext::fromReport($report, true);
    $previewContext = ReportContext::fromReport($report, false);
    $config = [
        'groups' => [
            ['key' => 'system', 'label' => 'System', 'program_id' => null, 'items' => ['Families are engaged']],
            ['key' => 'unused', 'label' => 'Unused Group', 'program_id' => null, 'items' => []],
        ],
    ];

    $preview = view($strengths->printView(), [
        'block' => ['data' => $strengths->resolveData($config, $previewContext)],
        'report' => $report,
    ])->render();
    $pdf = view($strengths->printView(), [
        'block' => ['data' => $strengths->resolveData($config, $context)],
        'report' => $report,
    ])->render();
    $emptyPreview = view($actions->printView(), [
        'block' => ['data' => $actions->resolveData([], $previewContext)],
        'report' => $report,
    ])->render();
    $emptyPdf = view($actions->printView(), [
        'block' => ['data' => $actions->resolveData([], $context)],
        'report' => $report,
    ])->render();
    $namedOnly = view($strengths->printView(), [
        'block' => ['data' => $strengths->resolveData([
            'groups' => [
                ['key' => 'focus', 'label' => 'FOCUS', 'program_id' => null, 'items' => ['Family partners helped']],
            ],
        ], $context)],
        'report' => $report,
    ])->render();
    $bothGroups = view($actions->printView(), [
        'block' => ['data' => $actions->resolveData([
            'groups' => [
                ['key' => 'system', 'label' => 'System', 'program_id' => null, 'items' => ['Call the site']],
                ['key' => 'focus', 'label' => 'FOCUS', 'program_id' => null, 'items' => ['Send the note']],
            ],
        ], $context)],
        'report' => $report,
    ])->render();

    expect($preview)->toContain('Families are engaged')->not->toContain('Unused Group')->not->toContain('bullet-pair');
    expect($pdf)->toContain('Families are engaged')
        ->not->toContain('Unused Group')
        ->not->toContain('bullet-pair')
        ->not->toContain('<h3');
    expect($emptyPreview)->toContain('Add action items for each group.');
    expect($emptyPdf)->not->toContain('Add action items for each group.')->not->toContain('>System<');
    expect($namedOnly)->toContain('group-heading')->toContain('FOCUS');
    expect($bothGroups)->toContain('>System<')->toContain('>FOCUS<')->toContain('Call the site');
    expect(substr_count($bothGroups, 'data-page-flow'))->toBe(1);
    expect(substr_count($bothGroups, 'data-page-continued'))->toBe(1);
    expect(substr_count($bothGroups, 'data-page-set'))->toBe(2);
    expect(substr_count($bothGroups, '<li>'))->toBe(2);
    expect($bothGroups)->toContain('data-keep-with-next');
});
