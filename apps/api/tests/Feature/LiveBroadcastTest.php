<?php

use App\Domains\IdentityAccess\Actions\CreateOrgUser;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Realtime\Actions\LiveBroadcaster;
use App\Domains\Realtime\Events\LiveTopicBroadcast;
use App\Domains\Realtime\Snapshots\LiveSnapshotBuilder;
use App\Domains\Realtime\Support\LiveChannelGate;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Quiz;
use App\Domains\TrainingLms\Models\QuizQuestion;
use App\Models\Tenant;
use App\Models\User;
use App\Support\StaffTenant;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Stancl\Tenancy\Tenancy;

test('msp live channel gate allows platform staff only', function () {
    $gate = app(LiveChannelGate::class);

    expect($gate->allowsMsp(platformAdmin()))->toBeTrue()
        ->and($gate->allowsMsp(orgAdmin()))->toBeFalse();
});

test('org metrics channel gate requires membership', function () {
    $gate = app(LiveChannelGate::class);

    expect($gate->allowsOrgTopic(orgAdmin('itneck'), 'itneck', LiveTopics::METRICS))->toBeTrue()
        ->and($gate->allowsOrgTopic(orgAdmin('itneck'), 'company', LiveTopics::METRICS))->toBeFalse()
        ->and($gate->allowsOrgTopic(orgAdmin('itneck'), 'itneck', 'unknown-topic'))->toBeFalse();
});

test('org branding channel is open to every member of that organization only', function () {
    $gate = app(LiveChannelGate::class);
    $member = app(CreateOrgUser::class)->handle(
        'itneck',
        'Branding Member',
        'branding.member.'.uniqid('', true).'@itneck.test',
        'DemoPass!234',
        [],
    );

    expect($gate->allowsOrgTopic($member, 'itneck', LiveTopics::BRANDING))->toBeTrue()
        ->and($gate->allowsOrgTopic($member, 'itneck', LiveTopics::ANNOUNCEMENTS))->toBeTrue()
        ->and($gate->allowsOrgTopic($member, 'itneck', LiveTopics::USERS))->toBeFalse()
        ->and($gate->allowsOrgTopic($member, 'company', LiveTopics::BRANDING))->toBeFalse()
        ->and($gate->allowsOrgTopic($member, 'company', LiveTopics::ANNOUNCEMENTS))->toBeFalse();
});

test('knowledge base live topic accepts view or manage', function () {
    $gate = app(LiveChannelGate::class);
    $manager = rbacMemberWith('kb.live.'.uniqid('', true).'@itneck.test', 'kb_live_'.uniqid(), [
        OrgPermissionCatalog::KB_MANAGE,
    ]);

    expect(LiveTopics::permissionsFor(LiveTopics::KB))
        ->toContain(OrgPermissionCatalog::KB_VIEW)
        ->toContain(OrgPermissionCatalog::KB_MANAGE)
        ->and($gate->allowsOrgTopic($manager, 'itneck', LiveTopics::KB))->toBeTrue()
        ->and($gate->allowsOrgTopic($manager, 'itneck', LiveTopics::TICKETS))->toBeFalse();
});

test('org topic gate allows the platform super admin email in every tenant without entering', function () {
    $gate = app(LiveChannelGate::class);
    $staff = platformAdmin();

    expect($gate->allowsOrgTopic($staff, 'itneck', LiveTopics::REPORTS))->toBeTrue()
        ->and($gate->allowsOrgTopic($staff, 'itneck', LiveTopics::METRICS))->toBeTrue()
        ->and($gate->allowsOrgTopic($staff, 'company', LiveTopics::REPORTS_DETAILED))->toBeTrue();
});

