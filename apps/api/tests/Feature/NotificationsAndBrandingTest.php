<?php

use App\Domains\Campaigns\Jobs\SendTrainingReminderJob;
use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Models\CampaignRecipient;
use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Actions\SeedRbacCatalog;
use App\Domains\Notifications\Events\UserNotificationBroadcast;
use App\Domains\Notifications\Jobs\SendNotificationEmailJob;
use App\Domains\Notifications\Models\OrgAnnouncement;
use App\Domains\Notifications\Models\UserNotification;
use App\Domains\Tenancy\Support\TenantAddress;
use App\Domains\Ticketing\Models\SdDesk;
use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->tenant = Tenant::query()->findOrFail('itneck');
    $this->admin = orgAdmin();
});

test('announcement fans out notifications and appears in inbox', function () {
    Queue::fake();
    Event::fake([UserNotificationBroadcast::class]);

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/announcements', [
            'title' => 'Office closed Friday',
            'body' => 'Building maintenance day.',
        ])
        ->assertCreated()
        ->assertJsonPath('data.title', 'Office closed Friday');

    Tenancy::initialize($this->tenant);
    expect(OrgAnnouncement::query()->where('title', 'Office closed Friday')->exists())->toBeTrue();
    expect(
        UserNotification::query()
            ->where('user_id', $this->admin->id)
            ->where('type', UserNotification::TYPE_ANNOUNCEMENT)
            ->where('title', 'Office closed Friday')
            ->exists()
    )->toBeTrue();
    Tenancy::end();

    Event::assertDispatched(UserNotificationBroadcast::class);

    Queue::assertPushed(SendNotificationEmailJob::class, function (SendNotificationEmailJob $job): bool {
        return strtolower($job->email) === strtolower((string) $this->admin->email)
            && $job->subject === 'Office closed Friday';
    });

    $inbox = $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/notifications?page=1&per_page=25')
        ->assertOk()
        ->json();

    expect($inbox['meta']['unread_count'])->toBeGreaterThanOrEqual(1)
        ->and($inbox['meta']['current_page'])->toBe(1)
        ->and($inbox['meta']['per_page'])->toBe(25)
        ->and(collect($inbox['data'])->pluck('title'))->toContain('Office closed Friday');

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/notifications/read', ['all' => true])
        ->assertOk()
        ->assertJsonPath('data.unread_count', 0);
});

test('announcement skips email when user opted out but keeps in-app', function () {
    Queue::fake();
    Event::fake([UserNotificationBroadcast::class]);

    Tenancy::initialize($this->tenant);
    OrgUser::query()->updateOrCreate(
        ['email' => $this->admin->email],
        [
            'first_name' => 'Admin',
            'last_name' => 'User',
            'status' => 'active',
            'notification_opt_out' => true,
        ],
    );
    Tenancy::end();

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/announcements', [
            'title' => 'Opted out news',
            'body' => 'No email for opted-out users.',
        ])
        ->assertCreated();

    Tenancy::initialize($this->tenant);
    expect(
        UserNotification::query()
            ->where('user_id', $this->admin->id)
            ->where('type', UserNotification::TYPE_ANNOUNCEMENT)
            ->where('title', 'Opted out news')
            ->exists()
    )->toBeTrue();
    Tenancy::end();

    Queue::assertNotPushed(SendNotificationEmailJob::class, function (SendNotificationEmailJob $job): bool {
        return strtolower($job->email) === strtolower((string) $this->admin->email);
    });
});

test('training assign notifies matching user user', function () {
    Mail::fake();
    Event::fake([UserNotificationBroadcast::class]);

    Tenancy::initialize($this->tenant);
    $orgUser = OrgUser::query()->firstOrCreate(
        ['email' => $this->admin->email],
        ['first_name' => 'Admin', 'last_name' => 'User', 'status' => 'active'],
    );
    $orgUserId = $orgUser->id;
    Tenancy::end();

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/training/assign', [
            'name' => 'Notify wave',
            'content' => [
                'title' => 'Phishing basics',
                'content_type' => 'text',
                'body' => 'Body',
            ],
            'org_user_ids' => [$orgUserId],
            'launch' => true,
        ])
        ->assertCreated();

    Tenancy::initialize($this->tenant);
    expect(
        UserNotification::query()
            ->where('user_id', $this->admin->id)
            ->where('type', UserNotification::TYPE_TRAINING_ASSIGNED)
            ->exists()
    )->toBeTrue();
    Tenancy::end();
});

