<?php

use App\Domains\Campaigns\Actions\MaybeCompleteTrainingCampaign;
use App\Domains\Campaigns\Jobs\SendTrainingReminderJob;
use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Models\CampaignRecipient;
use App\Domains\Tenancy\Support\TenantAddress;
use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Tenant;
use Illuminate\Support\Facades\Mail;
use Stancl\Tenancy\Facades\Tenancy;

test('campaign auto-completes when all recipients are done', function () {
    $tenant = Tenant::query()->findOrFail('itneck');
    Tenancy::initialize($tenant);

    $courseId = Course::query()->value('id');
    $orgUserId = OrgUser::query()->value('id');

    $campaign = Campaign::query()->create([
        'name' => 'Complete me',
        'type' => 'training',
        'status' => 'running',
        'starts_at' => now(),
    ]);
    $campaign->courses()->attach($courseId, ['sort_order' => 0]);

    CampaignRecipient::query()->create([
        'campaign_id' => $campaign->id,
        'org_user_id' => $orgUserId,
        'status' => 'completed',
    ]);

    app(MaybeCompleteTrainingCampaign::class)->handle($campaign->fresh());

    expect($campaign->fresh()->status)->toBe('completed');
    Tenancy::end();
});

test('cancelled campaign skips reminder job send', function () {
    Mail::fake();

    $tenant = Tenant::query()->findOrFail('itneck');
    Tenancy::initialize($tenant);

    $courseId = Course::query()->value('id');
    $orgUserId = OrgUser::query()->value('id');

    $campaign = Campaign::query()->create([
        'name' => 'Cancelled wave',
        'type' => 'training',
        'status' => 'cancelled',
    ]);
    $campaign->courses()->attach($courseId, ['sort_order' => 0]);

    $enrollment = Enrollment::query()->firstOrCreate(
        ['course_id' => $courseId, 'org_user_id' => $orgUserId],
        ['status' => 'assigned', 'progress' => 0],
    );

    $recipient = CampaignRecipient::query()->create([
        'campaign_id' => $campaign->id,
        'org_user_id' => $orgUserId,
        'status' => 'pending',
    ]);

    (new SendTrainingReminderJob($recipient->id))->handle(app(TenantAddress::class));

    expect($recipient->fresh()->status)->toBe('pending');
    Mail::assertNothingSent();
    Tenancy::end();
});

test('org can cancel a running campaign via patch', function () {
    Mail::fake();
    $user = orgAdmin();
    $tenant = Tenant::query()->findOrFail('itneck');
    Tenancy::initialize($tenant);
    $courseId = Course::query()->value('id');
    $orgUserIds = OrgUser::query()->limit(1)->pluck('id')->all();
    Tenancy::end();

    $created = $this->actingAs($user)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/campaigns', [
            'name' => 'To cancel',
            'course_id' => $courseId,
            'org_user_ids' => $orgUserIds,
            'launch' => true,
        ])
        ->assertCreated();

    $id = (int) $created->json('data.id');

    $this->actingAs($user)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson('/api/v1/org/campaigns/'.$id, ['status' => 'cancelled'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});
