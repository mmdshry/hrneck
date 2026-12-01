<?php

use App\Domains\Audit\Actions\LogOrgActivity;
use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Filament\Support\AuditsFilamentMutation;
use App\Models\Role;
use Spatie\Activitylog\Models\Activity;
use Stancl\Tenancy\Facades\Tenancy;

test('org admin can update archive and delete org_users and groups with audit', function () {
    $admin = orgAdmin();

    $create = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'audit.user@itneck.test',
            'first_name' => 'Audit',
            'last_name' => 'org_user',
        ])
        ->assertCreated();

    $orgUserId = (int) $create->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/users/'.$orgUserId, [
            'department' => 'Security',
            'status' => 'inactive',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'inactive')
        ->assertJsonPath('data.department', 'Security');

    $group = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/groups', [
            'name' => 'Audit Group',
            'org_user_ids' => [$orgUserId],
        ])
        ->assertCreated();

    $groupId = (int) $group->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/groups')
        ->assertOk()
        ->assertJsonFragment([
            'id' => $groupId,
            'name' => 'Audit Group',
            'org_user_ids' => [$orgUserId],
        ]);

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/groups/'.$groupId, [
            'name' => 'Audit Group Renamed',
            'org_user_ids' => [],
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Audit Group Renamed');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/groups/'.$groupId)
        ->assertOk()
        ->assertJsonPath('data.status', 'inactive');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/groups')
        ->assertOk()
        ->assertJsonMissing(['id' => $groupId]);

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/users/'.$orgUserId)
        ->assertOk();

    Tenancy::initialize('itneck');
    expect(Activity::query()->inLog('org_users')->where('event', 'archived')->count())->toBeGreaterThan(0);
    expect(Activity::query()->inLog('org_users')->where('event', 'deleted')->count())->toBeGreaterThan(0);
    expect(Activity::query()->inLog('groups')->where('event', 'archived')->count())->toBeGreaterThan(0);
    expect(OrgUser::query()->find($orgUserId))->toBeNull();
    Tenancy::end();
});

test('org admin can manage departments with rename sync and blocked delete', function () {
    $admin = orgAdmin();
    $suffix = str_replace('.', '', uniqid('dept', true));
    $name = 'Finance '.$suffix;
    $renamed = 'Finance Ops '.$suffix;

    $department = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/departments', [
            'name' => $name,
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', $name);

    $departmentId = (int) $department->json('data.id');

    $orgUser = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => $suffix.'@itneck.test',
            'department_id' => $departmentId,
        ])
        ->assertCreated()
        ->assertJsonPath('data.department', $name)
        ->assertJsonPath('data.department_id', $departmentId);

    $orgUserId = (int) $orgUser->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/departments/'.$departmentId, [
            'name' => $renamed,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', $renamed);

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/users?include_inactive=1')
        ->assertOk()
        ->assertJsonFragment([
            'id' => $orgUserId,
            'department' => $renamed,
            'department_id' => $departmentId,
        ]);

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/departments/'.$departmentId)
        ->assertStatus(422);

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/users/'.$orgUserId)
        ->assertOk();

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/departments/'.$departmentId)
        ->assertOk();

    Tenancy::initialize('itneck');
    expect(Activity::query()->inLog('departments')->where('event', 'created')->count())->toBeGreaterThan(0);
    expect(Activity::query()->inLog('departments')->where('event', 'deleted')->count())->toBeGreaterThan(0);
    Tenancy::end();
});