test('checklist assign notifies the assigning staff member and sends no user email', function () {
    Queue::fake();
    Event::fake([UserNotificationBroadcast::class]);

    $created = $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/checklists/templates', [
            'name' => 'Notify checklist',
            'category' => 'onboarding',
            'status' => 'published',
            'schema_json' => [
                'items' => [
                    [
                        'key' => 'done',
                        'type' => 'checkbox',
                        'label' => 'Done',
                        'required' => true,
                        'order' => 1,
                        'options' => [],
                    ],
                ],
            ],
        ])
        ->assertCreated()
        ->json('data');

    Tenancy::initialize($this->tenant);
    $orgUser = OrgUser::query()->updateOrCreate(
        ['email' => $this->admin->email],
        [
            'first_name' => 'Admin',
            'last_name' => 'User',
            'status' => 'active',
            'notification_opt_out' => false,
        ],
    );
    $orgUserId = $orgUser->id;
    Tenancy::end();

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/checklists/instances', [
            'template_id' => $created['id'],
            'org_user_ids' => [$orgUserId],
        ])
        ->assertCreated();

    Tenancy::initialize($this->tenant);
    expect(
        UserNotification::query()
            ->where('user_id', $this->admin->id)
            ->where('type', UserNotification::TYPE_CHECKLIST_ASSIGNED)
            ->exists()
    )->toBeTrue();
    Tenancy::end();

    Queue::assertNotPushed(SendNotificationEmailJob::class, function (SendNotificationEmailJob $job): bool {
        return str_contains($job->subject, 'checklist: Notify checklist');
    });
});

test('checklist assign notifies staff with checklist access and skips the user learner', function () {
    Queue::fake();
    Event::fake([UserNotificationBroadcast::class]);
    app(SeedRbacCatalog::class)->ensureTemplateRoles('itneck');

    $template = $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/checklists/templates', [
            'name' => 'Staff only checklist',
            'category' => 'onboarding',
            'status' => 'published',
            'schema_json' => [
                'items' => [
                    [
                        'key' => 'done',
                        'type' => 'checkbox',
                        'label' => 'Done',
                        'required' => true,
                        'order' => 1,
                        'options' => [],
                    ],
                ],
            ],
        ])
        ->assertCreated()
        ->json('data');

    $hrEmail = 'checklist.hr.'.uniqid('', true).'@itneck.test';
    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => $hrEmail,
            'first_name' => 'Hr',
            'last_name' => 'Manager',
        ])
        ->assertCreated();
    $hrUser = User::query()->withEmail($hrEmail)->where('tenant_id', 'itneck')->firstOrFail();
    setPermissionsTeamId('itneck');
    $hrUser->assignRole('hr_manager');
    setPermissionsTeamId(null);

    $orgUserEmail = 'checklist.user.'.uniqid('', true).'@itneck.test';
    $orgUserOrgUserId = $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => $orgUserEmail,
            'first_name' => 'Learner',
            'last_name' => 'org_user',
        ])
        ->assertCreated()
        ->json('data.id');
    $orgUser = User::query()->withEmail($orgUserEmail)->where('tenant_id', 'itneck')->firstOrFail();

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/checklists/instances', [
            'template_id' => $template['id'],
            'org_user_ids' => [$orgUserOrgUserId],
        ])
        ->assertCreated();

    Tenancy::initialize($this->tenant);
    $hasChecklistNotification = fn (int $userId): bool => UserNotification::query()
        ->where('user_id', $userId)
        ->where('type', UserNotification::TYPE_CHECKLIST_ASSIGNED)
        ->exists();

    expect($hasChecklistNotification($this->admin->id))->toBeTrue();
    expect($hasChecklistNotification($hrUser->id))->toBeTrue();
    expect($hasChecklistNotification($orgUser->id))->toBeFalse();
    Tenancy::end();
});

test('ticket assignment creates notification for assignee', function () {
    Queue::fake();
    Event::fake([UserNotificationBroadcast::class]);

    Tenancy::initialize($this->tenant);
    $deskId = SdDesk::query()->where('slug', 'incident')->value('id');
    OrgUser::query()->whereRaw('lower(email) = ?', [strtolower((string) $this->admin->email)])
        ->update(['notification_opt_out' => false]);
    Tenancy::end();

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/ticketing/tickets', [
            'desk_id' => $deskId,
            'summary' => 'Assigned notice',
            'assignee_user_id' => $this->admin->id,
        ])
        ->assertCreated();

    Tenancy::initialize($this->tenant);
    expect(
        UserNotification::query()
            ->where('user_id', $this->admin->id)
            ->where('type', UserNotification::TYPE_TICKET_ASSIGNED)
            ->where('title', 'Ticket assigned to you')
            ->exists()
    )->toBeTrue();
    Tenancy::end();

    Queue::assertPushed(SendNotificationEmailJob::class, function (SendNotificationEmailJob $job): bool {
        return strtolower($job->email) === strtolower((string) $this->admin->email)
            && str_starts_with($job->subject, '[Ticketing] assigned:');
    });
});

