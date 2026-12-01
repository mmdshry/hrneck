<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Actions\SeedRbacCatalog;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

/**
 * @param  list<string>  $permissions
 */
function assignableCreateRole(string $name, array $permissions): Role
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

function assignableHrManager(): User
{
    $rbac = app(SeedRbacCatalog::class);
    $rbac->ensureOrgAdminRole('itneck');
    $rbac->ensureLearnerRole('itneck');
    $rbac->ensureTemplateRoles('itneck');

    $user = app(CreateOrgUser::class)->handle(
        'itneck',
        'HR manager',
        'assignable.hr@itneck.test',
        'DemoPass!234',
        [],
    );

    setPermissionsTeamId('itneck');
    $user->assignRole('hr_manager');
    setPermissionsTeamId(null);

    return $user;
}

/**
 * @param  list<int, array<string, mixed>>  $roles
 * @return Collection<int, string>
 */
function assignableRoleNames(array $roles): Collection
{
    return collect($roles)->pluck('name');
}

test('a user manager sees only the roles they can grant, without permission sets', function () {
    $hrManager = assignableHrManager();
    assignableCreateRole('groups_viewer', [OrgPermissionCatalog::GROUPS_VIEW]);
    assignableCreateRole('desk_only', [OrgPermissionCatalog::TICKETING_ADMIN]);

    $response = $this->actingAs($hrManager)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/users/assignable-roles')
        ->assertOk();

    $roles = $response->json('data');
    expect($roles)->toBeArray()->not->toBeEmpty();
    foreach ($roles as $role) {
        expect($role)->toHaveKeys(['id', 'name'])->not->toHaveKey('permissions');
    }

    $names = assignableRoleNames($roles);
    expect($names)->toContain('learner', 'hr_manager', 'groups_viewer')
        ->not->toContain('org_admin', 'desk_only');

    $this->actingAs($hrManager)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/roles')
        ->assertForbidden();
});

test('members who cannot manage users cannot list assignable roles', function () {
    $viewer = app(CreateOrgUser::class)->handle(
        'itneck',
        'Reports viewer',
        'assignable.viewer@itneck.test',
        'DemoPass!234',
        [],
    );
    assignableCreateRole('reports_reader', [OrgPermissionCatalog::REPORTS_VIEW]);

    setPermissionsTeamId('itneck');
    $viewer->syncRoles(['reports_reader']);
    setPermissionsTeamId(null);

    $this->actingAs($viewer)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/users/assignable-roles')
        ->assertForbidden();
});

test('an org admin can assign the org admin role', function () {
    $names = assignableRoleNames(
        $this->actingAs(orgAdmin())
            ->withHeader('X-Tenant', 'itneck')
            ->getJson('/api/v1/org/users/assignable-roles')
            ->assertOk()
            ->json('data'),
    );

    expect($names)->toContain('org_admin', 'learner');
});

/**
 * A platform super admin with no tenant membership, the same shape StaffTenantContextTest uses.
 */
function assignablePlatformSuperAdmin(): User
{
    $user = User::query()->create([
        'name' => 'Assignable Platform Admin',
        'email' => 'assignable.platform-'.uniqid('', true).'@hrneck.test',
        'password' => Hash::make('DemoPass!234'),
        'tenant_id' => null,
    ]);
    $user->forceFill(['email_verified_at' => now()])->save();

    setPermissionsTeamId(null);
    $user->syncRoles([OrgPermissionCatalog::PLATFORM_SUPER_ADMIN]);
    setPermissionsTeamId(null);

    return $user;
}

test('a platform super admin in an entered tenant sees and assigns org admin', function () {
    $staff = assignablePlatformSuperAdmin();
    $origin = ['Origin' => 'http://hrneck.test'];

    $this->actingAs($staff)
        ->withHeaders($origin)
        ->postJson('/api/v1/msp/tenants/itneck/enter')
        ->assertOk();

    $names = assignableRoleNames(
        $this->actingAs($staff)
            ->withHeaders($origin + ['X-Tenant' => 'itneck'])
            ->getJson('/api/v1/org/users/assignable-roles')
            ->assertOk()
            ->json('data'),
    );
    expect($names)->toContain('org_admin', 'learner');

    $orgUser = app(CreateOrgUser::class)->handle(
        'itneck',
        'Promotion user',
        'assignable.promotion@itneck.test',
        'DemoPass!234',
        [],
    );

    $this->actingAs($staff)
        ->withHeaders($origin + ['X-Tenant' => 'itneck'])
        ->putJson('/api/v1/org/users/'.$orgUser->id.'/roles', ['roles' => ['org_admin']])
        ->assertOk();

    setPermissionsTeamId('itneck');
    expect($orgUser->fresh()->getRoleNames()->all())->toContain('org_admin');
    setPermissionsTeamId(null);
});

test('a platform super admin can assign org admin without entering the tenant', function () {
    $staff = assignablePlatformSuperAdmin();

    $names = assignableRoleNames(
        $this->actingAs($staff)
            ->withHeader('X-Tenant', 'itneck')
            ->getJson('/api/v1/org/users/assignable-roles')
            ->assertOk()
            ->json('data'),
    );
    expect($names)->toContain('org_admin');

    $orgUser = app(CreateOrgUser::class)->handle(
        'itneck',
        'Unentered user',
        'assignable.unentered@itneck.test',
        'DemoPass!234',
        [],
    );

    $this->actingAs($staff)
        ->withHeader('X-Tenant', 'itneck')
        ->putJson('/api/v1/org/users/'.$orgUser->id.'/roles', ['roles' => ['org_admin']])
        ->assertOk();

    setPermissionsTeamId('itneck');
    expect($orgUser->fresh()->getRoleNames()->all())->toContain('org_admin');
    setPermissionsTeamId(null);
});

test('a platform super admin in an entered tenant can remove org admin from a user', function () {
    $staff = assignablePlatformSuperAdmin();
    $origin = ['Origin' => 'http://hrneck.test'];

    $this->actingAs($staff)
        ->withHeaders($origin)
        ->postJson('/api/v1/msp/tenants/itneck/enter')
        ->assertOk();

    $orgUser = app(CreateOrgUser::class)->handle(
        'itneck',
        'Demotion user',
        'assignable.demotion@itneck.test',
        'DemoPass!234',
        [],
    );
    setPermissionsTeamId('itneck');
    $orgUser->syncRoles(['org_admin']);
    setPermissionsTeamId(null);

    $this->actingAs($staff)
        ->withHeaders($origin + ['X-Tenant' => 'itneck'])
        ->putJson('/api/v1/org/users/'.$orgUser->id.'/roles', ['roles' => ['learner']])
        ->assertOk();

    setPermissionsTeamId('itneck');
    expect($orgUser->fresh()->getRoleNames()->all())->not->toContain('org_admin');
    setPermissionsTeamId(null);
});
