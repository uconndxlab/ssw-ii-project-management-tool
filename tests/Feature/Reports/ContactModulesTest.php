<?php

use App\Models\ActivityLoggingFieldAnswer;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\AgreementDeliverable;
use App\Models\ContactFamily;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\Program;
use App\Models\SubActivity;
use App\Models\User;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportModuleRegistry;
use App\Support\Reports\ReportPagePacker;
use App\Support\Reports\ReportPdfRenderer;
use Illuminate\Support\ViewErrorBag;

beforeEach(function () {
    view()->share('errors', new ViewErrorBag);
});

it('cross-tabulates provider contacts, cancellations, end dates, and totals', function () {
    $agreement = Agreement::factory()->create();
    $coaching = ActivityType::factory()->create(['name' => 'Coaching Session']);
    $email = ActivityType::factory()->create(['name' => 'Email Contacts']);
    $meeting = ActivityType::factory()->create(['name' => 'Organization Meeting']);
    $workshop = ActivityType::factory()->create(['name' => 'Workshop']);
    $alpha = Organization::factory()->create(['name' => 'Alpha Clinic']);
    $beta = Organization::factory()->create(['name' => 'Beta House']);
    $gamma = Organization::factory()->create(['name' => 'Gamma Quiet']);
    $delta = Organization::factory()->create(['name' => 'Delta Outreach']);
    foreach ([$alpha, $beta, $gamma] as $organization) {
        $agreement->organizations()->attach($organization->id, ['payor_source' => false, 'recipient' => false]);
    }

    reportActivity($agreement, $coaching, '2026-02-01', [$alpha->id], ['completion_count' => 4]);
    reportActivity($agreement, $coaching, '2026-03-01', [$alpha->id]);
    reportActivity($agreement, $email, '2026-02-02', [$alpha->id, $beta->id], ['completion_count' => 8]);
    reportActivity($agreement, $coaching, '2026-04-01', [$alpha->id], ['cancelled' => true]);
    reportActivity($agreement, $workshop, '2026-04-15', [$alpha->id], ['cancelled' => true]);
    reportActivity($agreement, $meeting, '2026-05-01', [$beta->id]);
    reportActivity($agreement, $email, '2026-05-20', [$delta->id]);
    reportActivity($agreement, $coaching, '2026-05-21', []);
    reportActivity($agreement, $coaching, '2025-12-01', [$alpha->id]);

    $report = reportForAgreement($agreement, ['period_start' => '2026-01-01', 'period_end' => '2026-06-30'], annualDefaults: true);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('contacts_by_provider');
    $defaults = $module->defaultConfig($context);

    expect($defaults['activity_type_ids'])->toBe([$coaching->id, $email->id, $meeting->id, $workshop->id]);
    expect($defaults['include_cancelled_column'])->toBeTrue();
    expect($defaults['cancelled_column_label'])->toBe('');
    expect($defaults['show_end_date_column'])->toBeFalse();
    expect($defaults['include_empty_organizations'])->toBeTrue();
    expect($module->resolveData(['cancelled_column_label' => '  '], $context)['cancelled_column_label'])->toBe('Cancelled');

    $config = $module->sanitizeConfig([
        'activity_type_ids' => [$email->id, $coaching->id],
        'include_cancelled_column' => true,
        'cancelled_column_label' => 'Called off',
        'show_end_date_column' => true,
        'end_date_column_sublabel' => 'No longer coaching',
        'organization_end_dates' => [
            $alpha->id => '',
            $beta->id => '2026-08-15',
            $delta->id => '2026-02-30',
            'nope' => '2026-04-01',
        ],
        'include_empty_organizations' => false,
    ], $context);
    $data = $module->resolveData($config, $context);

    expect($config['activity_type_ids'])->toBe([$email->id, $coaching->id]);
    expect($config['organization_end_dates'])->toBe([$beta->id => '2026-08-15']);
    expect($config['end_date_column_sublabel'])->toBe('');
    expect(collect($data['columns'])->pluck('name')->all())->toBe(['Coaching Session', 'Email Contacts']);
    expect(collect($data['available_activity_types'])->pluck('name')->all())->toContain('Workshop');
    expect(collect($data['rows'])->pluck('name')->all())->toBe(['Alpha Clinic', 'Beta House', 'Delta Outreach']);
    expect(collect($data['rows'])->firstWhere('name', 'Alpha Clinic'))->toMatchArray([
        'counts' => [$coaching->id => 2, $email->id => 1],
        'cancelled' => 2,
        'end_date' => '',
    ]);
    expect(collect($data['rows'])->firstWhere('name', 'Beta House')['counts'])->toBe([
        $coaching->id => 0,
        $email->id => 1,
    ]);
    expect(collect($data['rows'])->firstWhere('name', 'Delta Outreach')['counts'][$email->id])->toBe(1);
    expect($data['column_totals'])->toBe([$coaching->id => 2, $email->id => 3]);
    expect($data['cancelled_total'])->toBe(2);

    $withEmpty = $module->resolveData([
        'activity_type_ids' => [$coaching->id, $email->id],
        'include_empty_organizations' => true,
        'include_cancelled_column' => true,
    ], $context);

    expect(collect($withEmpty['rows'])->pluck('name')->all())->toBe([
        'Alpha Clinic',
        'Beta House',
        'Delta Outreach',
        'Gamma Quiet',
    ]);
    expect($withEmpty['column_totals'])->toBe($data['column_totals']);

    $all = $module->resolveData($defaults, $context);

    expect(collect($all['columns'])->pluck('name')->all())->toBe([
        'Coaching Session',
        'Email Contacts',
        'Organization Meeting',
        'Workshop',
    ]);
    expect($all['column_totals'][$workshop->id])->toBe(0);
    expect(collect($all['rows'])->firstWhere('name', 'Beta House')['counts'][$meeting->id])->toBe(1);

    $html = view($module->printView(), ['block' => ['data' => $data], 'report' => $report])->render();

    expect($html)->toContain('Called off', 'Aug 15, 2026', 'No longer coaching', 'Alpha Clinic');
    $editor = view($module->editorView(), ['block' => ['id' => 'providers', 'module' => $module, 'config' => $config, 'data' => $data, 'issues' => []]])->render();
    expect($editor)->toContain('type="date" name="config[organization_end_dates]['.$beta->id.']" value="2026-08-15"')
        ->toContain('2 of 4');
    expect($module->orientation())->toBe('portrait');
    expect($module->icon())->toBe('bi-building');
});

