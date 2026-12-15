<?php

namespace Database\Seeders;

use App\Enums\AccessProfile;
use App\Enums\CertificateEnrollmentStatus;
use App\Enums\CertificateRequirementKind;
use App\Enums\CertificateRequirementPhase;
use App\Enums\CertificateTagOutcome;
use App\Enums\CertificationDuty;
use App\Enums\PrivilegeCapability;
use App\Enums\PrivilegeScopeType;
use App\Enums\ProgramScopeMode;
use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Models\ActivityType;
use App\Models\Agreement;
use App\Models\Certificate;
use App\Models\CertificateRequirement;
use App\Models\CertificationCandidate;
use App\Models\CertificationInstrument;
use App\Models\ContactFamily;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\Program;
use App\Models\Project;
use App\Models\Report;
use App\Models\State;
use App\Models\User;
use App\Services\DeliverableContributionService;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportExportService;
use App\Support\Reports\ReportModuleRegistry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReportBuilderDemoSeeder extends Seeder
{
    private const AGREEMENT = 'West Virginia Wraparound & FOCUS — Report Demo';

    private const FULL_DRAFT = 'West Virginia Wraparound & FOCUS — 2026 Sample Report';

    private const PROVIDERS = [
        'Appalachian Family Services', 'Blue Ridge Youth & Family Center',
        'Kanawha Valley Wraparound Network', 'Mountain State Behavioral Health', 'Shenandoah Community Partners',
    ];

    private const TRAINING_DAYS = ['Wraparound 101' => 2.0, 'Wraparound 102' => 1.5, 'Coach Orientation Training' => 1.0];

    public function run(): void
    {
        DB::transaction(function (): void {
            // The state has a unique name. Lock it first so concurrent seeds cannot create two agreements.
            $state = State::query()->lockForUpdate()->firstOrCreate(['name' => 'West Virginia'], ['code' => 'WV']);
            $agreement = Agreement::query()->firstOrCreate(['name' => self::AGREEMENT], [
                'active' => true, 'program_scope_mode' => ProgramScopeMode::Specific,
                'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
                'extension_start_date' => '2027-01-01', 'extension_end_date' => '2027-04-30',
                'abstract' => 'Five West Virginia providers are building local capacity to lead family-driven wraparound teams. NWIC coaches support facilitator certification and practice observation. FOCUS partners work with agency leaders on referrals, family voice and transitions into community care.',
            ]);

            // One transaction owns the entire sample. Reuse it so edits made during a demo survive a rerun.
            if ($agreement->wasRecentlyCreated) {
                $actor = $this->actor();
                $draft = $this->populate($agreement, $state, $actor);
            } else {
                if ($agreement->reportRequests()->where('type', ReportType::AgreementReport)->exists()) {
                    return;
                }

                $draft = $agreement->reports()->where('title', self::FULL_DRAFT)->sole();
                $actor = $this->actor();
            }

            app(ReportExportService::class)->export($draft, $actor);
        });
    }

    private function actor(): User
    {
        $actor = User::query()->where('email', 'admin@example.com')->first()
            ?? User::query()->where('active', true)->where('access_profile', AccessProfile::AdminViewer)
                ->whereHas('privileges', fn ($query) => $query->where('capability', PrivilegeCapability::Admin)
                    ->where('scope_type', PrivilegeScopeType::System))->orderBy('id')->first();

        if ($actor !== null) {
            return $actor;
        }

        $actor = User::query()->create([
            'email' => 'report-demo-admin@example.test',
            'name' => 'Report Demo Administrator', 'active' => true,
            'access_profile' => AccessProfile::AdminViewer, 'password' => Str::random(64),
        ]);
        $actor->privileges()->create(['capability' => PrivilegeCapability::Admin, 'scope_type' => PrivilegeScopeType::System, 'scope_id' => null]);

        return $actor;
    }

    private function populate(Agreement $agreement, State $state, User $actor): Report
    {
        $programs = [];
        foreach (['NWIC', 'FOCUS'] as $name) {
            $program = Program::query()->firstOrCreate(['name' => $name], ['active' => true]);
            if ($program->wasRecentlyCreated) {
                $project = Project::query()->firstOrCreate(['name' => 'West Virginia Report Demo'], ['active' => true]);
                $program->projects()->attach($project);
            }
            $programs[$name] = $program->id;
        }
        $agreement->programs()->attach(array_values($programs));
        $agreement->states()->attach($state);
        $agreement->principalInvestigators()->attach($actor);

        $staff = [];
        foreach (['Dr. Elena Vance' => 'elena.vance', 'Marcus Holloway' => 'marcus.holloway', 'Priya Nair' => 'priya.nair', 'Jordan Reyes' => 'jordan.reyes'] as $name => $email) {
            $person = User::query()->firstOrCreate(['email' => $email.'.demo@example.test'], [
                'name' => $name, 'active' => true, 'access_profile' => AccessProfile::Member, 'password' => Str::random(64),
            ]);
            $staff[] = $person->id;
            if ($name !== 'Jordan Reyes') {
                foreach ($programs as $programId) {
                    $person->certificationDuties()->firstOrCreate([
                        'duty' => CertificationDuty::Coach, 'scope_type' => PrivilegeScopeType::Program,
                        'scope_id' => $programId, 'revoked_at' => null,
                    ], ['granted_by_user_id' => $actor->id]);
                }
            }
        }
        $agreement->users()->attach($staff);

        $providers = [];
        foreach (self::PROVIDERS as $name) {
            $provider = Organization::query()->firstOrCreate(['name' => $name], ['active' => true]);
            if ($provider->wasRecentlyCreated) {
                $provider->states()->attach($state);
            }
            $providers[] = $provider->id;
        }
        $agreement->organizations()->attach($providers);

        $types = [];
        foreach ([
            'Training' => array_keys(self::TRAINING_DAYS),
            'Coaching' => ['Coaching Session', 'Monthly Coaching'],
            'Implementation Support' => ['Organization Meeting', 'Email Contacts', 'Leadership Consultation'],
        ] as $familyName => $names) {
            $family = ContactFamily::query()->firstOrCreate(['name' => $familyName], ['program_scope_mode' => ProgramScopeMode::All]);
            foreach ($names as $name) {
                $types[$name] = $family->activityTypes()->firstOrCreate(['name' => $name], [
                    'duration_days' => self::TRAINING_DAYS[$name] ?? 0, 'program_scope_mode' => ProgramScopeMode::All,
                ]);
            }
        }
        $foundations = $types['Wraparound 101']->subActivities()->firstOrCreate(['name' => 'Foundations & Practice'], [
            'duration_days' => 2, 'program_scope_mode' => ProgramScopeMode::All,
        ]);

        foreach ([
            ['NWIC', 'Wraparound 101', 'time', 'allotted', 18],
            ['NWIC', 'Coaching Session', 'completion', 'observed', 24],
            ['FOCUS', 'Organization Meeting', 'time', 'observed', 40],
        ] as $index => [$program, $name, $metric, $basis, $target]) {
            $type = $types[$name];
            $deliverable = $agreement->deliverables()->create([
                'program_id' => $programs[$program], 'contact_family_id' => $type->contact_family_id,
                'activity_type_id' => $basis === 'allotted' ? null : $type->id,
                'metric_type' => $metric, 'time_basis' => $basis, 'allotted_time_unit' => $basis === 'allotted' ? 'days' : null,
                'contribution_basis' => 'user', 'user_grouping_mode' => 'individual',
                'target_quantity' => $target, 'sort_order' => $index + 1,
            ]);
            $deliverable->users()->sync($staff);
        }
        $fields = $this->loggingFields($agreement);
        $catalog = $this->certifications($agreement, $programs['NWIC'], $staff, $actor, $types);
        $this->activities($agreement, $state, $programs, $staff, $providers, $types, $foundations->id, $fields, $catalog);

        return $this->drafts($agreement, $actor, $programs, $providers[4], $fields, $catalog['certificates']);
    }

    /** @return array<string, int> */
    private function loggingFields(Agreement $agreement): array
    {
        $fields = [];
        foreach ([
            ['external-attendees', 'External Attendees', 'textarea', []],
            ['activity-summary', 'Activity Summary', 'textarea', []],
            ['level-of-support', 'Level of Support', 'select', ['universal' => 'Universal', 'targeted' => 'Targeted', 'intensive' => 'Intensive']],
            ['follow-up-topics', 'Key Follow-Up Topics', 'multiselect', ['fidelity' => 'Fidelity Review', 'onboarding' => 'Workforce Onboarding', 'family' => 'Family Engagement', 'data' => 'Data Systems']],
        ] as [$slug, $name, $type, $labels]) {
            $options = [];
            foreach ($labels as $id => $label) {
                $options[] = ['id' => $id, 'label' => $label];
            }
            $field = LoggingField::query()->firstOrCreate(['slug' => 'report-demo-'.$slug], [
                'name' => $name, 'field_type' => $type, 'options_json' => $options ?: null,
                'available_in_agreements' => true, 'program_scope_mode' => ProgramScopeMode::All,
            ]);
            $fields[$slug] = $field->id;
        }
        $agreement->loggingFields()->attach(array_values($fields));

        return $fields;
    }

    /**
     * @param  list<int>  $staff
     * @param  array<string, ActivityType>  $types
     * @return array{certificates: list<int>, candidates: list<int>, instruments: list<int>, roles: list<int>}
     */
    private function certifications(Agreement $agreement, int $nwic, array $staff, User $actor, array $types): array
    {
        $tools = [];
        foreach (['SAS', 'COMET', 'CREST'] as $name) {
            $tool = CertificationInstrument::query()->firstOrCreate(['name' => $name.' (Report Demo)'], ['program_scope_mode' => ProgramScopeMode::Specific]);
            $tool->programs()->syncWithoutDetaching([$nwic]);
            $tools[$name] = $tool->id;
        }

        $certificates = [];
        foreach (['Coaching', 'Training'] as $name) {
            $certificate = Certificate::query()->firstOrCreate(['name' => $name.' Certification (Report Demo)'], [
                'program_scope_mode' => ProgramScopeMode::Specific, 'renewal_matches_initial' => false,
            ]);
            $certificate->programs()->syncWithoutDetaching([$nwic]);
            $certificates[$name] = $certificate;
        }

        $coaching = $certificates['Coaching'];
        $training = $certificates['Training'];
        $this->requirement($coaching, 'Monthly Coaching', CertificateRequirementKind::ActivityCount, 12, 12, 1, ['activity_type_id' => $types['Monthly Coaching']->id]);
        foreach ([
            ['SAS (9/12; 75%)', 'SAS', 3, 3], ['COMET (Doc Review)', 'COMET', 2, 1], ['CREST', 'CREST', 12, 6],
        ] as $index => [$label, $name, $target, $renewal]) {
            $this->requirement($coaching, $label, CertificateRequirementKind::ToolSubmission, $target, $renewal, $index + 2, [
                'certification_instrument_id' => $tools[$name], 'requires_passing' => true,
            ]);
        }

        $wraparound = ['activity_type_id' => $types['Wraparound 101']->id];
        $this->requirement($coaching, 'Wraparound 101 Participation', CertificateRequirementKind::ActivityCount, 1, null, 5, $wraparound);
        $registration = $this->requirement($coaching, 'InnovatePractice Registration', CertificateRequirementKind::Attestation, 1, 1, 6);
        $roles = [];
        foreach (['Observation', 'Co-Training', 'Be Observed'] as $index => $name) {
            $role = $training->roles()->firstOrCreate(['name' => $name]);
            $roles[] = $role->id;
            $this->requirement($training, 'Wraparound 101 '.$name, CertificateRequirementKind::ActivityCount, 1, $index === 2 ? 1 : null, $index + 1, $wraparound + ['certification_role_id' => $role->id]);
        }

        $candidates = [];
        foreach ([
            ['Taylor Morgan', 0, true, '2025-10-06'], ['Devon Brooks', 1, false, '2026-02-11'],
            ['Avery Chen', 2, true, '2026-04-14'], ['Samira Patel', 0, false, '2026-07-09'],
        ] as $index => [$name, $coach, $trains, $registered]) {
            $candidate = CertificationCandidate::query()->firstOrCreate(['email' => Str::slug($name, '.').'.demo@example.test'], [
                'name' => $name, 'active' => true, 'start_date' => '2025-10-01',
            ]);
            $candidates[] = $candidate->id;
            $agreement->certificationCandidates()->create(['certification_candidate_id' => $candidate->id, 'program_id' => $nwic, 'sort_order' => $index]);
            foreach ($trains ? [$coaching, $training] : [$coaching] as $certificate) {
                $enrollment = $candidate->enrollments()->firstOrCreate(['certificate_id' => $certificate->id], [
                    'sponsoring_agreement_id' => $agreement->id, 'supervising_coach_user_id' => $staff[$coach],
                    'phase' => CertificateRequirementPhase::Initial, 'status' => CertificateEnrollmentStatus::InProgress, 'enrolled_at' => '2025-10-01',
                ]);
                if ($certificate->is($coaching)) {
                    $enrollment->attestations()->firstOrCreate(['certificate_requirement_id' => $registration->id, 'cycle' => 1], [
                        'satisfied' => true, 'satisfied_at' => $registered, 'satisfied_by_user_id' => $actor->id,
                    ]);
                }
            }
        }

        return ['certificates' => [$coaching->id, $training->id], 'candidates' => $candidates, 'roles' => $roles, 'instruments' => array_values($tools)];
    }

    /** @param array<string, mixed> $criteria */
    private function requirement(Certificate $certificate, string $label, CertificateRequirementKind $kind, int $target, ?int $renewal, int $order, array $criteria = []): CertificateRequirement
    {
        $definition = $criteria + ['kind' => $kind, 'sort_order' => $order];
        $initial = $certificate->requirements()->firstOrCreate(['label' => $label, 'phase' => CertificateRequirementPhase::Initial], $definition + ['target_count' => $target]);
        if ($renewal !== null) {
            $certificate->requirements()->firstOrCreate(['label' => $label, 'phase' => CertificateRequirementPhase::Renewal], $definition + ['target_count' => $renewal]);
        }

        return $initial;
    }

    /**
     * @param  array<string, int>  $programs
     * @param  list<int>  $staff
     * @param  list<int>  $providers
     * @param  array<string, ActivityType>  $types
     * @param  array<string, int>  $fields
     * @param  array{certificates: list<int>, candidates: list<int>, instruments: list<int>, roles: list<int>}  $catalog
     */
    private function activities(Agreement $agreement, State $state, array $programs, array $staff, array $providers, array $types, int $foundations, array $fields, array $catalog): void
    {
        $attendees = [
            'Robin Ellis, family partner, and Dee Ward, site supervisor',
            'Lee Mercer, youth peer specialist, and Ana Bell, facilitator',
            'Jo Fields, intake coordinator, and Val Cook, family navigator',
            'Alex Reed, clinical supervisor, and Kit Ross, care coordinator',
            'Drew Hill, program director, and Jules West, parent liaison',
        ];
        $trainingVisit = 0;
        foreach ($this->schedule() as $index => [$date, $name, $provider, $summary, $flag]) {
            $lead = $staff[$index % count($staff)];
            $isSupport = in_array($name, ['Organization Meeting', 'Email Contacts', 'Leadership Consultation'], true);
            $programIds = $index % 4 === 0 ? array_values($programs) : [$programs[$isSupport ? 'FOCUS' : 'NWIC']];
            $activity = $agreement->activities()->create([
                'engagement_date' => $date, 'activity_type_id' => $types[$name]->id,
                'sub_activity_id' => $name === 'Wraparound 101' ? $foundations : null,
                'user_id' => $lead, 'completion_count' => 1, 'allotted_duration_days' => self::TRAINING_DAYS[$name] ?? null,
                'cancelled' => $flag === 'cancelled', 'internal_only' => $flag === 'internal', 'not_yet_complete' => $flag === 'incomplete',
            ]);
            $activity->states()->attach($state);
            $activity->programs()->attach($programIds);
            $activity->organizations()->attach($providers[$provider]);
            $activity->participants()->attach($lead);
            if ($name === 'Organization Meeting' && $flag === null) {
                $activity->participantTimes()->create(['user_id' => $lead, 'hours' => 1.5 + ($index % 3) * 0.5]);
            }

            $values = [
                'external-attendees' => $flag === 'internal' || $flag === 'cancelled' ? 'No external attendees' : $attendees[$provider],
                'activity-summary' => $summary,
                'level-of-support' => ['universal', 'targeted', 'intensive'][$index % 3],
                'follow-up-topics' => $isSupport ? ['data', 'family'] : ['fidelity', 'onboarding'],
            ];
            foreach ($values as $slug => $value) {
                $activity->loggingFieldAnswers()->create([
                    'context_type' => 'agreement', 'context_id' => $agreement->id, 'logging_field_id' => $fields[$slug],
                    is_array($value) ? 'value_json' : 'value_text' => $value,
                ]);
            }

            if ($flag === null && $name === 'Wraparound 101') {
                foreach ([0, 2] as $candidate) {
                    $activity->certificationCandidates()->create([
                        'agreement_id' => $agreement->id, 'certification_candidate_id' => $catalog['candidates'][$candidate],
                        'certification_role_id' => $catalog['roles'][($trainingVisit + $candidate) % 3], 'completion_units' => 1,
                    ]);
                }
                $trainingVisit++;
            }

            if ($flag === null && in_array($name, ['Monthly Coaching', 'Coaching Session'], true)) {
                foreach ($catalog['candidates'] as $person => $candidateId) {
                    if (($index + $person) % 5 === 0) {
                        continue;
                    }
                    $tag = $activity->certificationCandidates()->create([
                        'agreement_id' => $agreement->id, 'certification_candidate_id' => $candidateId, 'completion_units' => 1,
                    ]);
                    $tag->submissions()->create([
                        'certification_instrument_id' => $catalog['instruments'][($index + $person) % 3],
                        'outcome' => CertificateTagOutcome::Passed, 'recorded_by_user_id' => $lead,
                    ]);
                }
            }

            app(DeliverableContributionService::class)->syncForActivity($activity);
        }
    }

    /** @return list<array{string, string, int, string, ?string}> */
    private function schedule(): array
    {
        return [
            ['2025-10-07', 'Monthly Coaching', 0, 'Coaches scored a baseline meeting against the fidelity rubric. Each facilitator chose one question to invite the family’s view.', null],
            ['2025-10-21', 'Wraparound 101', 1, 'New facilitators observed a strengths discovery interview. Family partners explained which prompts felt natural and which sounded like intake questions.', null],
            ['2025-11-18', 'Coaching Session', 2, 'Candidates brought two anonymized team plans for document review. The group rewrote service referrals as measurable family goals.', null],
            ['2025-12-09', 'Monthly Coaching', 3, 'Supervisors calibrated their baseline ratings using the same recording. They agreed to score the next observation independently before comparing notes.', null],
            ['2026-01-08', 'Wraparound 101', 0, 'Family partners demonstrated a first team meeting. Facilitators practiced asking who the family wanted at the table before drafting a plan.', null],
            ['2026-01-15', 'Organization Meeting', 1, 'Intake leads mapped the handoff from referral to first contact. Blue Ridge assigned one coordinator to call families who had been waiting over a week.', null],
            ['2026-01-27', 'Monthly Coaching', 2, 'Candidates reviewed recordings of their opening questions. Each selected one invitation that gave the young person room to set the agenda.', null],
            ['2026-02-05', 'Coaching Session', 3, 'The supervisor paused a practice meeting when the conversation shifted to compliance. The facilitator tried again with a question about what a good school day would look like.', null],
            ['2026-02-12', 'Coach Orientation Training', 4, 'New coaches practiced giving feedback from observation notes. Each coach paired a concrete example with a question for the facilitator.', null],
            ['2026-02-24', 'Leadership Consultation', 0, 'Agency leaders reviewed travel barriers for families in rural counties. They approved a telephone option for initial planning meetings.', null],
            ['2026-03-04', 'Organization Meeting', 2, 'The intake coordinator compared the referral log with the outreach list. Three referrals needed a named contact before the next team huddle.', null],
            ['2026-03-10', 'Monthly Coaching', 1, 'Coaches compared fidelity ratings on a shared vignette. They agreed that naming a family strength only counted when it informed a strategy.', null],
            ['2026-03-19', 'Coaching Session', 4, 'The provider cancelled when the facilitator was called to a family crisis. The coach offered two dates for a replacement observation.', 'cancelled'],
            ['2026-04-02', 'Wraparound 102', 3, 'Facilitators revised a safety plan with a parent partner. They added an after-hours contact and practiced checking whether the plan felt workable at home.', null],
            ['2026-04-14', 'Coaching Session', 0, 'The team reviewed how facilitators introduced natural supports. One candidate rehearsed inviting a trusted neighbor without assuming the family wanted help.', null],
            ['2026-04-23', 'Email Contacts', 1, 'The youth peer specialist requested a plain-language meeting invitation. Staff shared a draft and asked two families to review it before wider use.', null],
            ['2026-05-05', 'Monthly Coaching', 4, 'Coaches listened for whose words appeared in the family vision. Candidates marked one passage where the facilitator had substituted professional language.', null],
            ['2026-05-13', 'Wraparound 101', 2, 'Candidates co-led a team practice session on family voice. Observers tracked who spoke first and whether the closing plan reflected the youth’s priorities.', null],
            ['2026-05-21', 'Organization Meeting', 3, 'Supervisors reviewed gaps between outreach and enrollment. They agreed to test evening callbacks and record the time families preferred.', null],
            ['2026-06-03', 'Coaching Session', 1, 'A facilitator brought a plan with several competing goals. The coach helped them rehearse asking the family which change would matter first.', null],
            ['2026-06-11', 'Organization Meeting', 0, 'The provider postponed the meeting during a staffing shortage. The site lead sent the referral figures ahead of the rescheduled review.', 'cancelled'],
            ['2026-07-07', 'Monthly Coaching', 3, 'Candidates scored a midyear observation and compared it with their baseline. The group documented gains in family participation and identified transitions as the next practice focus.', null],
            ['2026-07-16', 'Wraparound 101', 4, 'Facilitators led the final practice meeting for the summer cohort. The parent liaison reviewed how well the agenda reflected the family’s stated goals.', null],
            ['2026-07-28', 'Email Contacts', 1, 'Staff shared a revised handoff form with the youth peer specialist. The response identified a missing field for the young person’s preferred contact method.', null],
            ['2026-08-06', 'Organization Meeting', 4, 'Shenandoah reviewed its transition checklist and named a local coaching contact. The director confirmed that routine national coaching would end on August 15.', null],
            ['2026-08-13', 'Coaching Session', 2, 'Candidates practiced checking progress without turning the meeting into a status review. The coach asked each person to connect a measure to a family-defined goal.', null],
            ['2026-08-25', 'Leadership Consultation', 3, 'National staff reviewed observation notes ahead of the next leadership call. They drafted questions about rural travel and evening coverage for the site leads.', 'internal'],
            ['2026-09-09', 'Wraparound 102', 1, 'Teams practiced stepping down formal supports while preserving trusted relationships. Each team tested its transition plan against a change in school placement.', null],
            ['2026-09-17', 'Monthly Coaching', 0, 'Candidates reviewed the language used to describe setbacks. They replaced deficit labels with observations that a family could confirm or correct.', null],
            ['2026-09-24', 'Organization Meeting', 3, 'The provider cancelled the review during an unexpected site closure. The coordinator kept the open handoffs on the agenda for October.', 'cancelled'],
            ['2026-10-06', 'Coaching Session', 2, 'The coach reviewed a recorded transition discussion. Candidates identified where informal supports could take the lead and documented the family’s consent.', null],
            ['2026-10-15', 'Organization Meeting', 1, 'Site leads reviewed the first month of evening callbacks. Families reached after work were offered a choice of meeting times for the next planning cycle.', null],
            ['2026-10-27', 'Coach Orientation Training', 3, 'New supervisors shadowed a feedback conference and compared notes. Each practiced describing one observable behavior before suggesting a change.', null],
            ['2026-11-05', 'Monthly Coaching', 0, 'Candidates presented their fall fidelity evidence. Supervisors identified the remaining observation opportunities and agreed on a review date with each candidate.', null],
            ['2026-11-17', 'Leadership Consultation', 2, 'Directors reviewed the year’s referral and coaching patterns. They assigned owners for winter coverage and for the next family advisory meeting.', null],
            ['2026-11-24', 'Organization Meeting', 3, 'The coordinator opened the year-end handoff review. A second session is pending while supervisors confirm which families want continued contact.', 'incomplete'],
        ];
    }

    /**
     * @param  array<string, int>  $programs
     * @param  array<string, int>  $fields
     * @param  list<int>  $certificates
     */
    private function drafts(Agreement $agreement, User $actor, array $programs, int $shenandoah, array $fields, array $certificates): Report
    {
        $attributes = [
            'status' => ReportStatus::Draft, 'period_start' => '2026-01-01', 'period_end' => '2026-11-30',
            'settings_json' => Report::defaultSettings(), 'blocks_json' => [],
            'created_by_user_id' => $actor->id, 'updated_by_user_id' => $actor->id,
        ];
        $full = $agreement->reports()->create(['title' => self::FULL_DRAFT] + $attributes);
        $agreement->reports()->create(['title' => 'West Virginia Report — Blank Draft'] + $attributes);

        $overrides = [
            'certification_progress' => ['year' => 2026, 'certificate_ids' => $certificates, 'candidates_per_page' => 2],
            'contacts_by_provider' => [
                'cancelled_column_label' => 'Cancelled by WV', 'show_end_date_column' => true,
                'organization_end_dates' => [$shenandoah => '08/15/2026'],
            ],
            'strengths' => ['groups' => [
                ['key' => 'system', 'label' => 'System', 'items' => ['Site leads now review waiting referrals together each month.']],
                ['program_id' => $programs['NWIC'], 'label' => 'NWIC', 'items' => ['Coaches use paired observations to calibrate fidelity scores.']],
                ['program_id' => $programs['FOCUS'], 'label' => 'FOCUS', 'items' => ['Family partners helped redesign meeting invitations and handoffs.']],
            ]],
            'action_items' => ['groups' => [
                ['key' => 'system', 'label' => 'System', 'items' => ['Assign a backup contact for every rural referral over the winter break.']],
                ['program_id' => $programs['NWIC'], 'label' => 'NWIC', 'items' => ['Schedule the remaining observed sessions before the next certification review.']],
                ['program_id' => $programs['FOCUS'], 'label' => 'FOCUS', 'items' => ['Ask families who received evening callbacks whether the new schedule worked.']],
            ]],
            'contact_details' => [
                'attendees_field_id' => $fields['external-attendees'], 'summary_field_id' => $fields['activity-summary'],
                'include_internal_staff_in_attendees' => true, 'extra_logging_field_ids' => [$fields['level-of-support'], $fields['follow-up-topics']],
            ],
        ];
        $registry = app(ReportModuleRegistry::class);
        $blocks = $registry->starterBlocks(ReportContext::fromReport($full));
        foreach ($blocks as $index => $block) {
            $blocks[$index]['config'] = array_replace($block['config'], $overrides[$block['type']] ?? []);
        }
        $full->update(['blocks_json' => $blocks]);

        return $full;
    }
}
