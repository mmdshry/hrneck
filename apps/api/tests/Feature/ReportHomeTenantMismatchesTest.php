<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Actions\EnsureTenantMembership;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;

test('the home mismatch report lists a login whose home organization differs from its oldest membership and writes nothing', function () {
    $email = 'home.mismatch@example.test';
    $user = app(CreateOrgUser::class)->handle('itneck', 'Mismatch', $email, 'DemoPass!234', [OrgPermissionCatalog::ORG_ADMIN]);
    app(EnsureTenantMembership::class)->handle($user, 'company');
    $user->forceFill(['tenant_id' => 'company'])->save();

    $this->artisan('users:report-home-tenant-mismatches')
        ->expectsOutputToContain($email)
        ->assertSuccessful();

    expect($user->fresh()->tenant_id)->toBe('company');
});

test('the home mismatch report is silent when the home organization is the oldest membership', function () {
    $email = 'home.matching@example.test';
    $user = app(CreateOrgUser::class)->handle('itneck', 'Matching', $email, 'DemoPass!234', [OrgPermissionCatalog::ORG_ADMIN]);
    app(EnsureTenantMembership::class)->handle($user, 'company');

    $this->artisan('users:report-home-tenant-mismatches')
        ->expectsOutputToContain('No logins with a mismatched home organization were found.')
        ->assertSuccessful();
});
