<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Stancl\Tenancy\Facades\Tenancy;

/**
 * The platform account for an email: no tenant and the global platform super admin role.
 */
function identityPlatformAccount(string $email): User
{
    $account = User::query()->create([
        'name' => 'Identity platform account',
        'email' => $email,
        'password' => Hash::make('DemoPass!234'),
        'tenant_id' => null,
    ]);
    $account->forceFill(['email_verified_at' => now()])->save();

    setPermissionsTeamId(null);
    $account->syncRoles([OrgPermissionCatalog::PLATFORM_SUPER_ADMIN]);
    setPermissionsTeamId(null);

    return $account;
}

/**
 * An organization login with the same email and password, created through the normal provisioning path.
 *
 * @param  list<string>  $roles
 */
function identityOrgLogin(string $tenantId, string $email, array $roles): User
{
    return app(CreateOrgUser::class)->handle($tenantId, 'Identity login '.$tenantId, $email, 'DemoPass!234', $roles);
}

test('a platform super admin email holds only the platform role in every organization', function () {
    $email = 'identity.roles@hrneck.test';
    identityPlatformAccount($email);
    identityOrgLogin('itneck', $email, [OrgPermissionCatalog::LEARNER]);
    $companyLogin = identityOrgLogin('company', $email, [OrgPermissionCatalog::ORG_ADMIN]);

    $response = $this->actingAs($companyLogin)
        ->withHeader('X-Tenant', 'company')
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.is_platform_staff', true)
        ->assertJsonPath('data.roles', [OrgPermissionCatalog::PLATFORM_SUPER_ADMIN]);

    expect($response->json('data.permissions'))->toEqualCanonicalizing(OrgPermissionCatalog::all());
});

test('a platform super admin email reaches every organization without entering it', function () {
    $email = 'identity.access@hrneck.test';
    $platform = identityPlatformAccount($email);
    identityOrgLogin('itneck', $email, [OrgPermissionCatalog::LEARNER]);

    foreach (['itneck', 'company'] as $tenant) {
        $this->actingAs($platform)
            ->withHeader('X-Tenant', $tenant)
            ->getJson('/api/v1/org/users')
            ->assertOk();

        $this->actingAs($platform)
            ->withHeader('X-Tenant', $tenant)
            ->getJson('/api/v1/org/roles')
            ->assertOk();
    }
});

test('an access without entering the tenant is recorded in the tenant activity log', function () {
    $email = 'identity.audit@hrneck.test';
    $platform = identityPlatformAccount($email);

    $this->actingAs($platform)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/users')
        ->assertOk();

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    expect(Activity::query()->where('event', 'platform_super_admin_tenant_access')->exists())->toBeTrue();
});

test('a platform super admin email cannot sign in to an organization address but signs in on the staff host', function () {
    $email = 'identity.signin@hrneck.test';
    identityPlatformAccount($email);
    identityOrgLogin('itneck', $email, [OrgPermissionCatalog::ORG_ADMIN]);

    $this->withHeader('Origin', 'http://hrneck.test')
        ->postJson('/api/v1/auth/login', tenantLoginBody('itneck', $email, 'DemoPass!234'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);

    $this->withHeader('Origin', 'http://hrneck.test')
        ->postJson('/api/v1/auth/login', staffLoginBody($email, 'DemoPass!234'))
        ->assertOk()
        ->assertJsonPath('data.is_platform_staff', true)
        ->assertJsonPath('data.roles', [OrgPermissionCatalog::PLATFORM_SUPER_ADMIN]);
});

test('a platform super admin account that also holds an organization tenant signs in on the staff host', function () {
    $email = 'identity.single-row@hrneck.test';
    $account = User::query()->create([
        'name' => 'Single row platform admin',
        'email' => $email,
        'password' => Hash::make('DemoPass!234'),
        'tenant_id' => 'company',
    ]);
    $account->forceFill(['email_verified_at' => now()])->save();

    setPermissionsTeamId(null);
    $account->syncRoles([OrgPermissionCatalog::PLATFORM_SUPER_ADMIN]);
    setPermissionsTeamId(null);

    $this->withHeader('Origin', 'http://hrneck.test')
        ->postJson('/api/v1/auth/login', staffLoginBody($email, 'DemoPass!234'))
        ->assertOk()
        ->assertJsonPath('data.is_platform_staff', true);
});

test('organization users without a platform super admin email keep their own roles', function () {
    $response = $this->actingAs(orgAdmin('itneck'))
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.is_platform_staff', false);

    expect($response->json('data.roles'))
        ->toContain(OrgPermissionCatalog::ORG_ADMIN)
        ->not->toContain(OrgPermissionCatalog::PLATFORM_SUPER_ADMIN);
});