it('shows the program model by default and can hide it', function () {
    $agreement = Agreement::factory()->create();
    $harbor = Program::factory()->create(['name' => 'Harbor Program']);
    $inland = Program::factory()->create(['name' => 'Inland']);
    $agreement->programs()->attach($harbor);
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    $sub = SubActivity::factory()->create(['name' => 'Home visit', 'activity_type_id' => $type->id]);
    $north = Organization::factory()->create(['name' => 'North Clinic']);
    $south = Organization::factory()->create(['name' => 'South Clinic']);
    $activity = reportActivity($agreement, $type, '2026-05-12', [$south->id, $north->id], ['sub_activity_id' => $sub->id]);
    $activity->programs()->attach([$harbor->id]);
    $deliverable = AgreementDeliverable::factory()->for($agreement)->completionByContact()->create([
        'program_id' => $harbor->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
    ]);
    reportContribution($agreement, $deliverable, $activity);
    $other = Agreement::factory()->create();
    $elsewhere = Program::factory()->create(['name' => 'Elsewhere']);
    $otherDeliverable = AgreementDeliverable::factory()->for($other)->completionByContact()->create([
        'program_id' => $elsewhere->id,
        'activity_type_id' => $type->id,
        'contact_family_id' => $family->id,
    ]);
    reportContribution($other, $otherDeliverable, $activity);
    reportActivity($agreement, $type, '2026-06-01', []);
    reportActivity($agreement, $type, '2025-12-31', [])->programs()->attach($inland);

    $report = reportForAgreement($agreement, annualDefaults: true);
    $module = app(ReportModuleRegistry::class)->get('contact_list');
    $context = ReportContext::fromReport($report);

    expect($module->defaultConfig($context)['show_model_column'])->toBeTrue();
    expect($module->sanitizeConfig(['show_model_column' => 'nope'], $context)['show_model_column'])->toBeTrue();
    expect($module->sanitizeConfig(['show_model_column' => '0'], $context)['show_model_column'])->toBeFalse();
    $single = $module->resolveData([], $context);
    expect($single['show_model'])->toBeTrue();
    expect($module->orientation())->toBe('portrait');
    expect($module->icon())->toBe('bi-table');

    expect($single['rows'][0])->toMatchArray([
        'date' => 'May 12, 2026',
        'deliverable' => 'Coaching (Harbor Program)',
        'contact' => 'Coaching › Home visit',
        'organizations' => 'North Clinic, South Clinic',
    ]);
    expect($single['rows'][0]['deliverable'])->not->toContain('Elsewhere');
    expect($single['rows'][1])->toMatchArray([
        'date' => 'Jun 1, 2026',
        'deliverable' => 'Families',
        'contact' => 'Coaching',
        'organizations' => '',
    ]);

    $activity->programs()->attach($inland);
    $shown = $module->resolveData([], $context);

    expect($shown['show_model'])->toBeTrue();
    expect($shown['rows'][0]['model'])->toBe('Harbor Program, Inland');

    $hidden = $module->resolveData(['show_organizations' => false, 'show_model_column' => false], $context);
    $html = view($module->printView(), ['block' => ['data' => $hidden], 'report' => $report])->render();

    expect($hidden['show_model'])->toBeFalse();
    expect($hidden['show_organizations'])->toBeFalse();
    expect($hidden)->not->toHaveKey('pages');
    expect(round(array_sum($hidden['column_widths']), 2))->toEqual(ReportPagePacker::contentWidth());
    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, 'data-page-continued'))->toBe(1);
    expect(substr_count($html, '<tbody>'))->toBe(count($hidden['rows']));
    expect($html)->toContain('Coaching (Harbor Program)')
        ->toContain('Contact List')
        ->not->toContain('>Organizations<')
        ->not->toContain('>Model<')
        ->not->toContain('1 of');
});

