<?php

namespace App\Domains\UsersGroups\Support;

use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class ResolveActiveOrgUser
{
    public function idForUser(?User $user): ?int
    {
        $orgUser = $this->forUser($user);

        return $orgUser?->id;
    }

    public function forUser(?User $user): ?OrgUser
    {
        if ($user === null) {
            return null;
        }

        if ($user->relationLoaded('linkedOrgUser')) {
            $linked = $user->getRelation('linkedOrgUser');

            return $linked instanceof OrgUser ? $linked : null;
        }

        $byUserId = OrgUser::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first();

        if ($byUserId !== null) {
            return $byUserId;
        }

        $email = strtolower(trim((string) $user->email));
        if ($email === '') {
            return null;
        }

        return OrgUser::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('status', 'active')
            ->first();
    }

    /**
     * Batch-resolve active users for a user collection (avoids N+1 in list serializers).
     *
     * @param  iterable<int, User>  $users
     * @return Collection<int, OrgUser|null> keyed by user id
     */
    public function mapForUsers(iterable $users): Collection
    {
        $collection = Collection::make($users)->values();
        if ($collection->isEmpty()) {
            return collect();
        }

        $userIds = $collection->pluck('id')->map(fn ($id) => (int) $id)->all();
        $emails = $collection
            ->map(fn (User $user): string => strtolower(trim((string) $user->email)))
            ->filter(fn (string $email): bool => $email !== '')
            ->unique()
            ->values()
            ->all();

        $byUserId = OrgUser::query()
            ->whereIn('user_id', $userIds)
            ->where('status', 'active')
            ->get()
            ->keyBy(fn (OrgUser $orgUser): int => (int) $orgUser->user_id);

        $byEmail = $emails === []
            ? collect()
            : OrgUser::query()
                ->where('status', 'active')
                ->where(function ($query) use ($emails): void {
                    foreach ($emails as $index => $email) {
                        if ($index === 0) {
                            $query->whereRaw('LOWER(email) = ?', [$email]);
                        } else {
                            $query->orWhereRaw('LOWER(email) = ?', [$email]);
                        }
                    }
                })
                ->get()
                ->keyBy(fn (OrgUser $orgUser): string => strtolower(trim((string) $orgUser->email)));

        return $collection->mapWithKeys(function (User $user) use ($byUserId, $byEmail): array {
            $orgUser = $byUserId->get((int) $user->id);
            if ($orgUser === null) {
                $email = strtolower(trim((string) $user->email));
                $orgUser = $email !== '' ? $byEmail->get($email) : null;
            }

            return [(int) $user->id => $orgUser];
        });
    }

    /**
     * @param  iterable<int, User>  $users
     */
    public function attachLinkedOrgUsers(iterable $users): void
    {
        $map = $this->mapForUsers($users);
        foreach ($users as $user) {
            $user->setRelation('linkedOrgUser', $map->get((int) $user->id));
        }
    }

    /**
     * Block user surfaces when a matching User exists but is inactive.
     */
    public function assertOrgUserAccessAllowed(?User $user): void
    {
        if ($user === null) {
            return;
        }

        $orgUser = OrgUser::query()
            ->where('user_id', $user->id)
            ->first();

        if ($orgUser === null) {
            $email = strtolower(trim((string) $user->email));
            if ($email === '') {
                return;
            }

            $orgUser = OrgUser::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();
        }

        if ($orgUser !== null && $orgUser->status !== 'active') {
            throw ValidationException::withMessages([
                'email' => ['This user profile is inactive. Contact your administrator.'],
            ]);
        }
    }
}
