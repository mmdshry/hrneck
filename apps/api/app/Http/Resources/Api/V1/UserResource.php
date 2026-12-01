<?php

namespace App\Http\Resources\Api\V1;

use App\Domains\IdentityAccess\Actions\ListSignInOrganizations;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Subscriptions\Support\TenantEntitlements;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Domains\UsersGroups\Support\ResolveActiveOrgUser;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Support\ActiveOrgTenant;
use App\Support\AppLocale;
use App\Support\StaffTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Stancl\Tenancy\Facades\Tenancy;

/** @mixin User */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Resolve staff flags before loading Spatie relations — wrong team context
        // can cache empty roles and break isPlatformStaff().
        $isPlatformStaff = $this->resource->isPlatformStaff();
        $isSuperAdminIdentity = $this->resource->isPlatformSuperAdminIdentity();
        $staffTenantId = StaffTenant::id();
        $actingInTenant = $isPlatformStaff && is_string($staffTenantId) && $staffTenantId !== '';

        if (! $this->resource->relationLoaded('memberships')) {
            $this->resource->load(['memberships.tenant']);
        } else {
            $this->resource->loadMissing('memberships.tenant');
        }

        $activeTenantId = $actingInTenant
            ? $staffTenantId
            : $this->resource->resolvedActiveTenantId();

        $membership = is_string($activeTenantId) && $activeTenantId !== ''
            ? $this->resource->membershipFor($activeTenantId)
            : null;

        $previousTeam = getPermissionsTeamId();
        if (is_string($activeTenantId) && $activeTenantId !== '') {
            setPermissionsTeamId($activeTenantId);
        } else {
            setPermissionsTeamId(null);
        }

        $includePermissions = $request->is('api/v1/auth/*')
            || $request->is('api/v1/auth')
            || $request->routeIs('api.v1.auth.*');

        try {
            // Auth/me must expand permissions under the correct team. List endpoints may keep an
            // eager-loaded roles relation to avoid N+1, but empty/stale relations must be wiped.
            $rolesEager = $this->resource->relationLoaded('roles')
                && $this->resource->getRelation('roles')->isNotEmpty()
                && ! $includePermissions;

            if (! $rolesEager && method_exists($this->resource, 'unsetRelation')) {
                $this->resource->unsetRelation('roles');
                $this->resource->unsetRelation('permissions');
            }

            $roles = method_exists($this->resource, 'getRoleNames')
                ? $this->getRoleNames()->values()->all()
                : [];
            $permissions = $includePermissions && method_exists($this->resource, 'getAllPermissions')
                ? $this->getAllPermissions()->pluck('name')->values()->all()
                : [];
        } finally {
            setPermissionsTeamId($previousTeam);
        }

        if ($isSuperAdminIdentity) {
            // The platform super admin email ignores its organization roles and holds the full catalog in every tenant.
            $roles = [OrgPermissionCatalog::PLATFORM_SUPER_ADMIN];
            if ($includePermissions) {
                $permissions = OrgPermissionCatalog::all();
            }
        }

        if ($includePermissions && $actingInTenant) {
            // Expose the same list the Gate uses so the SPA never disagrees with the API.
            $permissions = array_values(array_unique(array_merge(
                $permissions,
                OrgPermissionCatalog::staffTenantPermissionsFor($this->resource),
            )));
        }

        $hasOrgAccess = $includePermissions
            && array_intersect($permissions, OrgPermissionCatalog::workspacePermissions()) !== [];

        $hasAvatar = filled($this->avatar_path);
        $viewerId = $request->user()?->id;
        $selfStream = $hasAvatar && (
            $request->is('api/v1/auth/me')
            || $request->is('api/v1/auth/avatar')
            || ($viewerId !== null && (int) $viewerId === (int) $this->id)
        );

        $orgUserFields = $this->linkedOrgUserFields($activeTenantId);

        // Plan and usage are only exposed on auth routes (like permissions), not on user lists.
        $subscription = $includePermissions && is_string($activeTenantId) && $activeTenantId !== ''
            ? app(TenantEntitlements::class)->summary($activeTenantId)
            : null;

        $memberships = $this->resource->memberships
            ->filter(fn (TenantMembership $m): bool => $m->isActive())
            ->values()
            ->map(function (TenantMembership $m): array {
                $tenant = $m->relationLoaded('tenant') ? $m->tenant : null;

                return [
                    'tenant_id' => $m->tenant_id,
                    'name' => $tenant->name ?? $m->tenant_id,
                    'department_id' => $m->department_id,
                    'department' => $m->department,
                ];
            })
            ->all();

        // Auth routes list the other same-email logins too, so the SPA can offer every organization after sign-in.
        $organizations = app(ListSignInOrganizations::class)->handle(
            $this->resource,
            includeSameEmailLogins: $includePermissions,
        );

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'tenant_id' => $activeTenantId,
            'department_id' => $membership->department_id ?? $this->department_id,
            'department' => $membership->department ?? $this->department,
            'job_title' => $orgUserFields['job_title'],
            'org_user_department' => $orgUserFields['org_user_department'],
            'avatar_path' => $this->avatar_path,
            'avatar_url' => $hasAvatar
                ? ($selfStream
                    ? '/api/v1/auth/avatar'
                    : '/api/v1/org/users/'.$this->id.'/avatar')
                : null,
            'locale' => AppLocale::normalize(is_string($this->locale) ? $this->locale : null),
            'mfa_enabled' => (bool) $this->mfa_enabled,
            'mfa_totp_enabled' => is_string($this->mfa_secret) && $this->mfa_secret !== '',
            'roles' => $roles,
            'permissions' => $permissions,
            'has_org_access' => $hasOrgAccess,
            'is_platform_staff' => $isPlatformStaff,
            'staff_tenant_id' => $actingInTenant ? $staffTenantId : null,
            'acting_in_tenant' => $actingInTenant,
            'memberships' => $memberships,
            'organizations' => $organizations,
            'needs_org_selection' => $this->resource->needsOrgSelection($organizations),
            'active_tenant_id' => ActiveOrgTenant::id(),
            'subscription' => $subscription,
        ];
    }

    /**
     * @return array{job_title: string|null, org_user_department: string|null}
     */
    private function linkedOrgUserFields(?string $tenantId): array
    {
        $empty = ['job_title' => null, 'org_user_department' => null];
        if (! is_string($tenantId) || $tenantId === '') {
            return $empty;
        }

        if ($this->resource->relationLoaded('linkedOrgUser')) {
            $orgUser = $this->resource->getRelation('linkedOrgUser');
            if (! $orgUser instanceof OrgUser) {
                return $empty;
            }

            return [
                'job_title' => is_string($orgUser->job_title) && $orgUser->job_title !== ''
                    ? $orgUser->job_title
                    : null,
                'org_user_department' => is_string($orgUser->department) && $orgUser->department !== ''
                    ? $orgUser->department
                    : null,
            ];
        }

        $was = tenant('id');
        $initialized = false;

        try {
            if ($was !== $tenantId) {
                $tenant = Tenant::query()->find($tenantId);
                if ($tenant === null) {
                    return $empty;
                }
                Tenancy::initialize($tenant);
                $initialized = true;
            }

            $orgUser = app(ResolveActiveOrgUser::class)->forUser($this->resource);
            if ($orgUser === null) {
                return $empty;
            }

            return [
                'job_title' => is_string($orgUser->job_title) && $orgUser->job_title !== ''
                    ? $orgUser->job_title
                    : null,
                'org_user_department' => is_string($orgUser->department) && $orgUser->department !== ''
                    ? $orgUser->department
                    : null,
            ];
        } finally {
            if ($initialized) {
                if (is_string($was) && $was !== '') {
                    $previous = Tenant::query()->find($was);
                    if ($previous) {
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
