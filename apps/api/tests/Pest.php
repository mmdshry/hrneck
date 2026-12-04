<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Subscriptions\Models\SubscriptionPlan;
use App\Domains\Subscriptions\Models\TenantSubscription;
use App\Domains\Subscriptions\Support\SubscriptionStatus;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonInterface;
use Stancl\Tenancy\Facades\Tenancy;
use Tests\Support\ParallelTenantDatabases;
use Tests\Support\RefreshTestingTenancy;
use Tests\TestCase;

ParallelTenantDatabases::applyCurrentProcessPrefix();

pest()->extend(TestCase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

/*
|--------------------------------------------------------------------------
| Feature tenancy bootstrap
|--------------------------------------------------------------------------
|
| Migrate + TestingTenancySeeder once per process. Central DB uses
| RefreshDatabase transactions. Tenant DBs truncate only the tables written
| by the previous test, and re-seed the fixture when one of those was fixture data.
|
*/
uses(RefreshTestingTenancy::class)->in('Feature');

/**
 * Demo organization admin for tenant "itneck" (seeded by TestingTenancySeeder).
 */
function orgAdmin(string $tenantId = 'itneck'): User
{
    return User::query()->where('email', 'admin@'.$tenantId.'.test')->firstOrFail();
}

/**
 * The Users-list record (`org_users.id`) linked to a sign-in account. Routes that act on a
 * user record (`/org/users/{orgUser}`) take this id, while role routes take the login id.
 */
function orgUserRecordIdFor(User $user, string $tenantId = 'itneck'): int
{
    $wasInitialized = tenancy()->initialized;
    if (! $wasInitialized) {
        Tenancy::initialize(Tenant::query()->findOrFail($tenantId));
    }

    $orgUserId = (int) OrgUser::query()->where('user_id', $user->id)->value('id');

    if (! $wasInitialized) {
        Tenancy::end();
    }

    return $orgUserId;
}

/**
 * Platform super admin (Filament / MSP).
 */
function platformAdmin(): User
{
    return User::query()->where('email', config('brand.demo_admin_email'))->firstOrFail();
}

/**
 * Body of a password sign-in on an organization's own address. The web app sends the organization of the host as `tenant`.
 *
 * @return array{email: string, password: string, tenant: string, scope: string}
 */
function tenantLoginBody(string $tenant, string $email, string $password): array
{
    return ['email' => $email, 'password' => $password, 'tenant' => $tenant, 'scope' => 'tenant'];
}

/**
 * Body of a password sign-in on the platform staff host (app.{base}), for accounts that have no organization.
 *
 * @return array{email: string, password: string, scope: string}
 */
function staffLoginBody(string $email, string $password): array
{
    return ['email' => $email, 'password' => $password, 'scope' => 'platform'];
}

/**
 * @param  list<string>  $permissions
 */
function rbacCreateRole(string $name, array $permissions): Role
{
    setPermissionsTeamId('itneck');
    $role = Role::create([
        'name' => $name,
        'guard_name' => OrgPermissionCatalog::GUARD,
        config('permission.column_names.team_foreign_key') => 'itneck',
    ]);
    $role->syncPermissions($permissions);
    setPermissionsTeamId(null);

    return $role;
}

/**
 * Creates an itneck member whose only access comes from one custom role.
 *
 * @param  list<string>  $permissions
 */
function rbacMemberWith(string $email, string $roleName, array $permissions): User
{
    $user = app(CreateOrgUser::class)->handle('itneck', $roleName.' member', $email, 'DemoPass!234', []);
    $role = rbacCreateRole($roleName, $permissions);

    setPermissionsTeamId('itneck');
    $user->syncRoles([$role]);
    setPermissionsTeamId(null);

    return $user;
}

/**
 * Points the seeded "itneck" organization at a plan, creating or replacing its subscription row.
 */
function setItneckSubscription(
    SubscriptionPlan $plan,
    SubscriptionStatus $status = SubscriptionStatus::Active,
    ?CarbonInterface $date = null,
): void {
    TenantSubscription::query()->updateOrCreate(
        ['tenant_id' => 'itneck'],
        [
            'subscription_plan_id' => $plan->getKey(),
            'status' => $status,
            'starts_at' => now(),
            'trial_ends_at' => $status === SubscriptionStatus::Trial ? $date : null,
            'ends_at' => $status === SubscriptionStatus::Active ? $date : null,
        ],
    );
}
