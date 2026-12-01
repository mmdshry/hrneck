<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Models\Role;
use App\Models\User;

/**
 * @param  list<string>  $permissions
 */
function orgUserGuardMemberWith(string $email, string $roleName, array $permissions): User
{
    $user = app(CreateOrgUser::class)->handle('itneck', $roleName.' member', $email, 'DemoPass!234', []);

    setPermissionsTeamId('itneck');
    $role = Role::create([
        'name' => $roleName,
        'guard_name' => OrgPermissionCatalog::GUARD,
        config('permission.column_names.team_foreign_key') => 'itneck',
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);
    setPermissionsTeamId(null);

    return $user;
}

/**
 * An HR manager: manages users and users, but does not hold the full org_admin catalog.
 */
function orgUserGuardHrManager(): User
{
    return orgUserGuardMemberWith('hr.manager@itneck.test', 'hr_guard_manager', [
        OrgPermissionCatalog::USERS_MANAGE,
        OrgPermissionCatalog::USERS_VIEW,
        OrgPermissionCatalog::USERS_MANAGE,
        OrgPermissionCatalog::USERS_VIEW,
        OrgPermissionCatalog::REPORTS_VIEW,
    ]);
}

test('an HR manager cannot demote an org admin to a lower role', function () {
    $hrManager = orgUserGuardHrManager();
    $orgAdmin = orgAdmin();

    $this->actingAs($hrManager)
        ->withHeader('X-Tenant', 'itneck')
        ->putJson('/api/v1/org/users/'.$orgAdmin->id.'/roles', ['roles' => ['hr_guard_manager']])
        ->assertForbidden();

    setPermissionsTeamId('itneck');
    expect($orgAdmin->fresh()->getRoleNames()->all())
        ->toContain(OrgPermissionCatalog::ORG_ADMIN);
    setPermissionsTeamId(null);
});

test('an HR manager cannot edit an org admin', function () {
    $hrManager = orgUserGuardHrManager();
    $orgAdmin = orgAdmin();
    $originalName = $orgAdmin->name;

    $this->actingAs($hrManager)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/users/'.orgUserRecordIdFor($orgAdmin), ['first_name' => 'Hijacked'])
        ->assertForbidden();

    expect($orgAdmin->fresh()->name)->toBe($originalName);
});

test('an HR manager cannot delete an org admin', function () {
    $hrManager = orgUserGuardHrManager();
    $orgAdmin = orgAdmin();

    $this->actingAs($hrManager)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/users/'.orgUserRecordIdFor($orgAdmin))
        ->assertForbidden();

    expect(User::query()->whereKey($orgAdmin->id)->exists())->toBeTrue();
});

test('an org admin can demote another org admin', function () {
    $actor = orgAdmin();
    $peer = app(CreateOrgUser::class)->handle('itneck', 'Peer Admin', 'peer.admin@itneck.test', 'DemoPass!234', ['org_admin']);

    $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->putJson('/api/v1/org/users/'.$peer->id.'/roles', ['roles' => ['learner']])
        ->assertOk();
});

test('a manager can change the roles of a user with no more access than they hold', function () {
    $hrManager = orgUserGuardHrManager();
    $colleague = app(CreateOrgUser::class)->handle('itneck', 'Colleague', 'colleague.member@itneck.test', 'DemoPass!234', []);

    setPermissionsTeamId('itneck');
    $colleague->syncRoles(['hr_guard_manager']);
    setPermissionsTeamId(null);

    $this->actingAs($hrManager)
        ->withHeader('X-Tenant', 'itneck')
        ->putJson('/api/v1/org/users/'.$colleague->id.'/roles', ['roles' => ['learner']])
        ->assertOk();
});
