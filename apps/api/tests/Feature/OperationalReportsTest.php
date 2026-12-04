<?php

use App\Domains\AnalyticsReporting\Models\ReportArchive;
use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Models\CampaignRecipient;
use App\Domains\Campaigns\Models\TrainingAssignment;
use App\Domains\Campaigns\Models\TrainingAssignmentEvent;
use App\Domains\Checklists\Models\ChecklistInstance;
use App\Domains\Checklists\Models\ChecklistTemplate;
use App\Domains\Checklists\Models\ChecklistTemplateVersion;
use App\Domains\Ticketing\Models\SdDesk;
use App\Domains\Ticketing\Models\SdPriority;
use App\Domains\Ticketing\Models\SdTicket;
use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\TrainingLms\Models\Quiz;
use App\Domains\TrainingLms\Models\QuizAttempt;
use App\Domains\UsersGroups\Models\Department;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Stancl\Tenancy\Facades\Tenancy;

beforeEach(function () {
    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
});

afterEach(function () {
    if (tenant() !== null) {
        Tenancy::end();
    }
});

test('operational report sections expose risk, outcomes, queues, and performance', function () {
    $suffix = uniqid();
    $department = Department::query()->create([
        'name' => 'Ops Reports '.$suffix,
        'is_active' => true,
    ]);
    $manager = OrgUser::query()->create([
        'email' => "ops.manager.{$suffix}@example.test",
        'first_name' => 'Ops',
        'last_name' => 'Manager',
        'status' => 'active',
        'department_id' => $department->id,
    ]);
    $person = OrgUser::query()->create([
        'email' => "ops.person.{$suffix}@example.test",
        'first_name' => 'Ops',
        'last_name' => 'Person',
        'status' => 'active',
        'department_id' => $department->id,
        'job_title' => 'Analyst',
        'manager_org_user_id' => $manager->id,
        'hire_date' => '2026-06-02',
        'location' => 'Berlin',
        'employment_type' => 'full_time',
        'preferred_language' => 'de',
        'joined_via' => 'manual',
        'risk_score' => 90,
        'risk_tier' => 'high',
        'risk_source' => 'computed',
        'notification_opt_out' => true,
    ]);
    $course = Course::query()->create([
        'title' => 'Ops course '.$suffix,
        'description' => null,
        'duration_minutes' => 5,
        'is_sample' => false,
    ]);
    $quiz = Quiz::query()->create([
        'course_id' => $course->id,
        'title' => 'Ops quiz '.$suffix,
        'pass_score' => 80,
        'is_required' => true,
        'sort_order' => 1,
    ]);
    $campaign = Campaign::query()->create([
        'name' => 'Ops campaign '.$suffix,
        'type' => 'training',
        'status' => 'running',
        'is_remedial' => false,
        'starts_at' => Carbon::parse('2026-06-01 00:00:00'),
        'expires_at' => Carbon::parse('2026-06-20 00:00:00'),
        'launch_audience' => ['org_user_ids' => [$person->id], 'group_ids' => []],
    ]);
    $campaign->courses()->attach($course->id, ['sort_order' => 0]);
    CampaignRecipient::query()->create([
        'campaign_id' => $campaign->id,
        'org_user_id' => $person->id,
        'status' => 'sent',
        'sent_at' => Carbon::parse('2026-06-02 09:00:00'),
    ]);
    $assignment = TrainingAssignment::query()->create([
        'campaign_id' => $campaign->id,
        'campaign_name' => $campaign->name,
        'course_id' => $course->id,
        'course_title' => $course->title,
        'org_user_id' => $person->id,
        'org_user_name' => 'Ops Person',
        'org_user_email' => $person->email,
        'group_name' => 'Unassigned',
        'is_remedial' => false,
        'status' => 'passed',
        'sent_at' => Carbon::parse('2026-06-02 09:00:00'),
    ]);
    TrainingAssignmentEvent::query()->create([
        'training_assignment_id' => $assignment->id,
        'type' => TrainingAssignmentEvent::PASSED,
        'occurred_at' => Carbon::parse('2026-06-10 12:00:00'),
    ]);
    $overdue = TrainingAssignment::query()->create([
        'campaign_id' => $campaign->id,
        'campaign_name' => $campaign->name,
        'course_id' => $course->id,
        'course_title' => $course->title,
        'org_user_id' => $manager->id,
        'org_user_name' => 'Ops Manager',
        'org_user_email' => $manager->email,
        'group_name' => 'Unassigned',
        'is_remedial' => false,
        'status' => 'no_action',
        'sent_at' => Carbon::parse('2026-06-02 09:00:00'),
    ]);
    TrainingAssignmentEvent::query()->create([
        'training_assignment_id' => $overdue->id,
        'type' => TrainingAssignmentEvent::SENT,
        'occurred_at' => Carbon::parse('2026-06-02 09:00:00'),
    ]);
    Enrollment::query()->create([
        'course_id' => $course->id,
        'org_user_id' => $person->id,
        'status' => 'completed',
        'progress' => 100,
        'completed_at' => Carbon::parse('2026-06-10 12:00:00'),
        'attestation_pending' => true,
        'source' => 'campaign',
    ]);
    QuizAttempt::query()->create([
        'quiz_id' => $quiz->id,
        'org_user_id' => $person->id,
        'score' => 90,
        'passed' => true,
        'answers' => [],
        'started_at' => Carbon::parse('2026-06-10 11:00:00'),
    ]);
    $template = ChecklistTemplate::query()->create([
        'name' => 'Ops list '.$suffix,
        'slug' => 'ops-list-'.$suffix,
        'category' => 'custom',
        'status' => 'published',
        'current_version' => 1,
    ]);
    $version = ChecklistTemplateVersion::query()->create([
        'template_id' => $template->id,
        'version' => 1,
        'schema_json' => ['items' => [
            ['key' => 'badge', 'label' => 'Badge number', 'type' => 'short_text', 'required' => true],
        ]],
    ]);
    $checklist = ChecklistInstance::query()->create([
        'template_id' => $template->id,
        'template_version_id' => $version->id,
        'org_user_id' => $person->id,
        'title' => 'Ops checklist '.$suffix,
        'status' => ChecklistInstance::STATUS_NOT_STARTED,
        'schema_snapshot' => $version->schema_json,
        'progress_pct' => 0,
        'assigned_by' => null,
    ]);
    $checklist->forceFill(['created_at' => now()->subDays(40)])->save();
    $desk = SdDesk::query()->create([
        'name' => 'Ops desk '.$suffix,
        'slug' => 'ops-desk-'.$suffix,
        'type' => 'incident',
        'number_prefix' => 'OPS',
        'next_number' => 2,
        'is_active' => true,
    ]);
    $priority = SdPriority::query()->create([
        'desk_id' => $desk->id,
        'name' => 'High',
        'slug' => 'high-'.$suffix,
        'weight' => 3,
        'sort_order' => 1,
    ]);
    $ticket = SdTicket::query()->create([
        'desk_id' => $desk->id,
        'number' => 'OPS-'.$suffix,
        'summary' => 'Ops ticket '.$suffix,
        'priority_id' => $priority->id,
        'requester_org_user_id' => $person->id,
        'assignee_pool' => 'network',
        'first_responded_at' => Carbon::parse('2026-06-01 10:00:00'),
        'resolved_at' => Carbon::parse('2026-06-01 12:00:00'),
        'sla_response_due_at' => Carbon::parse('2026-06-01 09:00:00'),
        'sla_response_breached' => true,
    ]);
    $ticket->forceFill(['created_at' => Carbon::parse('2026-06-01 08:00:00')])->save();
    $admin = User::factory()->create([
        'name' => 'Ops Admin '.$suffix,
        'email' => "ops.admin.{$suffix}@example.test",
        'tenant_id' => 'itneck',
        'department_id' => $department->id,
        'mfa_enabled' => false,
    ]);
    setPermissionsTeamId('itneck');
    $admin->assignRole('org_admin');
    setPermissionsTeamId(null);

    $query = http_build_query([
        'department_id' => $department->id,
        'from' => '2026-06-01',
        'to' => '2026-06-30',
    ]);
    Tenancy::end();

    $actor = orgAdmin();

    $orgUsers = $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/org_users?'.$query.'&per_page=50')
        ->assertOk()
        ->assertJsonPath('data.summary.risk.distribution.high', 1)
        ->assertJsonPath('data.summary.risk.high_without_recent_training_count', 1)
        ->assertJsonPath('data.summary.people.hired_in_period', 1)
        ->assertJsonPath('data.summary.people.opt_out_count', 1)
        ->assertJsonPath('data.summary.people.no_login_count', 2);

    $row = collect($orgUsers->json('data.data'))->firstWhere('email', $person->email);
    expect($row['job_title'])->toBe('Analyst')
        ->and($row['manager'])->toBe('Ops Manager')
        ->and($row['risk_tier'])->toBe('high')
        ->and($row['has_login'])->toBeFalse()
        ->and($row['notification_opt_out'])->toBeTrue();

    $training = $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/training?'.$query.'&date_basis=completed')
        ->assertOk()
        ->json('data.summary');
    expect($training['outcomes']['current']['counts']['passed'])->toBe(1)
        ->and($training['quizzes']['passed'])->toBe(1)
        ->and($training['attestation']['pending_count'])->toBeGreaterThanOrEqual(1)
        ->and($training['by_course'][0]['label'])->toBe($course->title);

    $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/campaigns?'.$query)
        ->assertOk()
        ->assertJsonFragment([
            'name' => $campaign->name,
            'operational_status' => 'expired',
            'audience_size' => 1,
            'is_remedial' => false,
        ]);

    $checklists = $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/checklists?department_id='.$department->id)
        ->assertOk()
        ->json('data');
    expect($checklists['summary']['age_buckets']['d31_plus'])->toBeGreaterThanOrEqual(1)
        ->and($checklists['summary']['empty_questions'][0]['key'])->toBe('badge')
        ->and(collect($checklists['data'])->firstWhere('id', $checklist->id)['age_days'])->toBeGreaterThan(30);

    $ticketing = $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/ticketing?'.$query.'&desk_id='.$desk->id)
        ->assertOk();
    expect($ticketing->json('data.summary.response_minutes.median'))->toBe(120)
        ->and($ticketing->json('data.summary.resolved_in_period'))->toBe(1)
        ->and(collect($ticketing->json('data.data'))->firstWhere('id', $ticket->id)['requester_department'])->toBe($department->name)
        ->and(collect($ticketing->json('data.data'))->firstWhere('id', $ticket->id)['response_lateness_hours'])->toBe(1);

    $company = $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/company?'.$query)
        ->assertOk()
        ->json('data.data.performance.by_department');
    $performance = collect($company)->firstWhere('department', $department->name);
    expect($performance['training_passed'])->toBe(1)
        ->and($performance['high_risk'])->toBe(1)
        ->and($performance['checklists_open'])->toBeGreaterThanOrEqual(1)
        ->and($performance['phishing_sent'])->toBe(1);

    $exceptions = $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/exceptions?department_id='.$department->id)
        ->assertOk()
        ->json('data.data');
    expect(collect($exceptions)->pluck('kind'))->toContain('checklist_stale', 'high_risk', 'training_overdue');

    $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->getJson('/api/v1/org/reports/detailed/users?department_id='.$department->id)
        ->assertOk()
        ->assertJsonFragment(['email' => $admin->email]);

    $this->actingAs($actor)
        ->withHeader('X-Tenant', 'itneck')
        ->postJson('/api/v1/org/reports/detailed/org_users/export?department_id='.$department->id)
        ->assertStatus(202)
        ->assertJsonPath('queued', true);

    Tenancy::initialize(Tenant::query()->findOrFail('itneck'));
    $archive = ReportArchive::query()->where('format', 'csv')->where('scope', 'csv')->latest('id')->first();
    expect($archive)->not->toBeNull()
        ->and($archive->expires_at)->not->toBeNull();
    Tenancy::end();
});