test('org topic gate allows other platform staff only inside the entered tenant', function () {
    $gate = app(LiveChannelGate::class);
    $agent = User::query()->create([
        'name' => 'Live Platform Agent',
        'email' => 'live-agent-'.uniqid('', true).'@hrneck.test',
        'password' => Hash::make('DemoPass!234'),
        'tenant_id' => null,
    ]);
    $agent->forceFill(['email_verified_at' => now()])->save();
    setPermissionsTeamId(null);
    $agent->syncRoles([OrgPermissionCatalog::PLATFORM_AGENT]);
    setPermissionsTeamId(null);

    expect($gate->allowsOrgTopic($agent, 'itneck', LiveTopics::REPORTS))->toBeFalse()
        ->and($gate->allowsOrgTopic($agent, 'itneck', LiveTopics::METRICS))->toBeFalse();

    $this->actingAs($agent)
        ->withHeader('Origin', 'http://hrneck.test')
        ->postJson('/api/v1/msp/tenants/itneck/enter')
        ->assertOk();

    expect(StaffTenant::id())->toBe('itneck')
        ->and($gate->allowsOrgTopic($agent, 'itneck', LiveTopics::REPORTS))->toBeTrue()
        ->and($gate->allowsOrgTopic($agent, 'itneck', LiveTopics::METRICS))->toBeTrue()
        ->and($gate->allowsOrgTopic($agent, 'itneck', LiveTopics::REPORTS_DETAILED))->toBeTrue()
        ->and($gate->allowsOrgTopic($agent, 'company', LiveTopics::REPORTS))->toBeFalse();
});

test('msp tenant update broadcasts live topic event', function () {
    Event::fake([LiveTopicBroadcast::class]);

    $this->actingAs(platformAdmin())
        ->putJson('/api/v1/msp/tenants/itneck', [
            'name' => 'ITneck Updated',
        ])
        ->assertOk();

    Event::assertDispatched(LiveTopicBroadcast::class, function (LiveTopicBroadcast $event): bool {
        return $event->channelName === LiveTopics::mspChannel()
            && $event->eventName === 'updated'
            && is_array($event->payload['data'] ?? null);
    });
});

test('sending profile create broadcasts org topic', function () {
    Event::fake([LiveTopicBroadcast::class]);

    $this->actingAs(orgAdmin('itneck'))
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/sending-profiles', [
            'name' => 'Live SMTP',
            'from_name' => 'HRneck',
            'from_email' => 'noreply@itneck.test',
            'mailer' => 'smtp',
            'is_default' => true,
        ])
        ->assertCreated();

    Event::assertDispatched(LiveTopicBroadcast::class, function (LiveTopicBroadcast $event): bool {
        return $event->channelName === LiveTopics::orgChannel('itneck', LiveTopics::SENDING_PROFILES)
            && $event->eventName === 'updated';
    });
});

test('snapshot builder returns msp tenants and org metrics', function () {
    $builder = app(LiveSnapshotBuilder::class);

    $msp = $builder->forMsp();
    expect($msp['data'])->toBeArray()->not->toBeEmpty();

    app(Tenancy::class)->initialize(Tenant::query()->findOrFail('itneck'));
    $metrics = $builder->forOrgTopic(LiveTopics::METRICS);
    expect($metrics)->toHaveKey('summary')
        ->and($metrics['summary'])->toHaveKeys(['campaigns', 'recipients', 'opened', 'completed']);
});

test('org tickets and users topics require matching permissions', function () {
    $gate = app(LiveChannelGate::class);
    $admin = orgAdmin('itneck');

    expect($gate->allowsOrgTopic($admin, 'itneck', LiveTopics::TICKETS))->toBeTrue()
        ->and($gate->allowsOrgTopic($admin, 'itneck', LiveTopics::USERS))->toBeTrue()
        ->and($gate->allowsOrgTopic($admin, 'itneck', LiveTopics::TRAINING))->toBeTrue()
        ->and($gate->allowsOrgTopic($admin, 'itneck', LiveTopics::CHECKLIST_INSTANCES))->toBeTrue()
        ->and($gate->allowsOrgTopic($admin, 'company', LiveTopics::TICKETS))->toBeFalse();
});

test('org user create broadcasts users topic', function () {
    Event::fake([LiveTopicBroadcast::class]);

    $this->actingAs(orgAdmin('itneck'))
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'first_name' => 'Live',
            'last_name' => 'User',
            'email' => 'live-user-'.uniqid('', true).'@itneck.test',
            'password' => 'password123',
            'roles' => ['org_admin'],
        ])
        ->assertCreated();

    Event::assertDispatched(LiveTopicBroadcast::class, function (LiveTopicBroadcast $event): bool {
        return $event->channelName === LiveTopics::orgChannel('itneck', LiveTopics::USERS)
            && $event->eventName === 'updated';
    });
});

