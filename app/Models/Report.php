<?php

namespace App\Models;

use App\Enums\ReportStatus;
use App\Support\CarbonDate;
use Carbon\CarbonInterface;
use Database\Factories\ReportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property ReportStatus $status
 * @property int $version
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property array<string, mixed>|null $settings_json
 * @property list<string>|null $ignored_warnings Keys from ReportIssue::key().
 */
class Report extends Model
{
    /** @use HasFactory<ReportFactory> */
    use HasFactory;

    protected $fillable = [
        'reportable_type',
        'reportable_id',
        'title',
        'status',
        'period_start',
        'period_end',
        'settings_json',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ReportStatus::class,
            'version' => 'integer',
            'period_start' => 'date',
            'period_end' => 'date',
            'settings_json' => 'array',
            'ignored_warnings' => 'array',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function reportable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /** @return HasMany<ReportBlock, $this> */
    public function blocks(): HasMany
    {
        return $this->hasMany(ReportBlock::class)->orderBy('position');
    }

    /** @return HasMany<ReportRequest, $this> */
    public function reportRequests(): HasMany
    {
        return $this->hasMany(ReportRequest::class);
    }

    /**
     * @return array{exclude_internal_only: bool, exclude_cancelled: bool, exclude_not_yet_complete: bool}
     */
    public static function defaultSettings(): array
    {
        return [
            'exclude_internal_only' => true,
            'exclude_cancelled' => true,
            'exclude_not_yet_complete' => true,
        ];
    }

    /**
     * @return array{exclude_internal_only: bool, exclude_cancelled: bool, exclude_not_yet_complete: bool}
     */
    public function effectiveSettings(): array
    {
        $stored = $this->settings_json ?? [];
        $settings = self::defaultSettings();

        foreach (array_keys($settings) as $key) {
            if (array_key_exists($key, $stored)) {
                $settings[$key] = (bool) $stored[$key];
            }
        }

        return $settings;
    }

    /**
     * What's saved right now. An export sends back the one it was checked against, so a later save can't slip through.
     */
    public function revision(): string
    {
        return $this->version.':'.$this->blocks->map(fn (ReportBlock $block): string => $block->id.'.'.$block->version)->implode(',');
    }

    public function periodLabel(): string
    {
        $start = $this->period_start?->format('F j, Y');
        $end = $this->period_end?->format('F j, Y');

        if ($start !== null && $end !== null) {
            return $start.' to '.$end;
        }

        return $start ?? $end ?? 'No reporting period';
    }

    /**
     * How often the report was exported and when it was last edited, with the year only for past years. The builder's script rewrites the export half after an export.
     */
    public function activityLabel(): string
    {
        $format = fn (?CarbonInterface $date): ?string => $date?->format($date->isCurrentYear() ? 'M j' : 'M j, Y');
        $exports = $this->reportRequests()->count();
        $last = $format($this->reportRequests()->latest()->first(['created_at'])?->created_at);

        return $exports.' '.Str::plural('export', $exports).($last === null ? '' : ", last {$last}")." · Edited {$format($this->updated_at)}";
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function defaultReportingPeriodForAgreement(Agreement $agreement): array
    {
        $agreementDates = [
            self::agreementDate($agreement->start_date),
            self::agreementDate($agreement->extension_end_date ?? $agreement->end_date),
        ];

        if ($agreementDates[0] !== null && $agreementDates[1] !== null) {
            return $agreementDates;
        }

        return self::engagementBounds($agreement, qualifyingOnly: true)
            ?? self::engagementBounds($agreement, qualifyingOnly: false)
            ?? $agreementDates;
    }

    private static function agreementDate(mixed $value): ?Carbon
    {
        $parsed = CarbonDate::parse($value);

        if ($parsed === null) {
            return null;
        }

        return Carbon::instance($parsed)->startOfDay();
    }

    /**
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private static function engagementBounds(Agreement $agreement, bool $qualifyingOnly): ?array
    {
        $query = Activity::query()
            ->whereHas('agreements', fn (Builder $query) => $query->whereKey($agreement->id))
            ->whereNotNull('engagement_date');

        if ($qualifyingOnly) {
            $query
                ->where('internal_only', false)
                ->where('cancelled', false)
                ->where('not_yet_complete', false);
        }

        $start = (clone $query)->min('engagement_date');
        $end = (clone $query)->max('engagement_date');

        if (! is_string($start) || ! is_string($end)) {
            return null;
        }

        return [
            Carbon::parse($start)->startOfDay(),
            Carbon::parse($end)->startOfDay(),
        ];
    }
}
