<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Jobs\SendUserInviteJob;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Filament\Resources\OrgUsers\OrgUserResource;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Stancl\Tenancy\Facades\Tenancy;

test('creating a user provisions a learner user and queues invite', function () {
    Queue::fake();

    $admin = orgAdmin();

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'New.Hire@Example.TEST',
            'first_name' => 'New',
            'last_name' => 'Hire',
        ])
        ->assertCreated()
        ->assertJsonPath('meta.login_invited', true);

    $user = User::query()->whereRaw('LOWER(email) = ?', ['new.hire@example.test'])->first();
    expect($user)->not->toBeNull();
    expect($user->tenant_id)->toBe('itneck');
    expect($user->must_set_password)->toBeTrue();

    setPermissionsTeamId('itneck');
    expect($user->hasRole(OrgPermissionCatalog::LEARNER))->toBeTrue();
    expect($user->can(OrgPermissionCatalog::TICKETING_PORTAL))->toBeTrue();
    setPermissionsTeamId(null);

    Queue::assertPushed(SendUserInviteJob::class);

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUser = OrgUser::query()->where('email', 'new.hire@example.test')->first();
    expect($orgUser)->not->toBeNull();
    expect($orgUser->user_id)->toBe($user->id);
    expect($orgUser->joined_via)->toBe('manual');
    Tenancy::end();
});

test('creating a learner org user creates a matching user', function () {
    $user = app(CreateOrgUser::class)->handle(
        'itneck',
        'Learner Only',
        'learner.only@itneck.test',
        'DemoPass!234',
        [OrgPermissionCatalog::LEARNER],
    );

    expect($user->must_set_password)->toBeFalse();

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUser = OrgUser::query()->whereRaw('LOWER(email) = ?', ['learner.only@itneck.test'])->first();
    expect($orgUser)->not->toBeNull();
    expect($orgUser->status)->toBe('active');
    Tenancy::end();
});

test('creating an org admin also creates its linked user user', function () {
    $user = app(CreateOrgUser::class)->handle(
        'itneck',
        'Ops Only',
        'ops.only@itneck.test',
        'DemoPass!234',
        [OrgPermissionCatalog::ORG_ADMIN],
    );

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUser = OrgUser::query()->whereRaw('LOWER(email) = ?', ['ops.only@itneck.test'])->first();
    expect($orgUser)->not->toBeNull()
        ->and($orgUser->user_id)->toBe($user->id)
        ->and($orgUser->joined_via)->toBe('account');
    Tenancy::end();
});

test('inactive user blocks learn assignments', function () {
    Queue::fake();
    $admin = orgAdmin();

    $create = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'inactive.learn@itneck.test',
            'first_name' => 'In',
            'last_name' => 'Active',
        ])
        ->assertCreated();

    $orgUserId = (int) $create->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/users/'.$orgUserId, ['status' => 'inactive'])
        ->assertOk();

    $learner = User::query()->where('email', 'inactive.learn@itneck.test')->firstOrFail();
    $learner->forceFill([
        'must_set_password' => false,
        'password' => 'DemoPass!234',
    ])->save();

    $this->actingAs($learner)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/training/assignments')
        ->assertStatus(422);
});

test('must_set_password blocks login until invite reset', function () {
    $learner = User::factory()->create([
        'name' => 'Invite Block',
        'email' => 'invite.block@itneck.test',
        'password' => 'DemoPass!234',
        'tenant_id' => 'itneck',
        'must_set_password' => true,
    ]);

    expect($learner->fresh()->must_set_password)->toBeTrue();

    $this->postJson('/api/v1/auth/login', tenantLoginBody('itneck', 'invite.block@itneck.test', 'DemoPass!234'))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

test('deleting a user hides the paired login without removing an operator', function () {
    Queue::fake();
    $admin = orgAdmin();

    $created = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'gone.user@itneck.test',
            'first_name' => 'Gone',
            'last_name' => 'org_user',
        ])
        ->assertCreated();

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/users/'.$created->json('data.id'))
        ->assertOk();

    $listed = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/users?q=gone.user@itneck.test')
        ->assertOk()
        ->json('data');

    expect(collect($listed)->pluck('email'))->not->toContain('gone.user@itneck.test');

    $user = User::query()->where('email', 'gone.user@itneck.test')->first();
    expect($user)->not->toBeNull()
        ->and($user->disabled_at)->not->toBeNull();
});

test('deleting a learner user removes the paired user', function () {
    $user = app(CreateOrgUser::class)->handle(
        'itneck',
        'Learner Drop',
        'learner.drop@itneck.test',
        'DemoPass!234',
        [OrgPermissionCatalog::LEARNER],
    );

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/users/'.orgUserRecordIdFor($user))
        ->assertOk();

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    expect(OrgUser::query()->where('email', 'learner.drop@itneck.test')->exists())->toBeFalse();
    Tenancy::end();
});

