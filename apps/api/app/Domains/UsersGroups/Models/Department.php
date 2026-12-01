<?php

namespace App\Domains\UsersGroups\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $name
 * @property bool $is_active
 */
class Department extends Model
{
    protected $fillable = [
        'name',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<OrgUser, $this> */
    public function orgUsers(): HasMany
    {
        return $this->hasMany(OrgUser::class);
    }
}
