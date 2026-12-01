<?php

namespace App\Domains\Notifications\Support;

use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\User;

final class ResolveUsersFromOrgUsers
{
    /**
     * @param  list<int>  $orgUserIds
     * @return list<int>
     */
    public function handle(array $orgUserIds): array
    {
        if ($orgUserIds === []) {
            return [];
        }

        $emails = OrgUser::query()
            ->whereIn('id', $orgUserIds)
            ->pluck('email')
            ->filter()
            ->map(fn ($email) => strtolower(trim((string) $email)))
            ->unique()
            ->values()
            ->all();

        if ($emails === []) {
            return [];
        }

        $tenantId = is_string(tenant('id')) ? (string) tenant('id') : null;
        if ($tenantId === null || $tenantId === '') {
            return [];
        }

        return User::query()
            ->inTenant($tenantId)
            ->get(['id', 'email'])
            ->filter(function (User $user) use ($emails): bool {
                return in_array(strtolower(trim((string) $user->email)), $emails, true);
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
