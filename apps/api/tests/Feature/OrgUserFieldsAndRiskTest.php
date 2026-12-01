<?php

use App\Domains\Campaigns\Actions\RecordPhishingRecipientEvent;
use App\Domains\Campaigns\Actions\ResolveCampaignAudience;
use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Models\CampaignRecipient;
use App\Domains\Checklists\Actions\CreateChecklistInstances;
use App\Domains\Checklists\Models\ChecklistAnswer;
use App\Domains\Checklists\Models\ChecklistTemplate;
use App\Domains\Checklists\Models\ChecklistTemplateVersion;
use App\Domains\UsersGroups\Actions\RecalculateOrgUserRisk;
use App\Domains\UsersGroups\Models\Group;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Domains\UsersGroups\Support\OrgUserProfileFields;
use App\Domains\UsersGroups\Support\ResolveActiveOrgUser;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Facades\Tenancy;

test('creating a user links user_id and stores profile fields', function () {
    Queue::fake();
    $admin = orgAdmin();

    $managerResponse = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'manager.boss@example.test',
            'first_name' => 'Boss',
            'last_name' => 'Manager',
        ])
        ->assertCreated();

    $managerId = (int) $managerResponse->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'profile.hire@example.test',
            'first_name' => 'Profile',
            'last_name' => 'Hire',
            'job_title' => 'Analyst',
            'hire_date' => '2026-01-15',
            'org_user_number' => 'E-100',
            'phone' => '+989121234567',
            'location' => 'Iran/Tehran',
            'employment_type' => 'full_time',
            'preferred_language' => 'fa',
            'manager_org_user_id' => $managerId,
            'risk_score' => 40,
            'risk_tier' => 'high',
        ])
        ->assertCreated()
        ->assertJsonPath('data.job_title', 'Analyst')
        ->assertJsonPath('data.employment_type', 'full_time')
        ->assertJsonPath('data.preferred_language', 'en')
        ->assertJsonPath('data.location', 'Iran/Tehran')
        ->assertJsonPath('data.risk_score', 5)
        ->assertJsonPath('data.risk_tier', 'low')
        ->assertJsonPath('data.risk_source', OrgUserProfileFields::RISK_SOURCE_COMPUTED)
        ->assertJsonPath('data.joined_via', 'manual');

    $user = User::query()->whereRaw('LOWER(email) = ?', ['profile.hire@example.test'])->first();
    expect($user)->not->toBeNull();

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUser = OrgUser::query()->where('email', 'profile.hire@example.test')->first();
    expect($orgUser)->not->toBeNull();
    expect($orgUser->user_id)->toBe($user->id);
    expect($orgUser->manager_org_user_id)->toBe($managerId);
    expect($orgUser->hire_date?->toDateString())->toBe('2026-01-15');

    $resolved = app(ResolveActiveOrgUser::class)->forUser($user);
    expect($resolved?->id)->toBe($orgUser->id);
    Tenancy::end();
});

test('updating a user ignores client risk fields and rejects invalid locations', function () {
    $admin = orgAdmin();

    $created = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'profile.update@example.test',
            'location' => 'Iran/Tehran',
            'preferred_language' => 'es',
        ])
        ->assertCreated();

    $id = (int) $created->json('data.id');
    $scoreBefore = (int) $created->json('data.risk_score');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson("/api/v1/org/users/{$id}", [
            'risk_score' => 99,
            'risk_tier' => 'high',
            'preferred_language' => 'de',
        ])
        ->assertOk()
        ->assertJsonPath('data.preferred_language', 'de')
        ->assertJsonPath('data.risk_score', $scoreBefore)
        ->assertJsonPath('data.risk_source', OrgUserProfileFields::RISK_SOURCE_COMPUTED);

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson("/api/v1/org/users/{$id}", [
            'location' => 'NotARealPlace/Nowhere',
        ])
        ->assertStatus(422);
});

test('csv import accepts extended headers and manager_email', function () {
    $admin = orgAdmin();

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    OrgUser::query()->create([
        'email' => 'csv.manager@example.test',
        'first_name' => 'Csv',
        'last_name' => 'Manager',
        'status' => 'active',
    ]);
    Tenancy::end();

    $csv = implode("\n", [
        'email,first_name,last_name,department,job_title,org_user_number,phone,location,employment_type,hire_date,manager_email,preferred_language,external_id,risk_score,risk_tier',
        'csv.report@example.test,Csv,Report,Security,Engineer,E-200,+1000,Iran/Tehran,contractor,2025-11-01,csv.manager@example.test,en,ext-200,12,low',
        '',
    ]);
    $file = UploadedFile::fake()->createWithContent('users.csv', $csv);

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->post('/api/v1/org/users/import', ['file' => $file])
        ->assertOk()
        ->assertJsonPath('imported', 1);

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $orgUser = OrgUser::query()->where('email', 'csv.report@example.test')->first();
    $manager = OrgUser::query()->where('email', 'csv.manager@example.test')->first();
    expect($orgUser)->not->toBeNull();
    expect($orgUser->job_title)->toBe('Engineer');
    expect($orgUser->org_user_number)->toBe('E-200');
    expect($orgUser->employment_type)->toBe('contractor');
    expect($orgUser->location)->toBe('Iran/Tehran');
    expect($orgUser->joined_via)->toBe('csv');
    expect($orgUser->manager_org_user_id)->toBe($manager?->id);
    expect($orgUser->risk_source)->toBe(OrgUserProfileFields::RISK_SOURCE_COMPUTED);
    expect($orgUser->risk_score)->toBe(5);
    expect($orgUser->risk_tier)->toBe('low');
    Tenancy::end();
});

