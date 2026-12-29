<?php

namespace App\Models;

use App\Enums\ReportFormat;
use App\Enums\ReportType;
use Database\Factories\ReportRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property ReportType $type
 * @property ReportFormat $format
 * @property array<string, mixed>|null $snapshot_json
 * @property string|null $file_path
 * @property string|null $original_filename
 */
class ReportRequest extends Model
{
    /** @use HasFactory<ReportRequestFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = [
        'agreement_id', 'user_id', 'user_name', 'user_email', 'type', 'format',
        'report_id', 'title', 'snapshot_json', 'file_path', 'original_filename',
    ];

    protected function casts(): array
    {
        return [
            'type' => ReportType::class,
            'format' => ReportFormat::class,
            'snapshot_json' => 'array',
        ];
    }

    /** @return BelongsTo<Agreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Report, $this> */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }
}