it('prints only the contact list columns that are switched on', function (array $config, array $columns, bool $hasActivity) {
    $agreement = Agreement::factory()->create();
    if ($hasActivity) {
        reportActivity($agreement, ActivityType::factory()->create(), '2026-05-04', []);
    }
    $module = app(ReportModuleRegistry::class)->get('contact_list');

    $data = $module->resolveData($config, ReportContext::fromReport(reportForAgreement($agreement, annualDefaults: true)));
    $html = view($module->printView(), ['block' => ['data' => $data]])->render();

    expect(array_keys($data['column_widths']))->toBe($columns);
    expect(round(array_sum($data['column_widths']), 2))->toEqual(ReportPagePacker::contentWidth());
    expect(substr_count($html, '<th style'))->toBe($hasActivity ? count($columns) : 0);
    expect(substr_count($html, '<td>'))->toBe($hasActivity ? count($columns) : 0);
})->with([
    'no deliverable' => [['show_deliverable' => '0'], ['date', 'contact', 'organizations', 'model'], true],
    'no contact' => [['show_contact' => '0'], ['date', 'deliverable', 'organizations', 'model'], true],
    'date only' => [['show_deliverable' => '0', 'show_contact' => '0', 'show_organizations' => '0', 'show_model_column' => '0'], ['date'], true],
    'date only without activities' => [['show_deliverable' => '0', 'show_contact' => '0', 'show_organizations' => '0', 'show_model_column' => '0'], ['date'], false],
]);

