<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Actions\SeedRbacCatalog;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;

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
