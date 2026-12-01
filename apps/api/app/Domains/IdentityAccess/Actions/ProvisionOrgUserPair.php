<?php

namespace App\Domains\IdentityAccess\Actions;

use App\Domains\IdentityAccess\Jobs\SendUserInviteJob;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Domains\UsersGroups\Support\OrgUserProfileFields;
use App\Models\Role;
use App\Models\TenantMembership;
use App\Models\User;
use App\Support\ActiveOrgTenant;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProvisionOrgUserPair
{
    public function __construct(
        private readonly SeedRbacCatalog $rbac,
        private readonly EnsureTenantMembership $memberships,
    ) {}

    /**
     * Ensure a login User exists for this User. New users get learner + invite.
     *
     * When an explicit password is given for a new login, it is set directly, the
     * login is usable immediately and no invite is queued.
     *
     * @return array{user: User, invited: bool, created: bool}
     */
    public function ensureUserForOrgUser(
        OrgUser $orgUser,
        string $tenantId,
        bool $queueInvite = true,
        ?string $password = null,
    ): array {
        $email = $this->normalizeEmail((string) $orgUser->email);
        if ($email === '') {
            throw ValidationException::withMessages([
                'email' => ['User email is required to provision a login.'],
            ]);
        }

        $user = $this->findOrgUserByEmail($email, $tenantId);
        $invited = false;
        $created = false;

        if ($user !== null && $password !== null) {
            throw ValidationException::withMessages([
                'email' => ['A login already exists for this org_user in this organization. Set the password from the org_user list instead.'],
            ]);
        }

        if ($user === null) {
            $this->rbac->ensureLearnerRole($tenantId);

            $name = trim(implode(' ', array_filter([
                $orgUser->first_name,
                $orgUser->last_name,
            ])));
            if ($name === '') {
                $name = $email;
            }

            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password ?? Str::random(40)),
                'tenant_id' => $tenantId,
                'must_set_password' => $password === null,
            ]);
            $user->forceFill([
                'email_verified_at' => now(),
                'disabled_at' => null,
                'department_id' => $orgUser->department_id,
                'department' => $orgUser->department,
            ])->save();

            $this->memberships->handle($user, $tenantId, [
                'department_id' => $orgUser->department_id,
                'department' => $orgUser->department,
            ]);

            $this->assignLearnerRole($user, $tenantId);

            if ($queueInvite && $password === null) {
                SendUserInviteJob::dispatch($user->id);
                $invited = true;
            }

            $this->linkOrgUserToUser($orgUser, $user);

            return ['user' => $user, 'invited' => $invited, 'created' => true];
        }

        $hadMembership = $user->belongsToTenant($tenantId, activeOnly: false);

        $this->memberships->handle($user, $tenantId, [
            'department_id' => $orgUser->department_id,
            'department' => $orgUser->department,
        ]);

        if ($user->disabled_at !== null && $orgUser->status === 'active') {
            $user->forceFill(['disabled_at' => null])->save();
        }

        if (! $this->hasOperatorRoles($user, $tenantId)) {
            $this->assignLearnerRole($user, $tenantId);
        }

        $this->linkOrgUserToUser($orgUser, $user);
        $this->syncUserDepartmentFromOrgUser($orgUser, $tenantId);

        if (! $hadMembership && $queueInvite && $user->must_set_password) {
            SendUserInviteJob::dispatch($user->id);
            $invited = true;
        }

        return ['user' => $user->fresh(['memberships']) ?? $user, 'invited' => $invited, 'created' => $created];
    }

    /**
     * Every organization account is a user. Ensure the account has a User in the given tenant,
     * linking an existing User by user id or email before creating a new one.
     */
    public function ensureOrgUserForAccount(User $user, ?string $tenantId = null): ?OrgUser
    {
        $tenantId = $tenantId ?? (is_string(tenant('id')) ? (string) tenant('id') : null)
            ?? $user->resolvedActiveTenantId()
            ?? (is_string($user->tenant_id) ? (string) $user->tenant_id : null);

        if ($tenantId === null || ! $user->belongsToTenant($tenantId)) {
            return null;
        }

        $existing = OrgUser::query()
            ->where('user_id', $user->id)
            ->first();

        if ($existing === null) {
            $email = $this->normalizeEmail((string) $user->email);
            $existing = OrgUser::query()
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();
        }

        if ($existing !== null) {
            $this->linkOrgUserToUser($existing, $user);

            return $existing;
        }

        $parts = preg_split('/\s+/', trim((string) $user->name), 2) ?: [];
        $email = $this->normalizeEmail((string) $user->email);
        $membership = $user->membershipFor($tenantId);

        $orgUser = OrgUser::query()->create([
            'email' => $email,
            'first_name' => $parts[0] ?? null,
            'last_name' => $parts[1] ?? null,
            'status' => 'active',
            'user_id' => $user->id,
            'joined_via' => OrgUserProfileFields::JOINED_VIA_ACCOUNT,
            'department_id' => $membership?->department_id,
            'department' => $membership?->department,
        ]);

        return $orgUser;
    }

    public function syncUserDepartmentFromOrgUser(OrgUser $orgUser, string $tenantId): void
    {
        if ($orgUser->user_id === null) {
            return;
        }

        $user = User::query()
            ->inTenant($tenantId)
            ->whereKey($orgUser->user_id)
            ->first();

        if ($user === null) {
            return;
        }

        $this->memberships->handle($user, $tenantId, [
            'department_id' => $orgUser->department_id,
            'department' => $orgUser->department,
        ]);
    }

    public function syncUserEmailFromOrgUser(string $tenantId, string $previousEmail, string $nextEmail): void
    {
        $from = $this->normalizeEmail($previousEmail);
        $to = $this->normalizeEmail($nextEmail);
        if ($from === '' || $to === '' || $from === $to) {
            return;
        }

        $user = User::query()
            ->inTenant($tenantId)
            ->whereRaw('LOWER(email) = ?', [$from])
            ->first();

        if ($user === null) {
            return;
        }

        $conflict = User::query()
            ->withEmail($to)
            ->where('tenant_id', $tenantId)
            ->where('id', '!=', $user->id)
            ->exists();

        if ($conflict) {
            throw ValidationException::withMessages([
                'email' => ['Cannot change user email: another login in this organization already uses that address.'],
            ]);
        }

        $user->forceFill(['email' => $to])->save();
    }

    public function onOrgUserDeactivated(OrgUser $orgUser, string $tenantId): void
    {
        // User surfaces gate on User.status; operators keep /org access.
        unset($orgUser, $tenantId);
    }

    public function onOrgUserDeleted(string $email, string $tenantId): void
    {
        $user = User::query()
            ->inTenant($tenantId, activeOnly: false)
            ->whereRaw('LOWER(email) = ?', [$this->normalizeEmail($email)])
            ->first();

        if ($user === null) {
            return;
        }

        setPermissionsTeamId($tenantId);
        try {
            if ($user->hasRole(OrgPermissionCatalog::LEARNER)) {
                $user->removeRole(OrgPermissionCatalog::LEARNER);
            }

            $remaining = $user->getRoleNames()->values()->all();
            if ($remaining === []) {
                $this->removeMembershipKeepingOthers($user, $tenantId);
            }
        } finally {
            setPermissionsTeamId(null);
        }
    }

    public function removeMembershipKeepingOthers(User $user, string $tenantId): void
    {
        TenantMembership::query()
            ->where('user_id', $user->id)
            ->where('tenant_id', $tenantId)
            ->delete();

        setPermissionsTeamId($tenantId);
        try {
            $user->syncRoles([]);
        } finally {
            setPermissionsTeamId(null);
        }

        $remaining = $user->memberships()->active()->get();
        if ($remaining->isEmpty()) {
            // Keep tenant_id: the login stays bound to this organization (disabled), so it can be
            // re-linked later and never becomes a platform account that could clash with a staff email.
            $user->forceFill([
                'department_id' => null,
                'department' => null,
                'disabled_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();

            if (ActiveOrgTenant::matches($tenantId)) {
                ActiveOrgTenant::clear();
            }

            return;
        }

        $next = $remaining->first();
        if ($user->tenant_id === $tenantId) {
            $user->forceFill([
                'tenant_id' => $next->tenant_id,
                'department_id' => $next->department_id,
                'department' => $next->department,
            ])->save();
        }

        if (ActiveOrgTenant::matches($tenantId)) {
            ActiveOrgTenant::set($remaining->count() === 1 ? $remaining->first()->tenant_id : null);
        }
    }

    public function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * The login this organization uses for an email. Other organizations may have their own login
     * with the same email, and those are never touched from here.
     */
    public function findOrgUserByEmail(string $email, string $tenantId): ?User
    {
        return User::query()
            ->withEmail($this->normalizeEmail($email))
            ->where('tenant_id', $tenantId)
            ->first();
    }

    public function linkOrgUserToUser(OrgUser $orgUser, User $user): void
    {
        if ((int) $orgUser->user_id === (int) $user->id) {
            return;
        }

        $orgUser->forceFill(['user_id' => $user->id])->save();
    }

    private function assignLearnerRole(User $user, string $tenantId): void
    {
        $this->rbac->ensureLearnerRole($tenantId);

        setPermissionsTeamId($tenantId);
        try {
            $role = Role::findOrCreate(OrgPermissionCatalog::LEARNER, OrgPermissionCatalog::GUARD);
            if (! $user->hasRole($role)) {
                $user->assignRole($role);
            }
        } finally {
            setPermissionsTeamId(null);
        }
    }

    private function hasOperatorRoles(User $user, string $tenantId): bool
    {
        setPermissionsTeamId($tenantId);
        try {
            $roles = $user->getRoleNames()->values()->all();
        } finally {
            setPermissionsTeamId(null);
        }

        foreach ($roles as $role) {
            if ($role !== OrgPermissionCatalog::LEARNER) {
                return true;
            }
        }

        return false;
    }
}