test('user department is copied onto the paired user', function () {
    Queue::fake();
    $admin = orgAdmin();

    $dept = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/departments', ['name' => 'Audit Desk'])
        ->assertCreated();
    $deptId = (int) $dept->json('data.id');

    $created = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'desk.person@itneck.test',
            'first_name' => 'Desk',
            'last_name' => 'Person',
            'department_id' => $deptId,
        ])
        ->assertCreated();

    $user = User::query()->where('email', 'desk.person@itneck.test')->first();
    expect($user)->not->toBeNull()
        ->and($user->department_id)->toBe($deptId)
        ->and($user->department)->toBe('Audit Desk');

    $next = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/departments', ['name' => 'Audit Floor'])
        ->assertCreated();

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/users/'.$created->json('data.id'), [
            'department_id' => (int) $next->json('data.id'),
        ])
        ->assertOk();

    expect($user->fresh()->department)->toBe('Audit Floor');
});

test('filament user resource uses user labels', function () {
    expect(OrgUserResource::getModelLabel())->toBe('User')
        ->and(OrgUserResource::getPluralModelLabel())->toBe('Users');
});

test('creating a user with a password makes the login usable immediately without an invite', function () {
    Queue::fake();

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'pw.created@itneck.test',
            'first_name' => 'Pw',
            'last_name' => 'Created',
            'password' => 'OrgUserPass!234',
        ])
        ->assertCreated()
        ->assertJsonPath('meta.login_invited', false);

    Queue::assertNotPushed(SendUserInviteJob::class);

    $user = User::query()->where('email', 'pw.created@itneck.test')->firstOrFail();
    expect($user->must_set_password)->toBeFalse();

    $this->postJson('/api/v1/auth/login', tenantLoginBody('itneck', 'pw.created@itneck.test', 'OrgUserPass!234'))
        ->assertOk();
});

test('creating a user with a password is rejected when a login already exists for the email', function () {
    Queue::fake();

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'admin@itneck.test',
            'first_name' => 'Dup',
            'last_name' => 'Login',
            'password' => 'OrgUserPass!234',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['email']);

    // The organization admin already has its own user record, so the rejected request must not add a second one.
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    expect(OrgUser::query()->where('email', 'admin@itneck.test')->count())->toBe(1);
    Tenancy::end();
});

test('admin sets an org_user password from the list and the login clears the invite state', function () {
    Queue::fake();
    $admin = orgAdmin();

    $created = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'set.pw@itneck.test',
            'first_name' => 'Set',
            'last_name' => 'Pw',
        ])
        ->assertCreated();

    $user = User::query()->where('email', 'set.pw@itneck.test')->firstOrFail();
    expect($user->must_set_password)->toBeTrue();

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users/'.$created->json('data.id').'/password', [
            'password' => 'NewOrgUser!234',
            'password_confirmation' => 'NewOrgUser!234',
        ])
        ->assertOk();

    $user->refresh();
    expect($user->must_set_password)->toBeFalse()
        ->and(Hash::check('NewOrgUser!234', $user->getAuthPassword()))->toBeTrue();

    $this->postJson('/api/v1/auth/login', tenantLoginBody('itneck', 'set.pw@itneck.test', 'NewOrgUser!234'))
        ->assertOk();

    $activity = Activity::query()->inLog('org_users')->where('event', 'password_set')->latest('id')->first();
    expect($activity)->not->toBeNull()
        ->and(json_encode($activity->properties))->not->toContain('NewOrgUser!234');
});

test('setting a user password requires the users permission', function () {
    app(CreateOrgUser::class)->handle(
        'itneck',
        'Pw Learner',
        'pw.learner@itneck.test',
        'DemoPass!234',
        [OrgPermissionCatalog::LEARNER],
    );

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUserId = OrgUser::query()->where('email', 'pw.learner@itneck.test')->value('id');
    Tenancy::end();

    $this->actingAs(User::query()->where('email', 'pw.learner@itneck.test')->firstOrFail())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users/'.$orgUserId.'/password', [
            'password' => 'NewOrgUser!234',
            'password_confirmation' => 'NewOrgUser!234',
        ])
        ->assertForbidden();
});

test('setting a user password only changes the login of that organization', function () {
    app(CreateOrgUser::class)->handle(
        'company',
        'Other Org',
        'other.org@company.test',
        'DemoPass!234',
        [OrgPermissionCatalog::LEARNER],
    );

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUserId = OrgUser::query()->create([
        'email' => 'other.org@company.test',
        'first_name' => 'Other',
        'last_name' => 'Org',
        'status' => 'active',
        'joined_via' => 'manual',
    ])->id;
    Tenancy::end();

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users/'.$orgUserId.'/password', [
            'password' => 'NewOrgUser!234',
            'password_confirmation' => 'NewOrgUser!234',
        ])
        ->assertOk();

    $companyLogin = User::query()->withEmail('other.org@company.test')->where('tenant_id', 'company')->firstOrFail();
    $itneckLogin = User::query()->withEmail('other.org@company.test')->where('tenant_id', 'itneck')->firstOrFail();

    expect($itneckLogin->id)->not->toBe($companyLogin->id);
    expect(Hash::check('DemoPass!234', $companyLogin->getAuthPassword()))->toBeTrue();
    expect(Hash::check('NewOrgUser!234', $itneckLogin->getAuthPassword()))->toBeTrue();
});