test('training reminder skips email when user opted out', function () {
    Mail::fake();

    Tenancy::initialize($this->tenant);

    $courseId = Course::query()->value('id');
    $orgUser = OrgUser::query()->firstOrFail();
    $orgUser->forceFill(['notification_opt_out' => true])->save();

    $campaign = Campaign::query()->create([
        'name' => 'Opt-out wave',
        'type' => 'training',
        'status' => 'running',
        'starts_at' => now(),
    ]);
    $campaign->courses()->attach($courseId, ['sort_order' => 0]);

    $enrollment = Enrollment::query()->firstOrCreate(
        ['course_id' => $courseId, 'org_user_id' => $orgUser->id],
        ['status' => 'assigned', 'progress' => 0],
    );

    $recipient = CampaignRecipient::query()->create([
        'campaign_id' => $campaign->id,
        'org_user_id' => $orgUser->id,
        'status' => 'pending',
    ]);

    (new SendTrainingReminderJob($recipient->id))->handle(app(TenantAddress::class));

    expect($recipient->fresh()->status)->toBe('pending');
    Mail::assertNothingSent();
    Tenancy::end();
});

test('branding is readable by org members and logo can be uploaded', function () {
    Storage::fake('local');

    $branding = $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/branding')
        ->assertOk()
        ->json('data');

    expect($branding['primary_color'])->not->toBeNull();

    $uploaded = $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->post('/api/v1/org/settings/logo', [
            'file' => UploadedFile::fake()->image('logo.png', 64, 64),
        ])
        ->assertOk()
        ->assertJsonPath('data.logo_url', '/api/v1/org/branding/logo')
        ->json('data');

    expect($uploaded['logo_path'])->toEndWith('.webp');

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->get('/api/v1/org/branding/logo')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');

    // Browser <img> requests cannot send X-Tenant; query tenant must work.
    $this->actingAs($this->admin)
        ->get('/api/v1/org/branding/logo?tenant=itneck')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');
});

test('an org member without settings access can read the branding and its logo', function () {
    Storage::fake('local');

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->post('/api/v1/org/settings/logo', [
            'file' => UploadedFile::fake()->image('logo.png', 64, 64),
        ])
        ->assertOk();

    $member = app(CreateOrgUser::class)->handle(
        'itneck',
        'Branding Reader',
        'branding.reader.'.uniqid('', true).'@itneck.test',
        'DemoPass!234',
        [],
    );

    $this->actingAs($member)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/branding')
        ->assertOk()
        ->assertJsonPath('data.logo_url', '/api/v1/org/branding/logo');

    $this->actingAs($member)
        ->get('/api/v1/org/branding/logo?tenant=itneck')
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');
});

test('branding logo upload rejects svg files', function () {
    Storage::fake('local');

    $svg = UploadedFile::fake()->createWithContent(
        'logo.svg',
        '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    );

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->post('/api/v1/org/settings/logo', [
            'file' => $svg,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['file']);
});

test('announcements list is available to members', function () {
    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/announcements', [
            'title' => 'Listed',
            'body' => 'Body',
        ])
        ->assertCreated();

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/announcements')
        ->assertOk()
        ->assertJsonFragment(['title' => 'Listed']);
});

test('deleting an announcement removes its notifications', function () {
    $created = $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/announcements', [
            'title' => 'Gone soon',
            'body' => 'This should leave the bell.',
        ])
        ->assertCreated();

    $id = (int) $created->json('data.id');

    Tenancy::initialize($this->tenant);
    expect(
        UserNotification::query()->where('data->announcement_id', $id)->count()
    )->toBeGreaterThan(0);
    Tenancy::end();

    $this->actingAs($this->admin)
        ->withHeader('X-Tenant', 'itneck')
        ->deleteJson('/api/v1/org/announcements/'.$id)
        ->assertOk();

    Tenancy::initialize($this->tenant);
    expect(UserNotification::query()->where('data->announcement_id', $id)->count())->toBe(0);
    Tenancy::end();
});
