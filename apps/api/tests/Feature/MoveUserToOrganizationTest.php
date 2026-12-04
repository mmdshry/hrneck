<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Filament\Resources\Users\UserResource;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Facades\Tenancy;

function movedOrgLogin(string $tenant, string $email): User
{
    return app(CreateOrgUser::class)->handle(
        $tenant,
        'Login '.$tenant,
        $email,
        'DemoPass!234',
        [OrgPermissionCatalog::ORG_ADMIN],
    );
}

test('moving a user to another organization updates membership, role, and org users', function () {
    $user = movedOrgLogin('itneck', 'mover@example.test');

    $moved = UserResource::persistUser($user, [
        'name' => 'Moved Admin',
        'email' => 'mover@example.test',
        'tenant_id' => 'company',
    ]);

    expect($moved->tenant_id)->toBe('company')
        ->and($moved->name)->toBe('Moved Admin')
        ->and($moved->membershipFor('itneck')?->disabled_at)->not->toBeNull()
        ->and($moved->membershipFor('company')?->isActive())->toBeTrue();

    setPermissionsTeamId('company');
    $moved->unsetRelation('roles');
    expect($moved->hasRole(OrgPermissionCatalog::ORG_ADMIN))->toBeTrue();
    setPermissionsTeamId('itneck');
    $moved->unsetRelation('roles');
    expect($moved->hasRole(OrgPermissionCatalog::ORG_ADMIN))->toBeFalse();
    setPermissionsTeamId(null);

    Tenancy::initialize(Tenant::query()->findOrFail('company'));
    $destination = OrgUser::query()->where('user_id', $moved->id)->first();
    expect($destination)->not->toBeNull()
        ->and($destination->status)->toBe('active');
    Tenancy::end();

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $source = OrgUser::query()->where('user_id', $moved->id)->first();
    expect($source)->not->toBeNull()
        ->and($source->status)->toBe('inactive');
    Tenancy::end();
});

test('saving a user without changing organization keeps the membership', function () {
    $user = movedOrgLogin('itneck', 'stay@example.test');

    $updated = UserResource::persistUser($user, [
        'name' => 'Renamed',
        'email' => 'stay@example.test',
        'tenant_id' => 'itneck',
    ]);

    expect($updated->name)->toBe('Renamed')
        ->and($updated->tenant_id)->toBe('itneck')
        ->and($updated->membershipFor('itneck')?->disabled_at)->toBeNull();

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUser = OrgUser::query()->where('user_id', $updated->id)->first();
    expect($orgUser)->not->toBeNull()
        ->and($orgUser->status)->toBe('active');
    Tenancy::end();
});

test('moving a user onto an email that already exists in the destination is rejected', function () {
    movedOrgLogin('company', 'shared@example.test');
    $user = movedOrgLogin('itneck', 'shared@example.test');

    $exception = null;
    try {
        UserResource::persistUser($user, [
            'name' => $user->name,
            'email' => 'shared@example.test',
            'tenant_id' => 'company',
        ]);
    } catch (ValidationException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(ValidationException::class);
    expect($exception?->errors())->toHaveKey('tenant_id');
    expect($user->fresh()->tenant_id)->toBe('itneck')
        ->and($user->fresh()->membershipFor('itneck')?->disabled_at)->toBeNull();
});

test('clearing organization disables active memberships', function () {
    $user = movedOrgLogin('itneck', 'clear@example.test');

    $cleared = UserResource::persistUser($user, [
        'name' => 'Platform Now',
        'email' => 'clear@example.test',
        'tenant_id' => null,
        'roles' => [],
    ]);

    expect($cleared->tenant_id)->toBeNull()
        ->and($cleared->name)->toBe('Platform Now')
        ->and($cleared->membershipFor('itneck')?->disabled_at)->not->toBeNull();
});
