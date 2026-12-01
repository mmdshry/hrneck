<?php

use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Models\CampaignRecipient;
use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\TrainingLms\Models\Lesson;
use App\Domains\TrainingLms\Models\LessonProgress;
use App\Domains\UsersGroups\Models\Group;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Tenant;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    $this->tenant = Tenant::query()->findOrFail('itneck');
});

test('org can launch training campaign by group_ids', function () {
    Mail::fake();

    Tenancy::initialize($this->tenant);
    $courseId = Course::query()->value('id');
    $orgUsers = OrgUser::query()->limit(2)->get();
    $group = Group::query()->create(['name' => 'Security team', 'source' => 'manual']);
    $group->orgUsers()->sync($orgUsers->pluck('id')->all());
    $groupId = $group->id;
    Tenancy::end();

    expect($courseId)->not->toBeNull();

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/campaigns', [
            'name' => 'Group assign wave',
            'type' => 'training',
            'course_id' => $courseId,
            'group_ids' => [$groupId],
            'launch' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'running');

    Tenancy::initialize($this->tenant);
    $campaign = Campaign::query()->where('name', 'Group assign wave')->with('recipients')->firstOrFail();
    expect($campaign->recipients)->toHaveCount($orgUsers->count());
    expect(
        Enrollment::query()->where('course_id', $courseId)->whereIn('org_user_id', $orgUsers->pluck('id'))->count()
    )->toBe($orgUsers->count());
    Tenancy::end();
});

test('org can assign multiple courses via course_ids', function () {
    Mail::fake();

    Tenancy::initialize($this->tenant);
    $orgUserIds = OrgUser::query()->limit(2)->pluck('id')->all();
    $courseA = Course::query()->create([
        'title' => 'Multi assign A',
        'description' => null,
        'duration_minutes' => 5,
        'is_sample' => false,
    ]);
    $courseB = Course::query()->create([
        'title' => 'Multi assign B',
        'description' => null,
        'duration_minutes' => 5,
        'is_sample' => false,
    ]);
    $courseIds = [$courseA->id, $courseB->id];
    Tenancy::end();

    $response = $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/training/assign', [
            'name' => 'Multi course wave',
            'course_ids' => $courseIds,
            'org_user_ids' => $orgUserIds,
            'launch' => true,
        ])
        ->assertCreated()
        ->json('data');

    expect($response['assigned_org_user_ids'])->toHaveCount(count($orgUserIds));
    expect($response['campaigns'])->toHaveCount(2);
    expect($response['courses'])->toHaveCount(2);
    expect($response['campaign']['status'])->toBe('running');
    expect($response['course']['id'])->toBe($courseIds[0]);

    Tenancy::initialize($this->tenant);
    expect(
        Enrollment::query()
            ->whereIn('course_id', $courseIds)
            ->whereIn('org_user_id', $orgUserIds)
            ->count()
    )->toBe(count($courseIds) * count($orgUserIds));
    expect(
        Campaign::query()
            ->whereHas('courses', fn ($query) => $query->whereIn('courses.id', $courseIds))
            ->where('status', 'running')
            ->count()
    )->toBe(2);
    Tenancy::end();
});

test('org can assign single article content to users', function () {
    Mail::fake();

    Tenancy::initialize($this->tenant);
    $orgUserIds = OrgUser::query()->limit(2)->pluck('id')->all();
    Tenancy::end();

    $response = $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/training/assign', [
            'name' => 'Article blast',
            'content' => [
                'title' => 'Security spotting tip',
                'content_type' => 'text',
                'body' => 'Look for odd sender domains.',
                'description' => 'One-lesson assignment',
            ],
            'org_user_ids' => $orgUserIds,
            'launch' => true,
        ])
        ->assertCreated()
        ->json('data');

    expect($response['assigned_org_user_ids'])->toHaveCount(count($orgUserIds));
    expect($response['course']['title'])->toBe('Security spotting tip');
    expect($response['course']['lessons'])->toHaveCount(1);
    expect($response['course']['lessons'][0]['content_type'])->toBe('text');
    expect($response['campaign']['status'])->toBe('running');
});

