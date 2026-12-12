<?php

namespace App\Models;

use App\Enums\ReportStatus;
use App\Support\CarbonDate;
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
 * @property Carbon|null $period_start
 * @property Carbon|null $period_end
 * @property array<string, mixed>|null $settings_json
 * @property array<mixed>|null $blocks_json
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
        'blocks_json',
        'created_by_user_id',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ReportStatus::class,
            'period_start' => 'date',
            'period_end' => 'date',
            'settings_json' => 'array',
            'blocks_json' => 'array',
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
     * @return list<array{id: string, type: string, config: array<string, mixed>}>
     */
    public function blocks(): array
    {
        $blocks = [];

        foreach ($this->blocks_json ?? [] as $block) {
            if (! is_array($block)) {
                continue;
            }

            $type = $block['type'] ?? null;

            if (! is_string($type) || $type === '') {
                continue;
            }

            $id = $block['id'] ?? null;
            $rawConfig = $block['config'] ?? [];
            $config = [];

            if (is_array($rawConfig)) {
                foreach ($rawConfig as $configKey => $configValue) {
                    if (is_string($configKey)) {
                        $config[$configKey] = $configValue;
                    }
                }
            }

            $blocks[] = [
                'id' => is_string($id) && $id !== '' ? $id : (string) Str::uuid(),
                'type' => $type,
                'config' => $config,
            ];
        }

        return $blocks;
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function defaultReportingPeriodForAgreement(Agreement $agreement): array
    {
        return self::engagementBounds($agreement, qualifyingOnly: true)
            ?? self::engagementBounds($agreement, qualifyingOnly: false)
            ?? [
                self::agreementDate($agreement->start_date),
                self::agreementDate($agreement->extension_end_date ?? $agreement->end_date),
            ];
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