test('resolve campaign audience excludes inactive users', function () {
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    $active = OrgUser::query()->create([
        'email' => 'audience.active@example.test',
        'status' => 'active',
    ]);
    $inactive = OrgUser::query()->create([
        'email' => 'audience.inactive@example.test',
        'status' => 'inactive',
    ]);
    $group = Group::query()->create([
        'name' => 'Mixed audience',
        'source' => 'manual',
        'status' => 'active',
    ]);
    $group->orgUsers()->sync([$active->id, $inactive->id]);

    $ids = app(ResolveCampaignAudience::class)->handle([], [$group->id]);
    expect($ids)->toBe([$active->id]);

    expect(fn () => app(ResolveCampaignAudience::class)->handle([$inactive->id], []))
        ->toThrow(ValidationException::class);

    Tenancy::end();
});

test('checklist instances prefill from org_user profile', function () {
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    $manager = OrgUser::query()->create([
        'email' => 'prefill.manager@example.test',
        'status' => 'active',
    ]);
    $orgUser = OrgUser::query()->create([
        'email' => 'prefill.user@example.test',
        'status' => 'active',
        'job_title' => 'Security Lead',
        'hire_date' => '2026-02-01',
        'manager_org_user_id' => $manager->id,
    ]);

    $template = ChecklistTemplate::query()->create([
        'name' => 'Prefill Template',
        'slug' => 'prefill-template-'.uniqid(),
        'category' => 'onboarding',
        'status' => 'published',
        'is_system' => false,
        'current_version' => 1,
    ]);
    ChecklistTemplateVersion::query()->create([
        'template_id' => $template->id,
        'version' => 1,
        'schema_json' => [
            'items' => [
                ['key' => 'role_title', 'type' => 'short_text', 'label' => 'Role'],
                ['key' => 'start_date', 'type' => 'date', 'label' => 'Start'],
                ['key' => 'manager_email', 'type' => 'short_text', 'label' => 'Manager'],
            ],
        ],
    ]);

    $instances = app(CreateChecklistInstances::class)->handle($template, [$orgUser->id], []);
    expect($instances)->toHaveCount(1);

    $answers = ChecklistAnswer::query()
        ->where('instance_id', $instances[0]->id)
        ->get()
        ->mapWithKeys(fn (ChecklistAnswer $answer) => [$answer->item_key => $answer->decodedValue()]);

    expect($answers['role_title'] ?? null)->toBe('Security Lead');
    expect($answers['start_date'] ?? null)->toBe('2026-02-01');
    expect($answers['manager_email'] ?? null)->toBe('prefill.manager@example.test');
    expect($instances[0]->fresh()->status)->toBe('in_progress');

    Tenancy::end();
});

test('phishing events recalculate user risk score and tier', function () {
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));

    $orgUser = OrgUser::query()->create([
        'email' => 'risk.user@example.test',
        'status' => 'active',
        'risk_score' => 0,
        'risk_tier' => 'unknown',
    ]);

    $campaign = Campaign::query()->create([
        'name' => 'Phish sim',
        'type' => 'phishing',
        'status' => 'running',
    ]);
    $recipient = CampaignRecipient::query()->create([
        'campaign_id' => $campaign->id,
        'org_user_id' => $orgUser->id,
        'status' => 'sent',
        'sent_at' => now(),
    ]);

    app(RecordPhishingRecipientEvent::class)->handle($recipient, 'clicked');
    $orgUser->refresh();
    expect($orgUser->risk_score)->toBeGreaterThan(0);
    expect($orgUser->risk_source)->toBe(OrgUserProfileFields::RISK_SOURCE_COMPUTED);

    app(RecordPhishingRecipientEvent::class)->handle($recipient->fresh(), 'submitted');
    $orgUser->refresh();
    expect($orgUser->risk_score)->toBeGreaterThanOrEqual(45);
    expect($orgUser->risk_tier)->toBeIn(['medium', 'high']);

    $beforeManual = $orgUser->risk_score;
    $orgUser->forceFill([
        'risk_score' => 10,
        'risk_tier' => 'low',
        'risk_source' => OrgUserProfileFields::RISK_SOURCE_MANUAL,
        'risk_updated_at' => now()->addMinute(),
    ])->save();

    app(RecalculateOrgUserRisk::class)->handle($orgUser->fresh());
    $orgUser->refresh();
    expect($orgUser->risk_source)->toBe(OrgUserProfileFields::RISK_SOURCE_COMPUTED);
    expect($orgUser->risk_score)->toBeGreaterThan(10);

    $this->actingAs(orgAdmin())
        ->withHeader('X-Tenant', 'itneck')
        ->postJson("/api/v1/org/users/{$orgUser->id}/recalculate-risk")
        ->assertOk()
        ->assertJsonPath('data.risk_source', OrgUserProfileFields::RISK_SOURCE_COMPUTED);

    expect($orgUser->fresh()->risk_score)->not->toBe($beforeManual > 10 ? 10 : $beforeManual);
    expect($orgUser->fresh()->risk_score)->toBeGreaterThan(10);

    Tenancy::end();
});

test('user cannot be their own manager', function () {
    $admin = orgAdmin();

    $created = $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/users', [
            'email' => 'self.manager@example.test',
            'first_name' => 'Self',
        ])
        ->assertCreated();

    $id = (int) $created->json('data.id');

    $this->actingAs($admin)
        ->withHeader('X-Tenant', 'itneck')
        ->patchJson("/api/v1/org/users/{$id}", [
            'manager_org_user_id' => $id,
        ])
        ->assertStatus(422);
});