test('announcement create broadcasts announcements topic', function () {
    Event::fake([LiveTopicBroadcast::class]);

    $this->actingAs(orgAdmin('itneck'))
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/announcements', [
            'title' => 'Live announcement',
            'body' => 'Body for live broadcast test',
        ])
        ->assertCreated();

    Event::assertDispatched(LiveTopicBroadcast::class, function (LiveTopicBroadcast $event): bool {
        return $event->channelName === LiveTopics::orgChannel('itneck', LiveTopics::ANNOUNCEMENTS)
            && $event->eventName === 'updated';
    });
});

test('snapshot builder covers new org topics', function () {
    app(Tenancy::class)->initialize(Tenant::query()->findOrFail('itneck'));
    $builder = app(LiveSnapshotBuilder::class);

    expect($builder->forOrgTopic(LiveTopics::USERS))->toHaveKey('data')
        ->and($builder->forOrgTopic(LiveTopics::TICKETS))->toHaveKey('data')
        ->and($builder->forOrgTopic(LiveTopics::TRAINING))->toHaveKeys(['courses', 'enrollments'])
        ->and($builder->forOrgTopic(LiveTopics::REPORTS_DETAILED))->toHaveKey('overview')
        ->and($builder->forOrgTopic(LiveTopics::BRANDING))->toHaveKey('data');
});

test('failed post-response snapshot is reported and does not throw', function () {
    $this->mock(LiveSnapshotBuilder::class, function (MockInterface $mock): void {
        $mock->shouldReceive('forMsp')->once()->andThrow(new RuntimeException('Payload too large.'));
    });
    Exceptions::fake();

    app(LiveBroadcaster::class)->scheduleSnapshotAfterResponse(LiveTopics::mspChannel(), 'itneck', null);

    $this->app->terminate();

    Exceptions::assertReported(RuntimeException::class);
});

test('training snapshot includes quiz questions', function () {
    $tenancy = app(Tenancy::class);
    $tenancy->initialize(Tenant::query()->findOrFail('itneck'));

    try {
        $course = Course::query()->create([
            'title' => 'Snapshot quiz course',
            'description' => 'Questions must travel with the live payload',
            'duration_minutes' => 8,
            'is_sample' => false,
        ]);
        $quiz = Quiz::query()->create([
            'course_id' => $course->id,
            'title' => 'Snapshot quiz',
            'pass_score' => 70,
            'is_required' => false,
        ]);
        QuizQuestion::query()->create([
            'quiz_id' => $quiz->id,
            'type' => QuizQuestion::TYPE_MCQ,
            'prompt' => 'Ready?',
            'options' => ['Yes', 'No'],
            'correct_index' => 0,
        ]);

        $snapshot = app(LiveSnapshotBuilder::class)->forOrgTopic(LiveTopics::TRAINING);
        $row = collect($snapshot['courses'])->firstWhere('id', $course->id);

        expect($row)->toBeArray()
            ->and($row['quizzes'][0]['questions'])->toHaveCount(1)
            ->and($row['quizzes'][0]['questions'][0]['prompt'])->toBe('Ready?');
    } finally {
        $tenancy->end();
    }
});

test('a stopped local reverb is not reported', function () {
    $this->mock(LiveBroadcaster::class, function (MockInterface $mock): void {
        $mock->shouldReceive('updatedMsp')->once()->andThrow(new BroadcastException(
            'Pusher error: cURL error 7: Failed to connect to localhost:8080 after 0 ms: Could not connect to server for http://localhost:8080/apps/hrneck/events.',
        ));
    });
    Exceptions::fake();
    $previous = $this->app['env'];
    $this->app['env'] = 'local';

    try {
        PublishLive::msp();
    } finally {
        $this->app['env'] = $previous;
    }

    Exceptions::assertNotReported(BroadcastException::class);
});

test('an unreachable broadcast server is reported outside local', function () {
    $this->mock(LiveBroadcaster::class, function (MockInterface $mock): void {
        $mock->shouldReceive('updatedMsp')->once()->andThrow(new BroadcastException(
            'Pusher error: cURL error 7: Failed to connect to localhost:8080 after 0 ms: Could not connect to server.',
        ));
    });
    Exceptions::fake();

    PublishLive::msp();

    Exceptions::assertReported(BroadcastException::class);
});
