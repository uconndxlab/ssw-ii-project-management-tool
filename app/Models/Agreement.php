<?php

namespace App\Models;

use App\Enums\AgreementTimeTrackingRequirement;
use App\Enums\ProgramScopeMode;
use App\Models\Concerns\HasProgramScope;
use App\Models\Concerns\VisibleToUser;
use App\Models\Contracts\HasPrograms;
use App\Models\Pivots\AgreementLoggingFieldPivot;
use App\Models\Pivots\AgreementOrganizationKfsAccountPivot;
use App\Models\Pivots\AgreementOrganizationPivot;
use App\Support\TextSort;
use Database\Factories\AgreementFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;

/**
 * View: belong (you or your team) or a listed program is in your privilege.
 * Edit: you admin a listed program/project.
 * Delete: every listed program is in your admin scope. No programs: system admin only.
 *
 * @property AgreementTimeTrackingRequirement $time_tracking_mode
 * @property ProgramScopeMode $program_scope_mode
 */
class Agreement extends Model implements HasPrograms
{
    /** @use HasFactory<AgreementFactory> */
    use HasFactory, HasProgramScope, VisibleToUser;

    protected $fillable = [
        'name',
        'active',
        'abstract',
        'start_date',
        'end_date',
        'extension_start_date',
        'extension_end_date',
        'time_tracking_mode',
        'require_payor',
        'require_payee',
        'coi_required',
        'coi_approved',
        'program_scope_mode',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'start_date' => 'date',
            'end_date' => 'date',
            'extension_start_date' => 'date',
            'extension_end_date' => 'date',
            'time_tracking_mode' => AgreementTimeTrackingRequirement::class,
            'require_payor' => 'boolean',
            'require_payee' => 'boolean',
            'coi_required' => 'boolean',
            'coi_approved' => 'boolean',
            'program_scope_mode' => ProgramScopeMode::class,
        ];
    }

    /** @return BelongsToMany<Organization, $this, AgreementOrganizationPivot> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'agreement_organization')
            ->withPivot(['payor_source', 'recipient'])
            ->using(AgreementOrganizationPivot::class)
            ->withTimestamps();
    }

    /** @return BelongsToMany<KfsAccount, $this> */
    public function kfsAccounts(): BelongsToMany
    {
        return $this->belongsToMany(KfsAccount::class, 'agreement_kfs_account')
            ->withTimestamps();
    }

    /** @return BelongsToMany<KfsAccount, $this, AgreementOrganizationKfsAccountPivot> */
    public function organizationKfsAccounts(): BelongsToMany
    {
        return $this->belongsToMany(KfsAccount::class, 'agreement_organization_kfs_account')
            ->withPivot(['organization_id'])
            ->using(AgreementOrganizationKfsAccountPivot::class)
            ->withTimestamps();
    }

    /** @return BelongsToMany<State, $this> */
    public function states(): BelongsToMany
    {
        return $this->belongsToMany(State::class, 'agreement_state')->withTimestamps();
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'agreement_user')->withTimestamps();
    }

    /** @return BelongsToMany<Team, $this> */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'agreement_team')->withTimestamps();
    }

    /** @return BelongsToMany<User, $this> */
    public function principalInvestigators(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'agreement_principal_investigator')->withTimestamps();
    }

    /** @return BelongsToMany<Activity, $this> */
    public function activities(): BelongsToMany
    {
        return $this->belongsToMany(Activity::class, 'activity_agreement')->withTimestamps();
    }

    /** @return HasMany<ReportRequest, $this> */
    public function reportRequests(): HasMany
    {
        return $this->hasMany(ReportRequest::class);
    }

    /** @return MorphMany<Report, $this> */
    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    /** @return BelongsToMany<LoggingField, $this, AgreementLoggingFieldPivot> */
    public function agreementLoggingFields(): BelongsToMany
    {
        return $this->belongsToMany(LoggingField::class, 'agreement_logging_field_assignments', 'agreement_id', 'logging_field_id')
            ->withPivot('is_required', 'sort_order')
            ->using(AgreementLoggingFieldPivot::class)
            ->withTimestamps()
            ->orderBy('agreement_logging_field_assignments.sort_order', 'asc')
            ->orderBy(TextSort::lower('name'), 'asc');
    }

    /** @return BelongsToMany<LoggingField, $this, AgreementLoggingFieldPivot> */
    public function loggingFields(): BelongsToMany
    {
        return $this->agreementLoggingFields();
    }

    /** @return HasMany<AgreementAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(AgreementAttachment::class);
    }

    /** @return BelongsToMany<Program, $this> */
    public function programs(): BelongsToMany
    {
        return $this->belongsToMany(Program::class, 'agreement_program')->withTimestamps();
    }

    /** @return HasMany<AgreementDeliverable, $this> */
    public function deliverables(): HasMany
    {
        return $this->hasMany(AgreementDeliverable::class);
    }

    /** @return HasMany<AgreementActivityHistory, $this> */
    public function agreementActivityHistories(): HasMany
    {
        return $this->hasMany(AgreementActivityHistory::class);
    }

    /** @return HasMany<AgreementCertificationCandidate, $this> */
    public function certificationCandidates(): HasMany
    {
        return $this->hasMany(AgreementCertificationCandidate::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Enrollments this agreement sponsors (provenance/display only — never a progress boundary).
     *
     * @return HasMany<CertificateEnrollment, $this>
     */
    public function sponsoredCertificateEnrollments(): HasMany
    {
        return $this->hasMany(CertificateEnrollment::class, 'sponsoring_agreement_id');
    }

    /**
     * Get all users assigned to this agreement (both directly and via teams).
     *
     * @return Collection<int, User>
     */
    public function allUsers(): Collection
    {
        $directUsers = $this->users;
        $teamUsers = $this->teams->flatMap(function ($team) {
            return $team->users;
        });

        return $directUsers->merge($teamUsers)->unique('id');
    }

    /**
     * Get users grouped by source (direct assignment vs team membership).
     * Returns array with 'direct' => Collection and 'teams' => ['Team Name' => Collection].
     * Users assigned both directly and via teams appear only in 'direct' with team info.
     *
     * @return array{direct: Collection<int, User>, teams: array<string, Collection<int, User>>}
     */
    public function getUsersBySource(): array
    {
        $directUsers = $this->users;
        $directUserIds = $directUsers->pluck('id');
        $principalInvestigatorIds = $this->relationLoaded('principalInvestigators')
            ? $this->principalInvestigators->pluck('id')
            : $this->principalInvestigators()->pluck('users.id');

        $teamGroups = [];
        foreach ($this->teams as $team) {
            // Only include users not already directly assigned
            $teamOnlyUsers = $team->users
                ->whereNotIn('id', $directUserIds)
                ->map(function ($user) use ($principalInvestigatorIds) {
                    $user->is_principal_investigator = $principalInvestigatorIds->contains($user->id);

                    return $user;
                });

            if ($teamOnlyUsers->isNotEmpty()) {
                $teamGroups[$team->name] = $teamOnlyUsers;
            }
        }

        // Add team membership info to direct users
        $directUsersWithTeams = $directUsers->map(function ($user) use ($principalInvestigatorIds) {
            $userTeams = $this->teams->filter(function ($team) use ($user) {
                return $team->users->contains('id', $user->id);
            });

            $user->also_in_teams = array_values($userTeams->pluck('name')->all());
            $user->is_principal_investigator = $principalInvestigatorIds->contains($user->id);

            return $user;
        });

        return [
            'direct' => $directUsersWithTeams,
            'teams' => $teamGroups,
        ];
    }

    /**
     * Agreements the user may access via direct assignment or team membership.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAccessibleBy(Builder $query, User $user): Builder
    {
        return $query->visibleTo($user);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('agreements.active', true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeWithinFundingPeriod(Builder $query): Builder
    {
        $today = now()->toDateString();

        return $query
            ->where(function (Builder $builder) use ($today) {
                $builder
                    ->whereNull('start_date')
                    ->orWhereDate('start_date', '<=', $today);
            })
            ->where(function (Builder $builder) use ($today) {
                $builder
                    ->whereNull('extension_end_date')
                    ->where(function (Builder $nested) use ($today) {
                        $nested
                            ->whereNull('end_date')
                            ->orWhereDate('end_date', '>=', $today);
                    })
                    ->orWhereDate('extension_end_date', '>=', $today);
            });
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        return $this->scopeWithinFundingPeriod($query);
    }
}
