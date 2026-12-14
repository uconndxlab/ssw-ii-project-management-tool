<?php

namespace App\Models;

use App\Models\Concerns\VisibleToUser;
use App\Support\TextSort;
use Database\Factories\ProgramFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * View: you/your team assigned, or privilege on this program or a parent project.
 * Edit/delete: you admin this program or its parent projects.
 */
class Program extends Model
{
    /** @use HasFactory<ProgramFactory> */
    use HasFactory, VisibleToUser;

    protected $fillable = [
        'name',
        'description',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Activity, $this> */
    public function activities(): BelongsToMany
    {
        return $this->belongsToMany(Activity::class, 'activity_program')->withTimestamps();
    }

    /** @return BelongsToMany<Agreement, $this> */
    public function agreements(): BelongsToMany
    {
        return $this->belongsToMany(Agreement::class, 'agreement_program')->withTimestamps();
    }

    /** @return HasMany<AgreementCertificationCandidate, $this> */
    public function agreementCertificationCandidates(): HasMany
    {
        return $this->hasMany(AgreementCertificationCandidate::class);
    }

    /** @return BelongsToMany<Project, $this> */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'program_project')->withTimestamps();
    }

    /** @return BelongsToMany<Organization, $this> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_program')->withTimestamps();
    }

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_program')->withTimestamps();
    }

    /** @return BelongsToMany<Team, $this> */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_program')->withTimestamps();
    }

    /**
     * Active agreements linked via agreement_program, plus any linked to activities on this program.
     *
     * @return Collection<int, Agreement>
     */
    public function agreementsForDisplay(): Collection
    {
        $pivotIds = $this->agreements()
            ->where('agreements.active', true)
            ->pluck('agreements.id');

        $activityLinkedIds = Agreement::query()
            ->where('active', true)
            ->whereHas('activities', function ($query) {
                $query->whereHas('programs', fn ($programQuery) => $programQuery->where('programs.id', $this->id));
            })
            ->pluck('id');

        return Agreement::query()
            ->whereIn('id', $pivotIds->merge($activityLinkedIds)->unique())
            ->with('states')
            ->orderBy(TextSort::lower('name'))
            ->get();
    }
}
