<?php

namespace App\Domains\Campaigns\Actions;

use App\Domains\UsersGroups\Models\Group;
use App\Domains\UsersGroups\Models\OrgUser;
use Illuminate\Validation\ValidationException;

class ResolveCampaignAudience
{
    /**
     * Merge explicit user IDs with members of the given groups.
     * Inactive users are excluded.
     *
     * @param  list<int|string>  $orgUserIds
     * @param  list<int|string>  $groupIds
     * @return list<int>
     */
    public function handle(array $orgUserIds = [], array $groupIds = []): array
    {
        $resolved = array_map('intval', $orgUserIds);

        if ($groupIds !== []) {
            $fromGroups = Group::query()
                ->whereIn('id', array_map('intval', $groupIds))
                ->with('orgUsers:id')
                ->get()
                ->flatMap(fn (Group $group) => $group->orgUsers->pluck('id'))
                ->map(fn ($id) => (int) $id)
                ->all();

            $resolved = array_merge($resolved, $fromGroups);
        }

        $resolved = array_values(array_unique(array_filter($resolved, fn (int $id) => $id > 0)));

        if ($resolved === []) {
            throw ValidationException::withMessages([
                'org_user_ids' => ['Select at least one org_user or a group that has members.'],
            ]);
        }

        $activeIds = OrgUser::query()
            ->whereIn('id', $resolved)
            ->where('status', 'active')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($activeIds === []) {
            throw ValidationException::withMessages([
                'org_user_ids' => ['Select at least one active org_user or a group with active members.'],
            ]);
        }

        return $activeIds;
    }
}