it('titles contact detail entries with the lowest ticked level and puts its parents underneath', function (array $config, string $title, string $parents, bool $hasSubActivity = true) {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    $sub = SubActivity::factory()->create(['name' => 'Home visit', 'activity_type_id' => $type->id]);
    reportActivity($agreement, $type, '2026-05-04', [], ['sub_activity_id' => $hasSubActivity ? $sub->id : null]);

    $module = app(ReportModuleRegistry::class)->get('contact_details');
    $data = $module->resolveData($config, ReportContext::fromReport(reportForAgreement($agreement, annualDefaults: true)));
    $html = view($module->printView(), ['block' => ['data' => $data]])->render();

    expect($data['entries'][0]['title'])->toBe($title);
    expect($data['entries'][0]['parents'])->toBe($parents);
    expect($html)->toContain('<table class="detail-card" autosize="1">');
    expect(str_contains($html, '<span class="detail-parents">'.$parents.'</span>'))->toBe($parents !== '');
})->with([
    'saved before the settings existed' => [[], 'Home visit', 'Coaching'],
    'all levels' => [['show_family' => '1'], 'Home visit', 'Families › Coaching'],
    'all levels, activity without a sub-activity' => [['show_family' => '1'], 'Coaching', 'Families', false],
    'no type' => [['show_family' => '1', 'show_activity_type' => '0'], 'Home visit', 'Families'],
    'no sub-activity' => [['show_family' => '1', 'show_sub_activity' => '0'], 'Coaching', 'Families'],
    'family only' => [['show_family' => '1', 'show_activity_type' => '0', 'show_sub_activity' => '0'], 'Families', ''],
    'none' => [['show_activity_type' => '0', 'show_sub_activity' => '0'], '', ''],
]);

it('marks cancelled activities in the contact list only when the report includes them', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create();
    reportActivity($agreement, $type, '2026-05-04', []);
    reportActivity($agreement, $type, '2026-05-05', [], ['cancelled' => true]);
    $module = app(ReportModuleRegistry::class)->get('contact_list');
    $including = reportForAgreement($agreement, ['settings_json' => ['exclude_cancelled' => false]]);
    $context = ReportContext::fromReport($including);
    $render = fn (array $data): string => view($module->printView(), ['block' => ['data' => $data], 'report' => $including])->render();

    $marked = $module->resolveData([], $context);
    $unmarked = $module->resolveData(['mark_cancelled' => '0'], $context);
    $excluded = $module->resolveData([], ReportContext::fromReport(reportForAgreement($agreement)));

    expect(array_column($marked['rows'], 'cancelled'))->toBe([false, true]);
    expect($marked['includes_cancelled'])->toBeTrue();
    expect($render($marked))->toMatch('/May 5, 2026<br><span class="row-cancelled">&nbsp;Cancelled&nbsp;<\/span>/');
    expect(substr_count($render($marked), 'Cancelled'))->toBe(1);
    expect($unmarked['rows'])->toHaveCount(2);
    expect($render($unmarked))->not->toContain('Cancelled');
    expect($excluded['rows'])->toHaveCount(1);
    expect($excluded['includes_cancelled'])->toBeFalse();
});

