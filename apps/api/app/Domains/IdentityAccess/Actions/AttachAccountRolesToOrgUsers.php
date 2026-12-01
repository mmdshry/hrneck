<?php

namespace App\Domains\IdentityAccess\Actions;

use App\Domains\UsersGroups\Models\OrgUser;
use Illuminate\Support\Collection;

/**
 * Sets `account_roles` (role names in one organization) on each user's linked login.
 * Used by the user list, the user detail and the live snapshot so all three agree.
 */
final class AttachAccountRolesToOrgUsers
{
    public function __construct(private ListAccountRoleNames $roles) {}

    /**
     * @param  Collection<int, OrgUser>  $orgUsers
     */
    public function handle(Collection $orgUsers, string $tenantId): void
    {
        $userIds = $orgUsers
            ->pluck('user_id')
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $rolesByUser = $this->roles->handle($userIds, $tenantId);

        foreach ($orgUsers as $orgUser) {
            $orgUser->setAttribute('account_roles', $rolesByUser[(int) $orgUser->user_id] ?? []);
        }
    }
}
