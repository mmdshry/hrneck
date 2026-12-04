<?php

namespace App\Domains\IdentityAccess\Actions;

use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Facades\Tenancy;

class MoveUserToOrganization
{
    public function __construct(
        private readonly SeedRbacCatalog $rbac,
        private readonly EnsureTenantMembership $memberships,
        private readonly ProvisionOrgUserPair $provision,
    ) {}

    /**
     * Move an existing login to another organization and make them an organization admin there.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(User $user, string $destinationTenantId, array $data, ?string $password = null): User
    {
        if (! Tenant::query()->whereKey($destinationTenantId)->exists()) {
            throw ValidationException::withMessages([
                'tenant_id' => ['Organization not found.'],
            ]);
        }

        $email = $this->provision->normalizeEmail((string) ($data['email'] ?? $user->email));
        $taken = User::query()
            ->withEmail($email)
            ->where('tenant_id', $destinationTenantId)
            ->whereKeyNot($user->id)
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages([
                'tenant_id' => ['A user with this email already belongs to this organization.'],
            ]);
        }

        $previousTenantId = is_string($user->tenant_id) && $user->tenant_id !== ''
            ? $user->tenant_id
            : null;

        return DB::connection($user->getConnectionName())->transaction(function () use ($user, $destinationTenantId, $data, $password, $email, $previousTenantId): User {
            $this->applyProfile($user, $data, $password);
            $user->forceFill([
                'email' => $email,
                'tenant_id' => $destinationTenantId,
                'department_id' => null,
                'department' => null,
            ])->save();

            TenantMembership::query()
                ->where('user_id', $user->id)
                ->where('tenant_id', '!=', $destinationTenantId)
                ->whereNull('disabled_at')
                ->update(['disabled_at' => now()]);

            $this->memberships->handle($user->fresh() ?? $user, $destinationTenantId, [
                'department_id' => null,
                'department' => null,
            ]);

            $this->clearTeamRoles($user, $previousTenantId);
            $this->assignOrgAdmin($user, $destinationTenantId);

            $destinationOrgUser = $this->inTenant($destinationTenantId, function () use ($user, $destinationTenantId): ?OrgUser {
                $account = $user->fresh() ?? $user;
                $account->unsetRelation('memberships');
                $orgUser = $this->provision->ensureOrgUserForAccount($account, $destinationTenantId);
                if ($orgUser !== null && $orgUser->status !== 'active') {
                    $orgUser->forceFill(['status' => 'active'])->save();
                }

                return $orgUser;
            });

            if (! $destinationOrgUser instanceof OrgUser) {
                throw ValidationException::withMessages([
                    'tenant_id' => ['Could not provision the user in the selected organization.'],
                ]);
            }

            if ($previousTenantId !== null && $previousTenantId !== $destinationTenantId) {
                $this->inTenant($previousTenantId, function () use ($user, $email): void {
                    $orgUser = OrgUser::query()->where('user_id', $user->id)->first();
                    if ($orgUser === null) {
                        $orgUser = OrgUser::query()->whereRaw('LOWER(email) = ?', [$email])->first();
                    }
                    if ($orgUser !== null) {
                        $orgUser->forceFill(['status' => 'inactive'])->save();
                    }
                });
            }

            return $user->fresh() ?? $user;
        });
    }

    /**
     * Turn an existing login into platform staff and disable every active organization membership.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, mixed>  $roles
     */
    public function releaseToPlatform(User $user, array $data, ?string $password, array $roles): User
    {
        return DB::connection($user->getConnectionName())->transaction(function () use ($user, $data, $password, $roles): User {
            $memberships = TenantMembership::query()
                ->where('user_id', $user->id)
                ->whereNull('disabled_at')
                ->get();

            foreach ($memberships as $membership) {
                $this->clearTeamRoles($user, $membership->tenant_id);
                $membership->forceFill(['disabled_at' => now()])->save();
            }

            $this->applyProfile($user, $data, $password);
            $user->tenant_id = null;
            $user->save();

            setPermissionsTeamId(null);
            $user->unsetRelation('roles');
            try {
                $user->syncRoles($this->roleNames($roles));
            } finally {
                $user->unsetRelation('roles');
            }

            return $user->fresh() ?? $user;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyProfile(User $user, array $data, ?string $password): void
    {
        unset($data['tenant_id'], $data['roles'], $data['password']);
        $user->fill($data);
        if (filled($password)) {
            $user->password = Hash::make($password);
        }
        if ($user->email_verified_at === null) {
            $user->email_verified_at = now();
        }
    }

    private function clearTeamRoles(User $user, ?string $tenantId): void
    {
        $previous = getPermissionsTeamId();
        setPermissionsTeamId($tenantId);
        $user->unsetRelation('roles');

        try {
            $user->syncRoles([]);
        } finally {
            $user->unsetRelation('roles');
            setPermissionsTeamId($previous);
        }
    }

    private function assignOrgAdmin(User $user, string $tenantId): void
    {
        $this->rbac->ensureOrgAdminRole($tenantId);

        $previous = getPermissionsTeamId();
        setPermissionsTeamId($tenantId);
        $user->unsetRelation('roles');

        try {
            $user->syncRoles([OrgPermissionCatalog::ORG_ADMIN]);
        } finally {
            $user->unsetRelation('roles');
            setPermissionsTeamId($previous);
        }
    }

    /**
     * @param  array<int, mixed>  $roles
     * @return list<string>
     */
    private function roleNames(array $roles): array
    {
        $names = [];
        foreach ($roles as $role) {
            if (is_string($role) && $role !== '') {
                $names[] = $role;
            }
        }

        return $names;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null
     */
    private function inTenant(string $tenantId, callable $callback): mixed
    {
        $was = tenant('id');
        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            return null;
        }

        if ($was !== $tenantId) {
            Tenancy::initialize($tenant);
        }

        try {
            return $callback();
        } finally {
            if ($was !== $tenantId) {
                if (is_string($was) && $was !== '') {
                    $previous = Tenant::query()->find($was);
                    if ($previous instanceof Tenant) {
                        Tenancy::initialize($previous);
                    } else {
                        Tenancy::end();
                    }
                } else {
                    Tenancy::end();
                }
            }
        }
    }
}
