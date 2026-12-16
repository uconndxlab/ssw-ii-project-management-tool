<?php

namespace App\Models;

use Database\Factories\ReportBlockFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property int $report_id
 * @property int $position
 * @property int $version
 * @property string $type
 * @property array<string, mixed> $config
 */
class ReportBlock extends Model
{
    /** @use HasFactory<ReportBlockFactory> */
    use HasFactory;

    use HasUuids;

    protected $fillable = [
        'report_id',
        'position',
        'type',
        'config',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $block): void {
            if (! isset($block->attributes['position'])) {
                $last = self::query()->where('report_id', $block->report_id)->max('position');
                $block->position = ($last ?? -1) + 1;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'position' => 'integer',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Report, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }
}
