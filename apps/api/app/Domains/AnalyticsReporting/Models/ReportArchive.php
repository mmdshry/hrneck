<?php

namespace App\Domains\AnalyticsReporting\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $name
 * @property string $scope
 * @property string $period_type
 * @property string $period_key
 * @property string $format
 * @property string $disk_path
 * @property string $status
 * @property Carbon|null $generated_at
 */
class ReportArchive extends Model
{
    /** Matches the default retention of hrneck:prune-report-archives. */
    public const RETENTION_DAYS = 180;

    protected $fillable = [
        'name', 'scope', 'period_type', 'period_key', 'format', 'disk_path',
        'timezone', 'options', 'status', 'generated_at',
    ];

    /** @var list<string> */
    protected $hidden = [
        'disk_path',
    ];

    /** @var list<string> */
    protected $appends = [
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    public function getExpiresAtAttribute(): ?string
    {
        $generated = $this->generated_at;

        return $generated === null
            ? null
            : $generated->copy()->addDays(self::RETENTION_DAYS)->toIso8601String();
    }
}