it('matches attendee and summary fields and formats extra logging answers', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Coaching']);
    $sub = SubActivity::factory()->create(['name' => 'Home visit', 'activity_type_id' => $type->id]);
    $riley = User::factory()->create(['name' => 'Riley Staff']);
    $pat = User::factory()->create(['name' => 'Pat Participant']);
    $org = Organization::factory()->create(['name' => 'Harbor Clinic']);
    $activity = reportActivity($agreement, $type, '2026-05-04', [$org->id], [
        'user_id' => $riley->id,
        'sub_activity_id' => $sub->id,
    ]);
    $activity->participants()->attach([$pat->id, $riley->id]);

    $people = reportLoggingField($agreement, 'People present', 'external-attendees', 0);
    $session = reportLoggingField($agreement, 'Session attendees', 'session-attendees', 1);
    $summary = reportLoggingField($agreement, 'Visit summary', 'visit-summary', 2);
    $topic = reportLoggingField($agreement, 'Topic', 'topic', 3, [
        'field_type' => LoggingField::FIELD_TYPE_SELECT,
        'options_json' => [
            ['id' => 'coach', 'label' => 'Coaching'],
            ['id' => 'train', 'label' => 'Training'],
        ],
    ]);
    $modes = reportLoggingField($agreement, 'Modes', 'modes', 4, [
        'field_type' => LoggingField::FIELD_TYPE_MULTISELECT,
        'options_json' => [
            ['id' => 'in-person', 'label' => 'In person'],
            ['id' => 'virtual', 'label' => 'Virtual'],
        ],
    ]);
    $handout = reportLoggingField($agreement, 'Handout', 'handout', 5, ['field_type' => 'document']);
    $followUp = reportLoggingField($agreement, 'Follow up', 'follow-up', 6, ['field_type' => LoggingField::FIELD_TYPE_CHECKBOX]);
    $notes = reportLoggingField($agreement, 'Notes', 'notes', 8);
    $parking = LoggingField::factory()->create(['name' => 'Parking', 'slug' => 'parking', 'sort_order' => 7]);

    reportAnswer($activity, $people, 'Guest Coach');
    reportAnswer($activity, $summary, 'Harbor summary line');
    reportAnswer($activity, $topic, 'coach');
    ActivityLoggingFieldAnswer::factory()->multiselect(['virtual', 'in-person'])->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $modes->id,
        'context_type' => 'agreement',
        'context_id' => $agreement->id,
    ]);
    ActivityLoggingFieldAnswer::factory()->document('reports/agenda.pdf', 'agenda.pdf')->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $handout->id,
        'context_type' => 'agreement',
        'context_id' => $agreement->id,
    ]);
    ActivityLoggingFieldAnswer::factory()->boolean(true)->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $followUp->id,
        'context_type' => 'agreement',
        'context_id' => $agreement->id,
    ]);
    reportAnswer($activity, $notes, '   ');
    reportAnswer($activity, $parking, 'Lot B');

    $report = reportForAgreement($agreement, annualDefaults: true);
    $context = ReportContext::fromReport($report);
    $module = app(ReportModuleRegistry::class)->get('contact_details');
    $defaults = $module->defaultConfig($context);

    expect($defaults['attendees_field_id'])->toBe($people->id);
    expect($defaults['summary_field_id'])->toBe($summary->id);
    expect($defaults['extra_logging_field_ids'])->toBe([]);
    expect($defaults['attendees_field_id'])->not->toBe($session->id);
    expect($module->sanitizeConfig(['attendees_field_id' => ''], $context)['attendees_field_id'])->toBeNull();
    expect($module->icon())->toBe('bi-card-text');
    expect($module->orientation())->toBe('portrait');

    $data = $module->resolveData([
        'attendees_field_id' => $people->id,
        'summary_field_id' => $summary->id,
        'include_internal_staff_in_attendees' => true,
        'extra_logging_field_ids' => [$followUp->id, $topic->id, $notes->id, $modes->id, $handout->id],
    ], $context);

    expect(collect($data['available_logging_fields'])->pluck('name')->all())->toContain('Parking', 'People present');
    expect($data['entries'])->toHaveCount(1);
    expect($data['entries'][0])->toMatchArray([
        'date' => 'May 4, 2026',
        'title' => 'Home visit',
        'parents' => 'Coaching',
        'organizations' => 'Harbor Clinic',
        'attendees' => 'Riley Staff, Pat Participant, Guest Coach',
        'summary' => 'Harbor summary line',
    ]);
    expect($data['entries'][0]['extra_fields'])->toBe([
        ['label' => 'Topic', 'value' => 'Coaching'],
        ['label' => 'Modes', 'value' => 'Virtual, In person'],
        ['label' => 'Handout', 'value' => 'agenda.pdf'],
        ['label' => 'Follow up', 'value' => 'Yes'],
        ['label' => 'Notes', 'value' => '—'],
    ]);

    $withoutStaff = $module->resolveData([
        'attendees_field_id' => $people->id,
        'summary_field_id' => $summary->id,
        'include_internal_staff_in_attendees' => false,
    ], $context);

    expect($withoutStaff['entries'][0]['attendees'])->toBe('Guest Coach');
    expect($withoutStaff['entries'][0]['extra_fields'])->toBe([]);

    $html = view($module->printView(), ['block' => ['data' => $data], 'report' => $report])->render();

    expect($html)->toContain('Harbor summary line', 'agenda.pdf', 'Riley Staff, Pat Participant, Guest Coach', '>Notes</th>', '<td>—</td>');
});