test('assign still succeeds when training reminder SMTP fails', function () {
    /** @var MockInterface&PendingMail $pending */
    $pending = Mockery::mock(PendingMail::class);
    $pending->shouldReceive('send')
        ->atLeast()
        ->once()
        ->andThrow(new RuntimeException('SMTP 550 Invalid recipient'));

    Mail::shouldReceive('to')
        ->atLeast()
        ->once()
        ->andReturn($pending);

    Tenancy::initialize($this->tenant);
    $orgUserIds = OrgUser::query()->limit(1)->pluck('id')->all();
    Tenancy::end();

    $response = $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/training/assign', [
            'name' => 'SMTP fail wave',
            'content' => [
                'title' => 'Reminder failure course',
                'content_type' => 'text',
                'body' => 'Body',
            ],
            'org_user_ids' => $orgUserIds,
            'launch' => true,
        ])
        ->assertCreated()
        ->json('data');

    expect($response['assigned_org_user_ids'])->toHaveCount(1);

    Tenancy::initialize($this->tenant);
    expect(
        Enrollment::query()
            ->where('course_id', $response['course']['id'])
            ->whereIn('org_user_id', $orgUserIds)
            ->count()
    )->toBe(1);
    expect(
        CampaignRecipient::query()
            ->where('status', 'failed')
            ->count()
    )->toBeGreaterThan(0);
    Tenancy::end();
});

test('org can filter enrollments by group and export viewing csv', function () {
    Tenancy::initialize($this->tenant);
    $course = Course::query()->create([
        'title' => 'Viewing report course',
        'description' => 'Isolated for report test',
        'duration_minutes' => 5,
        'is_sample' => false,
    ]);
    $lesson = Lesson::query()->create([
        'course_id' => $course->id,
        'title' => 'Intro',
        'content_type' => 'text',
        'body' => 'Hello',
        'sort_order' => 1,
    ]);
    $orgUsers = OrgUser::query()->limit(2)->get();
    $group = Group::query()->create(['name' => 'Report group', 'source' => 'manual']);
    $group->orgUsers()->sync([$orgUsers[0]->id]);

    $enrollment = Enrollment::query()->create([
        'course_id' => $course->id,
        'org_user_id' => $orgUsers[0]->id,
        'status' => 'in_progress',
        'progress' => 40,
        'opened_at' => now(),
        'source' => 'manual',
    ]);
    LessonProgress::query()->create([
        'enrollment_id' => $enrollment->id,
        'lesson_id' => $lesson->id,
        'status' => 'in_progress',
        'progress_pct' => 40,
        'watched_seconds' => 12,
        'opened_at' => now(),
    ]);
    Enrollment::query()->create([
        'course_id' => $course->id,
        'org_user_id' => $orgUsers[1]->id,
        'status' => 'assigned',
        'progress' => 0,
        'source' => 'manual',
    ]);
    $groupId = $group->id;
    $courseId = $course->id;
    $orgUserEmail = $orgUsers[0]->email;
    $orgUserId = $orgUsers[0]->id;
    Tenancy::end();

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->getJson("/api/v1/org/training/enrollments?group_id={$groupId}&course_id={$courseId}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.org_user_id', $orgUserId)
        ->assertJsonPath('data.0.lesson_progress.0.watched_seconds', 12);

    $csv = $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->get("/api/v1/org/training/enrollments/export?group_id={$groupId}&course_id={$courseId}")
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain('learner_email');
    expect($csv)->toContain($orgUserEmail);
    expect($csv)->toContain('watched_seconds');

    $pdfResponse = $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->get("/api/v1/org/training/enrollments/export/pdf?group_id={$groupId}&course_id={$courseId}")
        ->assertOk();

    expect($pdfResponse->headers->get('content-type'))->toContain('application/pdf');
    expect($pdfResponse->streamedContent())->toStartWith('%PDF');
});
