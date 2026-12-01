<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Stancl\Tenancy\Facades\Tenancy;

test('a login with only the learner role is a user without org access', function () {
    $user = app(CreateOrgUser::class)->handle(
        'itneck',
        'Learner Only',
        'learner.only@itneck.test',
        'DemoPass!234',
        [OrgPermissionCatalog::LEARNER],
    );

    $this->actingAs($user)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.has_org_access', false);

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUser = OrgUser::query()->where('user_id', $user->id)->first();
    expect($orgUser)->not->toBeNull()
        ->and($orgUser->joined_via)->toBe('account');
    Tenancy::end();
});

test('an org admin has org access', function () {
    $this->actingAs(orgAdmin())
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.has_org_access', true);
});

test('user payload lists the roles of the linked login', function () {
    $user = app(CreateOrgUser::class)->handle(
        'itneck',
        'Role Listed',
        'role.listed@itneck.test',
        'DemoPass!234',
        [OrgPermissionCatalog::LEARNER],
    );

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUserId = (int) OrgUser::query()->where('user_id', $user->id)->value('id');
    Tenancy::end();

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/users/'.$orgUserId)
        ->assertOk()
        ->assertJsonPath('data.account_roles', [OrgPermissionCatalog::LEARNER]);
});

test('creating a user with roles gives the new login those roles', function () {
    Queue::fake();

    $created = $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'hr.hire@itneck.test',
            'first_name' => 'Hr',
            'last_name' => 'Hire',
            'roles' => [OrgPermissionCatalog::LEARNER],
        ])
        ->assertCreated();

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/users/'.$created->json('data.id'))
        ->assertOk()
        ->assertJsonPath('data.account_roles', [OrgPermissionCatalog::LEARNER]);
});

test('assigning roles on user create requires permission to manage users', function () {
    Queue::fake();

    $manager = app(CreateOrgUser::class)->handle(
        'itneck',
        'Users Manager',
        'users.manager@itneck.test',
        'DemoPass!234',
        [],
    );

    setPermissionsTeamId('itneck');
    $role = Role::create([
        'name' => 'org_users_only_roles',
        'guard_name' => OrgPermissionCatalog::GUARD,
        config('permission.column_names.team_foreign_key') => 'itneck',
    ]);
    $role->syncPermissions([OrgPermissionCatalog::USERS_VIEW]);
    $manager->syncRoles([$role]);
    setPermissionsTeamId(null);

    $this->actingAs($manager)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'roles.blocked@itneck.test',
            'first_name' => 'Roles',
            'last_name' => 'Blocked',
            'roles' => [OrgPermissionCatalog::LEARNER],
        ])
        ->assertForbidden();

    expect(User::query()->where('email', 'roles.blocked@itneck.test')->exists())->toBeFalse();
});