it('prints only this agreement’s answers for an activity shared with another agreement', function () {
    $agreement = Agreement::factory()->create();
    $other = Agreement::factory()->create();
    $activity = reportActivity($agreement, ActivityType::factory()->create(), '2026-05-04', []);
    $activity->agreements()->attach($other);
    $summary = reportLoggingField($agreement, 'Visit summary', 'visit-summary', 1);
    foreach ([$agreement->id => 'Our summary', $other->id => 'Their summary'] as $agreementId => $text) {
        ActivityLoggingFieldAnswer::factory()->text($text)->create([
            'activity_id' => $activity->id,
            'logging_field_id' => $summary->id,
            'context_type' => 'agreement',
            'context_id' => $agreementId,
        ]);
    }

    // A field only the other agreement answered must not be offered (or picked as a default) here.
    $theirs = LoggingField::factory()->create(['name' => 'Another summary']);
    ActivityLoggingFieldAnswer::factory()->text('Not ours')->create([
        'activity_id' => $activity->id,
        'logging_field_id' => $theirs->id,
        'context_type' => 'agreement',
        'context_id' => $other->id,
    ]);

    $data = app(ReportModuleRegistry::class)->get('contact_details')
        ->resolveData(['summary_field_id' => $summary->id], ReportContext::fromReport(reportForAgreement($agreement, annualDefaults: true)));

    expect($data['entries'][0]['summary'])->toBe('Our summary');
    expect(array_column($data['available_logging_fields'], 'id'))->not->toContain($theirs->id);
});

it('reserves space for unanswered logging fields on each contact detail card', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Coaching']);
    $notes = reportLoggingField($agreement, 'Notes', 'notes', 1);
    $topic = reportLoggingField($agreement, 'Topic', 'topic', 2);
    foreach (range(1, 6) as $day) {
        reportActivity($agreement, $type, sprintf('2026-05-%02d', $day), []);
    }
    $context = ReportContext::fromReport(reportForAgreement($agreement, annualDefaults: true));
    $module = app(ReportModuleRegistry::class)->get('contact_details');

    $all = $module->sanitizeConfig(['extra_logging_field_ids' => [$notes->id, $topic->id]], $context);
    expect($all['extra_logging_field_ids'])->toBe([$notes->id, $topic->id]);
    $data = $module->resolveData($all, $context);

    $none = $module->resolveData(['extra_logging_field_ids' => []], $context);
    expect($none['entries'][0]['extra_fields'])->toBe([]);
    expect($module->sanitizeConfig(['extra_logging_field_ids' => [999999]], $context)['extra_logging_field_ids'])->toBe([]);
    $html = view($module->printView(), ['block' => ['data' => $none]])->render();
    expect($html)->not->toContain('No additional logging fields selected.');

    expect($data)->not->toHaveKey('pages');
    expect($data['entries'])->toHaveCount(6);
    expect($data['entries'][0]['extra_fields'])->toBe([
        ['label' => 'Notes', 'value' => '—'],
        ['label' => 'Topic', 'value' => '—'],
    ]);
    $filled = view($module->printView(), ['block' => ['data' => $data]])->render();
    expect(substr_count($filled, '>Notes</th>'))->toBe(6);
    expect(substr_count($filled, '>Topic</th>'))->toBe(6);
    expect(substr_count($filled, 'class="detail-card"'))->toBe(6);
    expect(substr_count($filled, 'data-page-flow'))->toBe(1);
});

