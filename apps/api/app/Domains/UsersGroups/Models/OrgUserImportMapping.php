<?php

namespace App\Domains\UsersGroups\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property array<string, string|null> $column_map
 * @property Carbon|null $updated_at
 */
class OrgUserImportMapping extends Model
{
    protected $fillable = [
        'name',
        'column_map',
    ];

    protected function casts(): array
    {
        return [
            'column_map' => 'array',
        ];
    }
}
