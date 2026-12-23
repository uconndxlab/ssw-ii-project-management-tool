<?php

namespace App\Models;

use App\Models\Pivots\DeliverableTeamPivot;
use App\Models\Pivots\DeliverableUserPivot;
use Database\Factories\AgreementDeliverableFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property DeliverableUserPivot|null $pivot
 */
class AgreementDeliverable extends Model
{
    /** @use HasFactory<AgreementDeliverableFactory> */
    use HasFactory;

    public function classificationLabel(): ?string
    {
        return $this->activityType?->name
            ? $this->activityType->name.($this->subActivity ? ' › '.$this->subActivity->name : '')
            : null;
    }

    public function reportTitle(): string
    {
        $this->loadMissing(['activityType', 'subActivity', 'contactFamily']);

        $classification = $this->classificationLabel();
        if ($classification !== null) {
            return $classification;
        }

        $family = $this->contactFamily?->name;

        return is_string($family) && $family !== '' ? $family : 'Deliverable';
    }

    /**
     * Program and activity family, shown in the report section's meta line.
     *
     * @return list<string>
     */
    public function reportContext(): array
    {
        $this->loadMissing(['program', 'activityType', 'contactFamily']);

        $parts = [];
        $program = $this->program?->name;
        if (is_string($program) && $program !== '') {
            $parts[] = $program;
        }

        if ($this->activityType !== null) {
            $family = $this->contactFamily?->name;
            if (is_string($family) && $family !== '') {
                $parts[] = $family;
            }
        }

        return $parts;
    }

    public function reportLabel(): string
    {
        $this->loadMissing(['program']);
        $title = $this->reportTitle();
        $program = $this->program?->name;

        if (is_string($program) && $program !== '') {
            return $title.' ('.$program.')';
        }

        return $title;
    }

    protected $fillable = [
        'agreement_id',
        'activity_type_id',
        'sub_activity_id',
        'contact_family_id',
        'program_id',
        'metric_type',
        'time_basis',
        'allotted_time_unit',
        'contribution_basis',
        'user_grouping_mode',
        'include_additional_time',
        'target_quantity',
        'suggested_due_date',
        'sort_order',
        'notes',
        'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'suggested_due_date' => 'date',
            'sort_order' => 'integer',
            'include_additional_time' => 'boolean',
            'target_quantity' => 'decimal:2',
            'retired_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Agreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
    }

    /** @return BelongsTo<SubActivity, $this> */
    public function subActivity(): BelongsTo
    {
        return $this->belongsTo(SubActivity::class);
    }

    /** @return BelongsTo<ActivityType, $this> */
    public function activityType(): BelongsTo
    {
        return $this->belongsTo(ActivityType::class);
    }

    /** @return BelongsTo<ContactFamily, $this> */
    public function contactFamily(): BelongsTo
    {
        return $this->belongsTo(ContactFamily::class);
    }

    /** @return BelongsTo<Program, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /** @return BelongsToMany<User, $this, DeliverableUserPivot> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'deliverable_user')
            ->withPivot(['assigned_at', 'unassigned_at', 'source_team_id', 'target_quantity'])
            ->using(DeliverableUserPivot::class)
            ->withTimestamps();
    }

    /** @return BelongsToMany<Team, $this, DeliverableTeamPivot> */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'deliverable_team')
            ->withPivot(['assigned_at', 'unassigned_at', 'target_quantity'])
            ->using(DeliverableTeamPivot::class)
            ->withTimestamps();
    }

    /** @return HasMany<DeliverableContribution, $this> */
    public function contributions(): HasMany
    {
        return $this->hasMany(DeliverableContribution::class, 'agreement_deliverable_id');
    }
}