it('renders every contact list row once inside one flow', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    $organization = Organization::factory()->create([
        'name' => 'Shenandoah Valley Regional Family Support and Training Collaborative',
    ]);
    foreach (range(1, 28) as $day) {
        reportActivity($agreement, $type, sprintf('2026-05-%02d', min($day, 28)), [$organization->id]);
    }

    $report = reportForAgreement($agreement, annualDefaults: true);
    $data = app(ReportModuleRegistry::class)->get('contact_list')->resolveData([], ReportContext::fromReport($report));
    $html = view('reports.modules.print.contact-list', [
        'block' => ['data' => $data],
        'report' => $report,
    ])->render();

    expect($data['rows'])->toHaveCount(28);
    expect($data)->not->toHaveKey('pages');
    expect(round(array_sum($data['column_widths']), 2))->toEqual(ReportPagePacker::contentWidth());
    expect(substr_count($html, '<tbody>'))->toBe(28);
    expect(substr_count($html, '<thead'))->toBe(1);
    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, 'data-page-continued'))->toBe(1);
    expect(substr_count($html, 'Shenandoah Valley Regional Family Support and Training Collaborative'))->toBe(28);
    expect($html)->toContain('data-page-set')
        ->toContain('Contact List (continued)');
});

it('fills contact list columns across the portrait content width', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    foreach (range(1, 25) as $day) {
        reportActivity($agreement, $type, sprintf('2026-05-%02d', $day), []);
    }

    $data = app(ReportModuleRegistry::class)->get('contact_list')
        ->resolveData([], ReportContext::fromReport(reportForAgreement($agreement, annualDefaults: true)));

    expect($data['rows'])->toHaveCount(25);
    expect(round(array_sum($data['column_widths']), 2))->toEqual(ReportPagePacker::contentWidth());
});

it('fills contact list columns to the portrait and landscape content widths', function () {
    $agreement = Agreement::factory()->create();
    $family = ContactFamily::factory()->create(['name' => 'Families']);
    $type = ActivityType::factory()->create(['name' => 'Coaching', 'contact_family_id' => $family->id]);
    foreach (range(1, 25) as $day) {
        reportActivity($agreement, $type, sprintf('2026-05-%02d', $day), []);
    }

    $portraitReport = reportForAgreement($agreement, annualDefaults: true);
    $landscapeReport = reportForAgreement($agreement, annualDefaults: true);
    $portraitReport->blocks()->createMany([
        ['type' => 'title_page', 'config' => []],
        ['type' => 'contact_list', 'config' => ['orientation' => 'portrait']],
    ]);
    $landscapeReport->blocks()->createMany([
        ['type' => 'title_page', 'config' => []],
        ['type' => 'contact_list', 'config' => ['orientation' => 'landscape']],
    ]);
    $renderer = app(ReportPdfRenderer::class);

    $portrait = collect($renderer->resolveBlocks($portraitReport))->firstWhere('type', 'contact_list');
    $landscape = collect($renderer->resolveBlocks($landscapeReport))->firstWhere('type', 'contact_list');

    expect($portrait['data']['rows'])->toHaveCount(25);
    expect($landscape['data']['rows'])->toHaveCount(25);
    expect(round(array_sum($portrait['data']['column_widths']), 2))->toEqual(ReportPagePacker::contentWidth());
    expect(round(array_sum($landscape['data']['column_widths']), 2))->toEqual(ReportPagePacker::contentWidth(true));
    expect(array_sum($landscape['data']['column_widths']))->toBeGreaterThan(array_sum($portrait['data']['column_widths']));
});

