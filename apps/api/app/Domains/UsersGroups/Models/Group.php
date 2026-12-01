<?php

namespace App\Domains\UsersGroups\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Group extends Model
{
    protected $fillable = ['name', 'status', 'source', 'external_id'];

    public function orgUsers(): BelongsToMany
    {
        return $this->belongsToMany(OrgUser::class);
    }
}
