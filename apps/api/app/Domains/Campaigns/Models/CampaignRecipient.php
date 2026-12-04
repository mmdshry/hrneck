<?php

namespace App\Domains\Campaigns\Models;

use App\Domains\UsersGroups\Models\OrgUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $org_user_id
 * @property Carbon|null $sent_at
 * @property Carbon|null $opened_at
 * @property Carbon|null $clicked_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $reported_at
 * @property-read Campaign|null $campaign
 * @property-read OrgUser|null $orgUser
 */
class CampaignRecipient extends Model
{
    protected $fillable = [
        'campaign_id',
        'org_user_id',
        'tracking_token',
        'status',
        'sent_at',
        'opened_at',
        'clicked_at',
        'submitted_at',
        'reported_at',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'opened_at' => 'datetime',
            'clicked_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reported_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** @return BelongsTo<OrgUser, $this> */
    public function orgUser(): BelongsTo
    {
        return $this->belongsTo(OrgUser::class);
    }
}