it('renders each contact detail entry once in the flow', function () {
    $agreement = Agreement::factory()->create();
    $type = ActivityType::factory()->create(['name' => 'Coaching']);
    $summary = reportLoggingField($agreement, 'Visit summary', 'visit-summary', 1);
    $paragraph = 'The visit covered the family goal, the coaching plan, and the next steps for the caregiver. ';
    foreach (range(1, 6) as $day) {
        $activity = reportActivity($agreement, $type, sprintf('2026-06-%02d', $day), []);
        reportAnswer($activity, $summary, str_repeat($paragraph, 8).'Entry '.$day.'.');
    }

    $report = reportForAgreement($agreement, annualDefaults: true);
    $module = app(ReportModuleRegistry::class)->get('contact_details');
    $data = $module->resolveData([
        'summary_field_id' => $summary->id,
    ], ReportContext::fromReport($report));
    $html = view($module->printView(), [
        'block' => ['data' => $data],
        'report' => $report,
    ])->render();

    expect($data['entries'])->toHaveCount(6);
    expect($data)->not->toHaveKey('pages');
    expect(substr_count($html, 'class="detail-card"'))->toBe(6);
    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, 'data-page-continued'))->toBe(1);
    expect($html)->toContain('Contact Details (continued)')
        ->toContain('Entry 1.')
        ->toContain('Entry 6.');
    $width = ReportPagePacker::contentWidth();
    expect($html)->toContain('width: '.ReportPagePacker::cellWidth($width * 0.22, 'detail-card').'mm')
        ->toContain('width: '.ReportPagePacker::cellWidth($width * 0.78, 'detail-card').'mm');
});

it('splits a wide provider matrix into bands that repeat the provider column', function () {
    $agreement = Agreement::factory()->create();
    $organization = Organization::factory()->create(['name' => 'Band Clinic']);
    $agreement->organizations()->attach($organization->id, ['payor_source' => false, 'recipient' => false]);
    $types = ActivityType::factory()->count(20)->create();
    foreach ($types as $type) {
        reportActivity($agreement, $type, '2026-03-01', [$organization->id]);
    }

    $report = reportForAgreement($agreement, annualDefaults: true);
    $module = app(ReportModuleRegistry::class)->get('contacts_by_provider');
    $portraitContext = ReportContext::fromReport($report);
    $config = $module->defaultConfig($portraitContext);
    $portrait = $module->resolveData($config, $portraitContext);
    $landscape = $module->resolveData($config, $portraitContext->withOrientation('landscape'));

    expect(count($portrait['column_bands']))->toBeGreaterThan(1);
    expect(count($landscape['column_bands'][0]))->toBeGreaterThan(count($portrait['column_bands'][0]));
    expect(collect($portrait['column_bands'])->flatten(1)->where('cancelled', true))->toHaveCount(1);

    $html = view($module->printView(), [
        'block' => ['data' => $portrait, 'orientation' => 'portrait'],
        'report' => $report,
    ])->render();

    expect(substr_count($html, 'data-page-flow'))->toBe(1);
    expect(substr_count($html, 'data-page-continued'))->toBe(1);
    expect(substr_count($html, 'data-page-set'))->toBe(count($portrait['column_bands']));
    expect(substr_count($html, '>Provider<'))->toBe(count($portrait['column_bands']));
    expect(substr_count($html, 'class="matrix-gap"'))->toBe(count($portrait['column_bands']) - 1);
    expect(substr_count($html, '<tbody>'))->toBe(count($portrait['column_bands']) * (count($portrait['rows']) + 1));
    expect(substr_count($html, 'Band Clinic'))->toBe(count($portrait['column_bands']));
});