test('org admin can cancel campaigns and mutate sending profiles', function () {
    $admin = orgAdmin();

    $campaign = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/campaigns', [
            'name' => 'Draft Campaign',
            'org_user_ids' => [],
            'group_ids' => [],
            'launch' => false,
        ]);

    // Campaign may require audience — create a user first if needed.
    if ($campaign->status() === 422) {
        $orgUser = $this->actingAs($admin)
            ->withHeader('X-Tenant', 'itneck')
            ->postJson('/api/v1/org/users', [
                'email' => 'campaign.audience@itneck.test',
            ])
            ->assertCreated();

        $campaign = $this->actingAs($admin)
            ->withHeader('X-Tenant', 'itneck')
            ->postJson('/api/v1/org/campaigns', [
                'name' => 'Draft Campaign',
                'org_user_ids' => [(int) $orgUser->json('data.id')],
                'launch' => false,
            ])
            ->assertCreated();
    } else {
        $campaign->assertCreated();
    }

    $campaignId = (int) $campaign->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/campaigns/'.$campaignId, [
            'status' => 'cancelled',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $profile = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/sending-profiles', [
            'name' => 'Audit SMTP',
            'from_name' => 'Audit',
            'from_email' => 'audit@hrneck.test',
        ])
        ->assertCreated();

    $profileId = (int) $profile->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/sending-profiles/'.$profileId, [
            'name' => 'Audit SMTP Updated',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Audit SMTP Updated');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/sending-profiles/'.$profileId)
        ->assertOk();

    Tenancy::initialize('itneck');
    expect(Activity::query()->inLog('campaigns')->where('event', 'cancelled')->count())->toBeGreaterThan(0);
    expect(Activity::query()->inLog('settings')->where('event', 'sending_profile_deleted')->count())->toBeGreaterThan(0);
    Tenancy::end();
});

test('org admin can patch users announcements schedules and archives routes exist', function () {
    $admin = orgAdmin();

    $user = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'name' => 'Patchable',
            'email' => 'patchable@itneck.test',
            'password' => 'DemoPass!234',
            'roles' => ['org_admin'],
        ])
        ->assertCreated();

    $userId = (int) $user->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/users/'.$userId, [
            'first_name' => 'Patched',
        ])
        ->assertOk()
        ->assertJsonPath('data.first_name', 'Patched');

    $announcement = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/announcements', [
            'title' => 'To retract',
            'body' => 'Body',
        ])
        ->assertCreated();

    $announcementId = (int) $announcement->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/announcements/'.$announcementId, [
            'title' => 'Retracted title',
        ])
        ->assertOk();

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/announcements/'.$announcementId)
        ->assertOk();

    $schedule = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/reports/schedules', [
            'name' => 'Weekly',
            'cadence' => 'weekly',
            'format' => 'csv',
            'recipient_user_ids' => [$admin->id],
        ])
        ->assertCreated();

    $scheduleId = (int) $schedule->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/reports/schedules/'.$scheduleId, [
            'name' => 'Weekly Updated',
        ])
        ->assertOk();

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/reports/schedules/'.$scheduleId)
        ->assertOk();
});

test('user without manage permission cannot mutate users', function () {
    $viewer = app(CreateOrgUser::class)->handle(
        'itneck',
        'Reports Viewer',
        'crud-viewer@itneck.test',
        'DemoPass!234',
        [],
    );

    setPermissionsTeamId('itneck');
    $role = Role::create([
        'name' => 'reports_only_crud',
        'guard_name' => OrgPermissionCatalog::GUARD,
        config('permission.column_names.team_foreign_key') => 'itneck',
    ]);
    $role->syncPermissions([OrgPermissionCatalog::REPORTS_VIEW]);
    $viewer->syncRoles([$role]);
    setPermissionsTeamId(null);

    $this->actingAs($viewer)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'forbidden@itneck.test',
        ])
        ->assertForbidden();
});

test('org audit log hides the staff source marker from organization users', function () {
    $admin = orgAdmin();

    Tenancy::initialize('itneck');
    AuditsFilamentMutation::log('org_users', 'updated', 'Staff org_user update', null, [
        'email' => 'staff.source@itneck.test',
    ]);
    app(LogOrgActivity::class)->handle('org_users', 'updated', 'Legacy staff org_user update', null, [
        'email' => 'legacy.source@itneck.test',
        'source' => 'filament',
    ]);
    Tenancy::end();

    $response = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/audit?log=org_users')
        ->assertOk()
        ->assertJsonFragment(['email' => 'staff.source@itneck.test'])
        ->assertJsonFragment(['email' => 'legacy.source@itneck.test']);

    foreach ($response->json('data') as $entry) {
        expect($entry['properties'])->not->toHaveKey('source');
    }
});

test('org user cannot access filament panel while platform staff can', function () {
    expect(orgAdmin()->canAccessPanel(Filament\Facades\Filament::getPanel('admin')))->toBeFalse();
    expect(platformAdmin()->canAccessPanel(Filament\Facades\Filament::getPanel('admin')))->toBeTrue();
});
