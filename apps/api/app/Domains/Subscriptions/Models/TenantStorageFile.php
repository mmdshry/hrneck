<?php

namespace App\Domains\Subscriptions\Models;

use App\Support\Storage\StorageSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One row per stored file that counts toward an organization's upload storage quota.
 *
 * @property int $id
 * @property string $disk
 * @property string $path
 * @property int $size_bytes
 * @property StorageSource $source
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $original_name
 * @property string|null $mime
 * @property int|null $uploaded_by
 */
#[Fillable([
    'disk',
    'path',
    'size_bytes',
    'source',
    'original_name',
    'mime',
    'uploaded_by',
])]
class TenantStorageFile extends Model
{
    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'source' => StorageSource::class,
            'uploaded_by' => 'integer',
        ];
    }
}
