<?php

namespace App\Models;

use App\Enums\ProgramScopeMode;
use App\Models\Concerns\HasProgramScope;
use App\Models\Concerns\VisibleToUser;
use App\Models\Contracts\HasPrograms;
use App\Support\TextSort;
use Database\Factories\ActivityTypeFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Index/view: admins only, and a listed program is in your privilege.
 * Edit: you admin a listed program. Delete: every listed program is in your admin scope. No programs: system admin only.
 *
 * @property ProgramScopeMode $program_scope_mode
 */
class ActivityType extends Model implements HasPrograms
{
    /** @use HasFactory<ActivityTypeFactory> */
    use HasFactory, HasProgramScope, VisibleToUser;

    protected $fillable = [
        'name',
        'helper_text',
        'contact_family_id',
        'active',
        'sort_order',
        'duration_days',
        'duration_hours',
        'program_scope_mode',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sort_order' => 'integer',
            'duration_days' => 'decimal:1',
            'duration_hours' => 'decimal:1',
            'contact_family_id' => 'integer',
            'program_scope_mode' => ProgramScopeMode::class,
        ];
    }

    /** @return BelongsTo<ContactFamily, $this> */
    public function contactFamily(): BelongsTo
    {
        return $this->belongsTo(ContactFamily::class);
    }

    /** @return HasMany<SubActivity, $this> */
    public function subActivities(): HasMany
    {
        return $this->hasMany(SubActivity::class)->orderBy('sort_order')->orderBy(TextSort::lower('name'));
    }

    /** @return HasMany<Activity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** @return BelongsToMany<LoggingField, $this> */
    public function activityTypeLoggingFields(): BelongsToMany
    {
        return $this->belongsToMany(LoggingField::class, 'activity_type_logging_field_assignments', 'activity_type_id', 'logging_field_id')
            ->withPivot('is_required', 'sort_order')
            ->withTimestamps()
            ->orderBy('activity_type_logging_field_assignments.sort_order', 'asc')
            ->orderBy(TextSort::lower('name'), 'asc');
    }

    /** @return BelongsToMany<Program, $this> */
    public function programs(): BelongsToMany
    {
        return $this->belongsToMany(Program::class, 'activity_type_program')->withTimestamps();
    }

    /**
     * Scope to only active activity types
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
