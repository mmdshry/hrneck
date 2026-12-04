<?php

namespace App\Domains\AnalyticsReporting\Actions;

use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Models\CampaignRecipient;
use App\Domains\Campaigns\Models\TrainingAssignment;
use App\Domains\Campaigns\Models\TrainingAssignmentEvent;
use App\Domains\Checklists\Models\ChecklistAnswer;
use App\Domains\Checklists\Models\ChecklistInstance;
use App\Domains\Ticketing\Models\SdDesk;
use App\Domains\Ticketing\Models\SdTicket;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\TrainingLms\Models\QuizAttempt;
use App\Domains\UsersGroups\Actions\RecalculateOrgUserRisk;
use App\Domains\UsersGroups\Models\Group;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\TenantMembership;
use App\Models\User;
use App\Support\OrgTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Operational numbers the reporting screen adds on top of the raw section tables:
 * risk, training outcomes, queues, department performance, and the action list.
 */
class BuildOrgOperationalInsights
{
    public const HIGH_NO_ACTION_PCT = 50;

    public const STALE_CHECKLIST_DAYS = 30;

    public const DUE_SOON_DAYS = 7;

    public const ROW_CAP = 100;

    public function __construct(
        private readonly ClassifyTrainingAssignmentOutcome $classifier,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function risk(array $filters): array
    {
        $people = $this->orgUsers($filters)->get();
        $distribution = ['unknown' => 0, 'low' => 0, 'medium' => 0, 'high' => 0];
        $bySource = ['manual' => 0, 'computed' => 0];

        foreach ($people as $person) {
            if ($person->status !== 'active') {
                continue;
            }
            $tier = (string) ($person->risk_tier ?: 'unknown');
            if (! isset($distribution[$tier])) {
                $tier = 'unknown';
            }
            $distribution[$tier]++;
            $source = (string) ($person->risk_source ?: '');
            if (isset($bySource[$source])) {
                $bySource[$source]++;
            }
        }

        $staleBefore = now()->subDays(RecalculateOrgUserRisk::WINDOW_DAYS);
        $stale = $people->filter(function (OrgUser $person) use ($staleBefore): bool {
            if ($person->status !== 'active' || $person->risk_tier !== 'high') {
                return false;
            }
            $last = $person->last_training_completed_at;

            return $last === null || $last->lt($staleBefore);
        })->values();

        $period = $this->period($filters);
        $drivers = $this->riskDrivers($people, $period['start'], $period['end']);

        return [
            'period' => $this->periodPayload($period),
            'distribution' => $distribution,
            'by_source' => $bySource,
            'high_without_recent_training_count' => $stale->count(),
            'high_without_recent_training' => $stale->take(self::ROW_CAP)->map(fn (OrgUser $person): array => $this->personRiskRow($person, $drivers['by_user'][$person->id] ?? null))->values()->all(),
            'drivers' => array_slice($drivers['rows'], 0, self::ROW_CAP),
            'driver_events_by_month' => $drivers['by_month'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function people(array $filters): array
    {
        $period = $this->period($filters);
        $people = $this->orgUsers($filters)->with('manager')->get();
        $active = $people->where('status', 'active');
        $hired = $people->filter(function (OrgUser $person) use ($period): bool {
            $hire = $person->hire_date;
            if ($hire === null) {
                return false;
            }

            return $hire->copy()->startOfDay()->gte($period['start']->copy()->startOfDay())
                && $hire->copy()->endOfDay()->lte($period['end']);
        });

        $byLocation = $active->groupBy(fn (OrgUser $person): string => $person->location ?: 'Unassigned')
            ->map(fn (Collection $rows): int => $rows->count())
            ->sortDesc()
            ->all();
        $byEmployment = $active->groupBy(fn (OrgUser $person): string => $person->employment_type ?: 'unknown')
            ->map(fn (Collection $rows): int => $rows->count())
            ->sortDesc()
            ->all();

        $training = $this->classified($filters, false);
        $current = $training['current'];
        $passedByUser = [];
        $assignedByUser = [];
        foreach ($current as $row) {
            $userId = $row['assignment']->org_user_id;
            if ($userId === null) {
                continue;
            }
            $assignedByUser[$userId] = ($assignedByUser[$userId] ?? 0) + 1;
            if ($row['status'] === 'passed') {
                $passedByUser[$userId] = ($passedByUser[$userId] ?? 0) + 1;
            }
        }

        $openChecklists = ChecklistInstance::query()
            ->whereIn('status', [ChecklistInstance::STATUS_NOT_STARTED, ChecklistInstance::STATUS_IN_PROGRESS])
            ->whereIn('org_user_id', $people->pluck('id')->all() ?: [0])
            ->selectRaw('org_user_id, count(*) as c')
            ->groupBy('org_user_id')
            ->pluck('c', 'org_user_id');

        $teams = [];
        foreach ($people->whereNotNull('manager_org_user_id')->groupBy('manager_org_user_id') as $managerId => $team) {
            $manager = $team->first()?->manager;
            $assigned = 0;
            $passed = 0;
            $high = 0;
            $open = 0;
            foreach ($team as $member) {
                $assigned += $assignedByUser[$member->id] ?? 0;
                $passed += $passedByUser[$member->id] ?? 0;
                if ($member->status === 'active' && $member->risk_tier === 'high') {
                    $high++;
                }
                $open += (int) ($openChecklists[$member->id] ?? 0);
            }
            $teams[] = [
                'manager_id' => (int) $managerId,
                'manager' => $this->personName($manager),
                'team_size' => $team->count(),
                'passed_pct' => $this->classifier->pct($passed, $assigned),
                'high_risk' => $high,
                'open_checklists' => $open,
            ];
        }
        usort($teams, fn (array $left, array $right): int => $right['high_risk'] <=> $left['high_risk'] ?: $right['team_size'] <=> $left['team_size']);

        $noLogin = $active->whereNull('user_id')->values();
        $optOut = $people->where('notification_opt_out', true)->values();

        return [
            'period' => $this->periodPayload($period),
            'active' => $active->count(),
            'inactive' => $people->count() - $active->count(),
            'hired_in_period' => $hired->count(),
            'by_location' => $byLocation,
            'by_employment_type' => $byEmployment,
            'manager_teams' => array_slice($teams, 0, self::ROW_CAP),
            'no_login_count' => $noLogin->count(),
            'no_login' => $noLogin->take(self::ROW_CAP)->map(fn (OrgUser $person): array => $this->personBrief($person))->values()->all(),
            'opt_out_count' => $optOut->count(),
            'opt_out' => $optOut->take(self::ROW_CAP)->map(fn (OrgUser $person): array => $this->personBrief($person))->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function training(array $filters): array
    {
        $period = $this->period($filters);
        $primary = $this->classified($filters, false);
        $remedial = $this->classified($filters, true);
        $currentSummary = $this->classifier->summarize($primary['current']);
        $previousSummary = $this->classifier->summarize($primary['previous']);
        $deltas = [];
        foreach (ClassifyTrainingAssignmentOutcome::STATUS_ORDER as $key) {
            $deltas[$key] = $currentSummary['percents'][$key] - $previousSummary['percents'][$key];
        }

        $months = [];
        $cursor = $period['start']->copy()->startOfMonth();
        $guard = 0;
        while ($cursor->lte($period['end']) && $guard < 12) {
            $monthStart = $cursor->lt($period['start']) ? $period['start']->copy() : $cursor->copy();
            $monthEnd = $cursor->copy()->endOfMonth();
            if ($monthEnd->gt($period['end'])) {
                $monthEnd = $period['end']->copy();
            }
            $summary = $this->classifier->summarize($this->classifier->classify(
                $primary['assignments'],
                $monthStart,
                $monthEnd,
                $period['timezone'],
            ));
            $months[] = [
                'label' => $cursor->format('Y-m'),
                'assigned' => $summary['assigned'],
                'percents' => $summary['percents'],
            ];
            $cursor->addMonth();
            $guard++;
        }

        return [
            'period' => $this->periodPayload($period),
            'outcomes' => [
                'current' => $currentSummary,
                'previous' => $previousSummary,
                'deltas' => $deltas,
            ],
            'months' => $months,
            'remedial' => $this->classifier->summarize($remedial['current']),
            'overdue' => $this->overdueTraining($filters),
            'quizzes' => $this->quizzes($filters, $period),
            'attestation' => $this->attestation($filters),
            'by_course' => $this->rollup($primary['current'], 'course_title'),
            'by_group' => $this->rollup($primary['current'], 'group_name'),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function campaignQueues(array $filters): array
    {
        $query = Campaign::query()->where('type', 'training');
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('recipients.orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        $campaigns = $query->get();
        $stats = $this->funnel($campaigns->pluck('id')->all(), $filters);
        $now = now(OrgTimezone::current());
        $highNoAction = [];
        $expiredIncomplete = [];

        foreach ($campaigns as $campaign) {
            $row = $stats[$campaign->id] ?? ['recipients' => 0, 'opened' => 0, 'completed' => 0];
            $recipients = (int) $row['recipients'];
            $opened = (int) $row['opened'];
            $completed = (int) $row['completed'];
            $noActionPct = $recipients > 0 ? (int) round((max(0, $recipients - $opened) / $recipients) * 100) : 0;
            $item = [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'status' => $campaign->status,
                'expires_at' => optional($campaign->expires_at)?->toIso8601String(),
                'recipients' => $recipients,
                'completed' => $completed,
                'no_action_pct' => $noActionPct,
                'href' => '/org/campaigns',
            ];
            if ($campaign->status === 'running' && $recipients > 0 && $noActionPct >= self::HIGH_NO_ACTION_PCT) {
                $highNoAction[] = $item;
            }
            if ($campaign->expires_at !== null && $campaign->isExpiredAt($now) && $recipients > $completed) {
                $expiredIncomplete[] = $item;
            }
        }

        usort($highNoAction, fn (array $left, array $right): int => $right['no_action_pct'] <=> $left['no_action_pct']);
        usort($expiredIncomplete, fn (array $left, array $right): int => strcmp((string) $left['expires_at'], (string) $right['expires_at']));

        return [
            'high_no_action' => array_slice($highNoAction, 0, self::ROW_CAP),
            'expired_incomplete' => array_slice($expiredIncomplete, 0, self::ROW_CAP),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function checklists(array $filters): array
    {
        $period = $this->period($filters);
        $open = $this->checklistQuery($filters)
            ->whereIn('status', [ChecklistInstance::STATUS_NOT_STARTED, ChecklistInstance::STATUS_IN_PROGRESS])
            ->with('orgUser')
            ->get();

        $buckets = ['d0_7' => 0, 'd8_30' => 0, 'd31_plus' => 0];
        $notStarted = 0;
        $inProgress = 0;
        foreach ($open as $instance) {
            if ($instance->status === ChecklistInstance::STATUS_NOT_STARTED) {
                $notStarted++;
            } else {
                $inProgress++;
            }
            $anchor = $instance->status === ChecklistInstance::STATUS_IN_PROGRESS
                ? ($instance->started_at ?? $instance->created_at)
                : $instance->created_at;
            $days = $anchor === null ? 0 : (int) $anchor->diffInDays(now());
            if ($days <= 7) {
                $buckets['d0_7']++;
            } elseif ($days <= 30) {
                $buckets['d8_30']++;
            } else {
                $buckets['d31_plus']++;
            }
        }

        $cancelled = $this->checklistQuery($filters)
            ->where('status', ChecklistInstance::STATUS_CANCELLED)
            ->where('updated_at', '>=', $period['start']->copy()->utc())
            ->where('updated_at', '<=', $period['end']->copy()->utc())
            ->count();

        return [
            'period' => $this->periodPayload($period),
            'age_buckets' => $buckets,
            'not_started' => $notStarted,
            'in_progress' => $inProgress,
            'cancelled_in_period' => $cancelled,
            'empty_questions' => $this->emptyQuestions($open),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function ticketing(array $filters): array
    {
        $period = $this->period($filters);
        $start = $period['start']->copy()->utc();
        $end = $period['end']->copy()->utc();
        $base = $this->ticketQuery($filters);

        $createdInPeriod = (clone $base)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<=', $end)
            ->count();
        $resolvedInPeriod = (clone $base)
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $start)
            ->where('resolved_at', '<=', $end)
            ->count();

        $responseMinutes = $this->durations((clone $base)
            ->whereNotNull('first_responded_at')
            ->where('first_responded_at', '>=', $start)
            ->where('first_responded_at', '<=', $end)
            ->get(['created_at', 'first_responded_at']), 'first_responded_at');
        $resolveMinutes = $this->durations((clone $base)
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $start)
            ->where('resolved_at', '<=', $end)
            ->get(['created_at', 'resolved_at']), 'resolved_at');

        $open = (clone $base)->whereNull('resolved_at')->with(['priority', 'assignee'])->get();
        $age = ['d0_1' => 0, 'd1_3' => 0, 'd3_7' => 0, 'd7_plus' => 0];
        $load = [];
        foreach ($open as $ticket) {
            $days = $ticket->created_at === null ? 0 : $ticket->created_at->diffInDays(now());
            if ($days < 1) {
                $age['d0_1']++;
            } elseif ($days < 3) {
                $age['d1_3']++;
            } elseif ($days < 7) {
                $age['d3_7']++;
            } else {
                $age['d7_plus']++;
            }
            $key = $ticket->assignee_user_id !== null
                ? 'user:'.$ticket->assignee_user_id
                : 'pool:'.($ticket->assignee_pool ?: 'unassigned');
            if (! isset($load[$key])) {
                $load[$key] = [
                    'assignee' => $ticket->assignee?->name,
                    'pool' => $ticket->assignee_pool,
                    'open' => 0,
                    'breached' => 0,
                    'oldest_days' => 0,
                ];
            }
            $load[$key]['open']++;
            if ($ticket->sla_response_breached || $ticket->sla_resolve_breached) {
                $load[$key]['breached']++;
            }
            $load[$key]['oldest_days'] = max($load[$key]['oldest_days'], (int) $days);
        }
        $loadRows = array_values($load);
        usort($loadRows, fn (array $left, array $right): int => $right['open'] <=> $left['open']);

        $byPriority = $this->percentileGroups((clone $base)
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $start)
            ->where('resolved_at', '<=', $end)
            ->with('priority')
            ->get(), 'priority');
        $byDesk = $this->percentileGroups((clone $base)
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $start)
            ->where('resolved_at', '<=', $end)
            ->with('desk')
            ->get(), 'desk');

        return [
            'period' => $this->periodPayload($period),
            'created_in_period' => $createdInPeriod,
            'resolved_in_period' => $resolvedInPeriod,
            'response_minutes' => $responseMinutes,
            'resolve_minutes' => $resolveMinutes,
            'open_age' => $age,
            'assignee_load' => array_slice($loadRows, 0, self::ROW_CAP),
            'resolve_by_priority' => $byPriority,
            'resolve_by_desk' => $byDesk,
            'desks' => SdDesk::query()->orderBy('name')->get(['id', 'name'])->map(fn (SdDesk $desk): array => [
                'id' => $desk->id,
                'name' => $desk->name,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function departmentPerformance(array $filters): array
    {
        $period = $this->period($filters);
        $people = $this->orgUsers($filters)->get();
        $departments = [];
        foreach ($people as $person) {
            $label = trim((string) $person->department) !== '' ? (string) $person->department : 'Unassigned';
            if (! isset($departments[$label])) {
                $departments[$label] = $this->emptyPerformance($label);
            }
            if ($person->status === 'active') {
                $departments[$label]['active_org_users']++;
                if ($person->risk_tier === 'high') {
                    $departments[$label]['high_risk']++;
                }
            }
        }

        foreach ($this->classified($filters, false)['current'] as $row) {
            $label = $this->departmentLabel($row['assignment']->orgUser);
            $departments[$label] ??= $this->emptyPerformance($label);
            $departments[$label]['training_assigned']++;
            $status = $row['status'];
            if (isset($departments[$label]['training_'.$status])) {
                $departments[$label]['training_'.$status]++;
            }
        }

        $this->addPhishing($departments, $filters, $period);
        $this->addChecklistPerformance($departments, $filters, $period);
        $this->addTicketPerformance($departments, $filters);

        $rows = array_values($departments);
        usort($rows, fn (array $left, array $right): int => $right['active_org_users'] <=> $left['active_org_users']);

        $groupRows = [];
        if (! empty($filters['group_id'])) {
            $group = Group::query()->find((int) $filters['group_id']);
            if ($group !== null) {
                $groupRows[] = [
                    'id' => $group->id,
                    'name' => $group->name,
                    'active_org_users' => $people->where('status', 'active')->count(),
                    'high_risk' => $people->where('status', 'active')->where('risk_tier', 'high')->count(),
                ];
            }
        }

        return [
            'period' => $this->periodPayload($period),
            'by_department' => $rows,
            'by_group' => $groupRows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function exceptions(array $filters): array
    {
        $rows = [];
        foreach ($this->overdueTraining($filters) as $item) {
            if ($item['kind'] !== 'overdue') {
                continue;
            }
            $rows[] = $this->exception('training_overdue', $item['person'], $item['email'], $item['manager'], $item['department'], $item['course'], $item['expires_at'], $item['expires_at'], '/org/training', $item['org_user_id']);
        }

        $period = $this->period($filters);
        foreach ($this->classified($filters, false)['current'] as $row) {
            if ($row['status'] !== 'failed') {
                continue;
            }
            $assignment = $row['assignment'];
            $person = $assignment->orgUser;
            $rows[] = $this->exception(
                'training_failed',
                $assignment->org_user_name,
                $assignment->org_user_email,
                $this->personName($person?->manager),
                $person?->department,
                $assignment->course_title,
                $assignment->campaign_name,
                $row['at']->toIso8601String(),
                '/org/training',
                $assignment->org_user_id,
            );
        }

        $openChecklists = $this->checklistQuery($filters)
            ->whereIn('status', [ChecklistInstance::STATUS_NOT_STARTED, ChecklistInstance::STATUS_IN_PROGRESS])
            ->with('orgUser.manager')
            ->get();
        foreach ($openChecklists as $instance) {
            $anchor = $instance->status === ChecklistInstance::STATUS_IN_PROGRESS
                ? ($instance->started_at ?? $instance->created_at)
                : $instance->created_at;
            $days = $anchor === null ? 0 : (int) $anchor->diffInDays(now());
            if ($days <= self::STALE_CHECKLIST_DAYS) {
                continue;
            }
            $person = $instance->orgUser;
            $rows[] = $this->exception(
                'checklist_stale',
                $this->personName($person),
                $person?->email,
                $this->personName($person?->manager),
                $person?->department,
                $instance->title,
                $days.'d',
                optional($anchor)?->toIso8601String(),
                '/org/checklists/instances/'.$instance->id,
                $person?->id,
            );
        }

        $tickets = $this->ticketQuery($filters)->whereNull('resolved_at')->with(['requesterOrgUser.manager', 'priority'])->get();
        foreach ($tickets as $ticket) {
            $person = $ticket->requesterOrgUser;
            $days = $ticket->created_at === null ? 0 : (int) $ticket->created_at->diffInDays(now());
            if ($ticket->sla_response_breached || $ticket->sla_resolve_breached) {
                $rows[] = $this->exception(
                    'ticket_sla',
                    $this->personName($person),
                    $person?->email,
                    $this->personName($person?->manager),
                    $person?->department,
                    $ticket->number.' '.$ticket->summary,
                    $ticket->sla_response_breached ? 'response' : 'resolve',
                    optional($ticket->created_at)?->toIso8601String(),
                    '/org/ticketing/tickets/'.$ticket->id,
                    $person?->id,
                );
            } elseif ($days > self::DUE_SOON_DAYS && $this->isHighPriority($ticket->priority?->name)) {
                $rows[] = $this->exception(
                    'ticket_aged_high',
                    $this->personName($person),
                    $person?->email,
                    $this->personName($person?->manager),
                    $person?->department,
                    $ticket->number.' '.$ticket->summary,
                    $days.'d',
                    optional($ticket->created_at)?->toIso8601String(),
                    '/org/ticketing/tickets/'.$ticket->id,
                    $person?->id,
                );
            }
        }

        foreach ($this->orgUsers($filters)->where('status', 'active')->where('risk_tier', 'high')->with('manager')->get() as $person) {
            $rows[] = $this->exception(
                'high_risk',
                $this->personName($person),
                $person->email,
                $this->personName($person->manager),
                $person->department,
                'risk '.$person->risk_score,
                (string) $person->risk_source,
                optional($person->risk_updated_at)?->toIso8601String(),
                '/org/users/'.$person->id,
                $person->id,
            );
        }

        $rows = array_merge($rows, $this->phishingWithoutRemedial($filters, $period));
        $rows = array_slice($rows, 0, self::ROW_CAP * 2);

        return [
            'period' => $this->periodPayload($period),
            'total' => count($rows),
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function privilegedWithoutMfa(array $filters): array
    {
        $departmentId = isset($filters['department_id']) ? (int) $filters['department_id'] : null;
        $tenantId = (string) tenant('id');
        $query = User::query()->inTenant($tenantId)->with('roles');
        if ($departmentId) {
            $query->where(function (Builder $scoped) use ($tenantId, $departmentId): void {
                $scoped->whereIn('users.id', TenantMembership::query()
                    ->where('tenant_id', $tenantId)
                    ->where('department_id', $departmentId)
                    ->select('user_id'))
                    ->orWhere('users.department_id', $departmentId);
            });
        }

        $previous = getPermissionsTeamId();
        setPermissionsTeamId($tenantId);
        try {
            $rows = [];
            foreach ($query->get() as $user) {
                $roles = $user->roles->pluck('name')->all();
                $privileged = false;
                foreach ($roles as $role) {
                    if (str_contains(strtolower((string) $role), 'admin')) {
                        $privileged = true;
                        break;
                    }
                }
                if ($privileged && ! $user->mfa_enabled) {
                    $rows[] = [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'roles' => $roles,
                    ];
                }
            }
        } finally {
            setPermissionsTeamId($previous);
        }

        return [
            'mfa_off_admins' => array_slice($rows, 0, self::ROW_CAP),
            'mfa_off_admins_count' => count($rows),
        ];
    }

    /**
     * @return array{groups: list<array{id: int, name: string}>, desks: list<array{id: int, name: string}>}
     */
    public function filterOptions(): array
    {
        return [
            'groups' => Group::query()->orderBy('name')->get(['id', 'name'])->map(fn (Group $group): array => [
                'id' => $group->id,
                'name' => $group->name,
            ])->all(),
            'desks' => SdDesk::query()->orderBy('name')->get(['id', 'name'])->map(fn (SdDesk $desk): array => [
                'id' => $desk->id,
                'name' => $desk->name,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<OrgUser>
     */
    private function orgUsers(array $filters): Builder
    {
        $query = OrgUser::query();
        if (! empty($filters['department_id'])) {
            $query->where('department_id', (int) $filters['department_id']);
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{start: Carbon, end: Carbon, previous_start: Carbon, previous_end: Carbon, timezone: string, assumed: bool}
     */
    private function period(array $filters): array
    {
        $timezone = OrgTimezone::current();
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        if ($from instanceof Carbon && $to instanceof Carbon) {
            $start = $from->copy()->timezone($timezone);
            $end = $to->copy()->timezone($timezone);
            $seconds = max(1, (int) $start->diffInSeconds($end));
            $previousEnd = $start->copy()->subSecond();
            $previousStart = $previousEnd->copy()->subSeconds($seconds);

            return [
                'start' => $start,
                'end' => $end,
                'previous_start' => $previousStart,
                'previous_end' => $previousEnd,
                'timezone' => $timezone,
                'assumed' => false,
            ];
        }

        $end = now($timezone)->endOfDay();
        $start = now($timezone)->subDays(RecalculateOrgUserRisk::WINDOW_DAYS)->startOfDay();
        $seconds = max(1, (int) $start->diffInSeconds($end));
        $previousEnd = $start->copy()->subSecond();

        return [
            'start' => $start,
            'end' => $end,
            'previous_start' => $previousEnd->copy()->subSeconds($seconds),
            'previous_end' => $previousEnd,
            'timezone' => $timezone,
            'assumed' => true,
        ];
    }

    /**
     * @param  array{start: Carbon, end: Carbon, previous_start: Carbon, previous_end: Carbon, timezone: string, assumed: bool}  $period
     * @return array<string, mixed>
     */
    private function periodPayload(array $period): array
    {
        return [
            'from' => $period['start']->toIso8601String(),
            'to' => $period['end']->toIso8601String(),
            'previous_from' => $period['previous_start']->toIso8601String(),
            'previous_to' => $period['previous_end']->toIso8601String(),
            'assumed' => $period['assumed'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{assignments: Collection<int, TrainingAssignment>, current: Collection<int, array{assignment: TrainingAssignment, status: string, at: Carbon}>, previous: Collection<int, array{assignment: TrainingAssignment, status: string, at: Carbon}>}
     */
    private function classified(array $filters, bool $remedial): array
    {
        $period = $this->period($filters);
        $start = $period['previous_start']->copy()->utc();
        $end = $period['end']->copy()->utc();
        $query = TrainingAssignment::query()
            ->with(['orgUser.manager', 'events' => function ($events) use ($start, $end): void {
                $events->whereBetween('occurred_at', [$start, $end]);
            }])
            ->where('is_remedial', $remedial)
            ->whereHas('events', function ($events) use ($start, $end): void {
                $events->whereBetween('occurred_at', [$start, $end]);
            });
        if (! empty($filters['department_id']) || ! empty($filters['group_id'])) {
            $query->whereHas('orgUser', function (Builder $orgUser) use ($filters): void {
                if (! empty($filters['department_id'])) {
                    $orgUser->where('department_id', (int) $filters['department_id']);
                }
                if (! empty($filters['group_id'])) {
                    $groupId = (int) $filters['group_id'];
                    $orgUser->whereHas('groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
                }
            });
        }

        $assignments = $query->get();

        return [
            'assignments' => $assignments,
            'current' => $this->classifier->classify($assignments, $period['start'], $period['end'], $period['timezone']),
            'previous' => $this->classifier->classify($assignments, $period['previous_start'], $period['previous_end'], $period['timezone']),
        ];
    }

    /**
     * @param  Collection<int, OrgUser>  $people
     * @return array{rows: list<array<string, mixed>>, by_user: array<int, array{clicks: int, submits: int, reports: int}>, by_month: list<array<string, mixed>>}
     */
    private function riskDrivers(Collection $people, Carbon $start, Carbon $end): array
    {
        $ids = $people->pluck('id')->all();
        $byUser = [];
        $byMonth = [];
        if ($ids === []) {
            return ['rows' => [], 'by_user' => [], 'by_month' => []];
        }

        $recipients = CampaignRecipient::query()
            ->whereIn('org_user_id', $ids)
            ->where(function (Builder $query) use ($start, $end): void {
                $utcStart = $start->copy()->utc();
                $utcEnd = $end->copy()->utc();
                $query->whereBetween('clicked_at', [$utcStart, $utcEnd])
                    ->orWhereBetween('submitted_at', [$utcStart, $utcEnd])
                    ->orWhereBetween('reported_at', [$utcStart, $utcEnd]);
            })
            ->get(['org_user_id', 'clicked_at', 'submitted_at', 'reported_at']);

        $timezone = OrgTimezone::current();
        foreach ($recipients as $recipient) {
            $userId = (int) $recipient->org_user_id;
            $byUser[$userId] ??= ['clicks' => 0, 'submits' => 0, 'reports' => 0];
            foreach (['clicked_at' => 'clicks', 'submitted_at' => 'submits', 'reported_at' => 'reports'] as $column => $key) {
                $at = $recipient->getAttribute($column);
                if (! $at instanceof Carbon || $at->lt($start) || $at->gt($end)) {
                    continue;
                }
                $byUser[$userId][$key]++;
                $month = $at->copy()->timezone($timezone)->format('Y-m');
                $byMonth[$month] ??= ['month' => $month, 'clicks' => 0, 'submits' => 0, 'reports' => 0];
                $byMonth[$month][$key]++;
            }
        }

        $rows = [];
        foreach ($people as $person) {
            if (($person->risk_source ?? '') !== 'computed' || ! isset($byUser[$person->id])) {
                continue;
            }
            $rows[] = $this->personRiskRow($person, $byUser[$person->id]);
        }
        usort($rows, fn (array $left, array $right): int => $right['submits'] <=> $left['submits'] ?: $right['clicks'] <=> $left['clicks']);
        ksort($byMonth);

        return [
            'rows' => $rows,
            'by_user' => $byUser,
            'by_month' => array_values($byMonth),
        ];
    }

    /**
     * @param  array{clicks: int, submits: int, reports: int}|null  $driver
     * @return array<string, mixed>
     */
    private function personRiskRow(OrgUser $person, ?array $driver): array
    {
        return [
            'id' => $person->id,
            'email' => $person->email,
            'name' => $this->personName($person),
            'department' => $person->department,
            'risk_score' => $person->risk_score,
            'risk_tier' => $person->risk_tier,
            'risk_source' => $person->risk_source,
            'risk_updated_at' => optional($person->risk_updated_at)?->toIso8601String(),
            'last_training_completed_at' => optional($person->last_training_completed_at)?->toIso8601String(),
            'clicks' => $driver['clicks'] ?? 0,
            'submits' => $driver['submits'] ?? 0,
            'reports' => $driver['reports'] ?? 0,
            'href' => '/org/users/'.$person->id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function personBrief(OrgUser $person): array
    {
        return [
            'id' => $person->id,
            'email' => $person->email,
            'name' => $this->personName($person),
            'department' => $person->department,
            'href' => '/org/users/'.$person->id,
        ];
    }

    private function personName(?OrgUser $person): string
    {
        if ($person === null) {
            return '';
        }

        $name = trim(($person->first_name ?? '').' '.($person->last_name ?? ''));

        return $name !== '' ? $name : (string) $person->email;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array<string, mixed>>
     */
    private function overdueTraining(array $filters): array
    {
        $soon = now()->addDays(self::DUE_SOON_DAYS);
        $query = TrainingAssignment::query()
            ->with(['orgUser.manager', 'campaign'])
            ->where('is_remedial', false)
            ->whereHas('campaign', function (Builder $campaign) use ($soon): void {
                $campaign->whereNotNull('expires_at')->where('expires_at', '<=', $soon);
            })
            ->whereDoesntHave('events', fn (Builder $events) => $events->where('type', TrainingAssignmentEvent::PASSED));
        if (! empty($filters['department_id']) || ! empty($filters['group_id'])) {
            $query->whereHas('orgUser', function (Builder $orgUser) use ($filters): void {
                if (! empty($filters['department_id'])) {
                    $orgUser->where('department_id', (int) $filters['department_id']);
                }
                if (! empty($filters['group_id'])) {
                    $groupId = (int) $filters['group_id'];
                    $orgUser->whereHas('groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
                }
            });
        }

        $now = now();
        $rows = [];
        foreach ($query->limit(self::ROW_CAP)->get() as $assignment) {
            $expires = $assignment->campaign?->expires_at;
            $person = $assignment->orgUser;
            $rows[] = [
                'kind' => $expires !== null && $expires->lt($now) ? 'overdue' : 'due_soon',
                'org_user_id' => $assignment->org_user_id,
                'person' => $assignment->org_user_name,
                'email' => $assignment->org_user_email,
                'manager' => $this->personName($person?->manager),
                'department' => $person?->department,
                'course' => $assignment->course_title,
                'campaign' => $assignment->campaign_name,
                'expires_at' => optional($expires)?->toIso8601String(),
            ];
        }

        return $rows;
    }

    /**
     * @param  array{start: Carbon, end: Carbon, previous_start: Carbon, previous_end: Carbon, timezone: string, assumed: bool}  $period
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function quizzes(array $filters, array $period): array
    {
        $query = QuizAttempt::query()
            ->join('quizzes', 'quizzes.id', '=', 'quiz_attempts.quiz_id')
            ->join('org_users', 'org_users.id', '=', 'quiz_attempts.org_user_id')
            ->where('quiz_attempts.started_at', '>=', $period['start']->copy()->utc())
            ->where('quiz_attempts.started_at', '<=', $period['end']->copy()->utc());
        if (! empty($filters['department_id'])) {
            $query->where('org_users.department_id', (int) $filters['department_id']);
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereExists(function ($exists) use ($groupId): void {
                $exists->selectRaw('1')
                    ->from('group_org_user')
                    ->whereColumn('group_org_user.org_user_id', 'org_users.id')
                    ->where('group_org_user.group_id', $groupId);
            });
        }

        $attempts = $query->get([
            'quiz_attempts.id',
            'quiz_attempts.quiz_id',
            'quiz_attempts.org_user_id',
            'quiz_attempts.score',
            'quiz_attempts.passed',
            'quiz_attempts.started_at',
            'quizzes.title as quiz_title',
            'org_users.email',
            'org_users.first_name',
            'org_users.last_name',
        ]);

        $latest = [];
        $attemptCounts = [];
        foreach ($attempts as $attempt) {
            $key = $attempt->org_user_id.'-'.$attempt->quiz_id;
            $attemptCounts[$key] = ($attemptCounts[$key] ?? 0) + 1;
            $started = $attempt->started_at;
            $current = $latest[$key]->started_at ?? null;
            if (! isset($latest[$key]) || ($started instanceof Carbon && $current instanceof Carbon && $started->gt($current))) {
                $latest[$key] = $attempt;
            }
        }

        $passed = 0;
        $failed = 0;
        $rows = [];
        foreach ($latest as $key => $attempt) {
            if ($attempt->passed) {
                $passed++;
            } else {
                $failed++;
            }
            $rows[] = [
                'email' => $attempt->email,
                'name' => trim(($attempt->first_name ?? '').' '.($attempt->last_name ?? '')),
                'quiz' => $attempt->quiz_title,
                'score' => $attempt->score,
                'passed' => (bool) $attempt->passed,
                'attempts' => $attemptCounts[$key] ?? 1,
                'started_at' => optional($attempt->started_at)?->toIso8601String(),
            ];
        }

        return [
            'passed' => $passed,
            'failed' => $failed,
            'rows' => array_slice($rows, 0, self::ROW_CAP),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function attestation(array $filters): array
    {
        $query = Enrollment::query()->with(['orgUser', 'course'])->where('attestation_pending', true);
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('orgUser', fn (Builder $orgUser) => $orgUser->where('department_id', $departmentId));
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('orgUser.groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }
        $pendingCount = (clone $query)->count();
        $pending = $query->limit(self::ROW_CAP)->get();

        return [
            'pending_count' => $pendingCount,
            'rows' => $pending->map(fn (Enrollment $enrollment): array => [
                'email' => $enrollment->orgUser?->email,
                'name' => $this->personName($enrollment->orgUser),
                'course' => $enrollment->course?->title,
                'href' => '/org/users/'.($enrollment->org_user_id),
            ])->all(),
        ];
    }

    /**
     * @param  Collection<int, array{assignment: TrainingAssignment, status: string, at: Carbon}>  $rows
     * @return list<array<string, mixed>>
     */
    private function rollup(Collection $rows, string $attribute): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $label = (string) ($row['assignment']->getAttribute($attribute) ?: 'Unassigned');
            $grouped[$label] ??= ['label' => $label, 'assigned' => 0, 'passed' => 0, 'failed' => 0, 'incomplete' => 0, 'no_action' => 0];
            $grouped[$label]['assigned']++;
            if (isset($grouped[$label][$row['status']])) {
                $grouped[$label][$row['status']]++;
            }
        }
        $list = array_values($grouped);
        usort($list, fn (array $left, array $right): int => $right['assigned'] <=> $left['assigned']);

        return array_slice($list, 0, self::ROW_CAP);
    }

    /**
     * @param  list<int>  $campaignIds
     * @param  array<string, mixed>  $filters
     * @return array<int, array{recipients: int, opened: int, completed: int}>
     */
    private function funnel(array $campaignIds, array $filters): array
    {
        if ($campaignIds === []) {
            return [];
        }
        $query = CampaignRecipient::query()->whereIn('campaign_id', $campaignIds);
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('orgUser', fn (Builder $orgUser) => $orgUser->where('department_id', $departmentId));
        }
        if (($filters['from'] ?? null) instanceof Carbon) {
            $query->where('sent_at', '>=', $filters['from']);
        }
        if (($filters['to'] ?? null) instanceof Carbon) {
            $query->where('sent_at', '<=', $filters['to']);
        }

        return $query
            ->selectRaw('campaign_id')
            ->selectRaw('count(*) as recipients')
            ->selectRaw("sum(case when opened_at is not null or status in ('opened', 'completed') then 1 else 0 end) as opened")
            ->selectRaw("sum(case when status = 'completed' then 1 else 0 end) as completed")
            ->groupBy('campaign_id')
            ->get()
            ->mapWithKeys(fn ($row): array => [
                (int) $row->campaign_id => [
                    'recipients' => (int) $row->getAttribute('recipients'),
                    'opened' => (int) $row->getAttribute('opened'),
                    'completed' => (int) $row->getAttribute('completed'),
                ],
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ChecklistInstance>
     */
    private function checklistQuery(array $filters): Builder
    {
        $query = ChecklistInstance::query();
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('orgUser', fn (Builder $orgUser) => $orgUser->where('department_id', $departmentId));
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('orgUser.groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }

        return $query;
    }

    /**
     * @param  Collection<int, ChecklistInstance>  $open
     * @return list<array<string, mixed>>
     */
    private function emptyQuestions(Collection $open): array
    {
        $sample = $open->take(self::ROW_CAP);
        $answers = ChecklistAnswer::query()
            ->whereIn('instance_id', $sample->pluck('id')->all() ?: [0])
            ->get()
            ->groupBy('instance_id');
        $counts = [];
        foreach ($sample as $instance) {
            $items = is_array($instance->schema_snapshot['items'] ?? null) ? $instance->schema_snapshot['items'] : [];
            $byKey = [];
            foreach ($answers->get($instance->id, collect()) as $answer) {
                $byKey[$answer->item_key] = $answer->decodedValue();
            }
            foreach ($items as $item) {
                if (! is_array($item) || ($item['type'] ?? '') === 'section' || ! ($item['required'] ?? false)) {
                    continue;
                }
                $key = (string) ($item['key'] ?? '');
                if ($key === '' || ! $this->isEmptyAnswer($byKey[$key] ?? null)) {
                    continue;
                }
                $label = (string) ($item['label'] ?? $key);
                $counts[$key] ??= ['key' => $key, 'label' => $label, 'empty_count' => 0];
                $counts[$key]['empty_count']++;
            }
        }
        $rows = array_values($counts);
        usort($rows, fn (array $left, array $right): int => $right['empty_count'] <=> $left['empty_count']);

        return array_slice($rows, 0, 30);
    }

    private function isEmptyAnswer(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<SdTicket>
     */
    private function ticketQuery(array $filters): Builder
    {
        $query = SdTicket::query()->active();
        if (! empty($filters['desk_id'])) {
            $query->where('desk_id', (int) $filters['desk_id']);
        }
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('requesterOrgUser', fn (Builder $orgUser) => $orgUser->where('department_id', $departmentId));
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('requesterOrgUser.groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }

        return $query;
    }

    /**
     * @param  Collection<int, SdTicket>  $tickets
     * @return array{median: float|null, p90: float|null, count: int}
     */
    private function durations(Collection $tickets, string $endColumn): array
    {
        $values = [];
        foreach ($tickets as $ticket) {
            $end = $ticket->getAttribute($endColumn);
            if (! $ticket->created_at instanceof Carbon || ! $end instanceof Carbon) {
                continue;
            }
            $values[] = max(0, ($end->getTimestamp() - $ticket->created_at->getTimestamp()) / 60);
        }

        return [
            'median' => $this->percentile($values, 50),
            'p90' => $this->percentile($values, 90),
            'count' => count($values),
        ];
    }

    /**
     * @param  list<float>  $values
     */
    private function percentile(array $values, float $percentile): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $rank = ($percentile / 100) * (count($values) - 1);
        $low = (int) floor($rank);
        $high = (int) ceil($rank);
        if ($low === $high) {
            return round($values[$low], 1);
        }

        return round($values[$low] + ($values[$high] - $values[$low]) * ($rank - $low), 1);
    }

    /**
     * @param  Collection<int, SdTicket>  $tickets
     * @return list<array<string, mixed>>
     */
    private function percentileGroups(Collection $tickets, string $relation): array
    {
        $groups = [];
        foreach ($tickets as $ticket) {
            $name = (string) ($ticket->getRelation($relation)->name ?? 'Unassigned');
            $groups[$name] ??= collect();
            $groups[$name]->push($ticket);
        }
        $rows = [];
        foreach ($groups as $name => $group) {
            $rows[] = [
                'label' => $name,
                'resolve_minutes' => $this->durations($group, 'resolved_at'),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, int|string>
     */
    private function emptyPerformance(string $department): array
    {
        return [
            'department' => $department,
            'active_org_users' => 0,
            'high_risk' => 0,
            'training_assigned' => 0,
            'training_passed' => 0,
            'training_failed' => 0,
            'training_incomplete' => 0,
            'training_no_action' => 0,
            'phishing_sent' => 0,
            'phishing_clicked' => 0,
            'phishing_submitted' => 0,
            'phishing_reported' => 0,
            'checklists_open' => 0,
            'checklists_completed' => 0,
            'tickets_open' => 0,
            'tickets_sla_breached' => 0,
        ];
    }

    private function departmentLabel(?OrgUser $person): string
    {
        if ($person === null) {
            return 'Unassigned';
        }
        $label = trim((string) ($person->department ?? ''));

        return $label !== '' ? $label : 'Unassigned';
    }

    /**
     * @param  array<string, array<string, mixed>>  $departments
     * @param  array<string, mixed>  $filters
     * @param  array{start: Carbon, end: Carbon, previous_start: Carbon, previous_end: Carbon, timezone: string, assumed: bool}  $period
     */
    private function addPhishing(array &$departments, array $filters, array $period): void
    {
        $query = CampaignRecipient::query()->with('orgUser');
        if (! empty($filters['department_id']) || ! empty($filters['group_id'])) {
            $query->whereHas('orgUser', function (Builder $orgUser) use ($filters): void {
                if (! empty($filters['department_id'])) {
                    $orgUser->where('department_id', (int) $filters['department_id']);
                }
                if (! empty($filters['group_id'])) {
                    $groupId = (int) $filters['group_id'];
                    $orgUser->whereHas('groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
                }
            });
        }
        $start = $period['start']->copy()->utc();
        $end = $period['end']->copy()->utc();
        foreach ($query->where(function (Builder $inner) use ($start, $end): void {
            $inner->whereBetween('sent_at', [$start, $end])
                ->orWhereBetween('clicked_at', [$start, $end])
                ->orWhereBetween('submitted_at', [$start, $end])
                ->orWhereBetween('reported_at', [$start, $end]);
        })->get(['org_user_id', 'sent_at', 'clicked_at', 'submitted_at', 'reported_at']) as $recipient) {
            $label = $this->departmentLabel($recipient->orgUser);
            $departments[$label] ??= $this->emptyPerformance($label);
            if ($recipient->sent_at instanceof Carbon && $recipient->sent_at->between($start, $end)) {
                $departments[$label]['phishing_sent']++;
            }
            if ($recipient->clicked_at instanceof Carbon && $recipient->clicked_at->between($start, $end)) {
                $departments[$label]['phishing_clicked']++;
            }
            if ($recipient->submitted_at instanceof Carbon && $recipient->submitted_at->between($start, $end)) {
                $departments[$label]['phishing_submitted']++;
            }
            if ($recipient->reported_at instanceof Carbon && $recipient->reported_at->between($start, $end)) {
                $departments[$label]['phishing_reported']++;
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $departments
     * @param  array<string, mixed>  $filters
     * @param  array{start: Carbon, end: Carbon, previous_start: Carbon, previous_end: Carbon, timezone: string, assumed: bool}  $period
     */
    private function addChecklistPerformance(array &$departments, array $filters, array $period): void
    {
        $open = $this->checklistQuery($filters)
            ->whereIn('status', [ChecklistInstance::STATUS_NOT_STARTED, ChecklistInstance::STATUS_IN_PROGRESS])
            ->with('orgUser')
            ->get();
        foreach ($open as $instance) {
            $label = $this->departmentLabel($instance->orgUser);
            $departments[$label] ??= $this->emptyPerformance($label);
            $departments[$label]['checklists_open']++;
        }
        $completed = $this->checklistQuery($filters)
            ->where('status', ChecklistInstance::STATUS_COMPLETED)
            ->where('completed_at', '>=', $period['start']->copy()->utc())
            ->where('completed_at', '<=', $period['end']->copy()->utc())
            ->with('orgUser')
            ->get();
        foreach ($completed as $instance) {
            $label = $this->departmentLabel($instance->orgUser);
            $departments[$label] ??= $this->emptyPerformance($label);
            $departments[$label]['checklists_completed']++;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $departments
     * @param  array<string, mixed>  $filters
     */
    private function addTicketPerformance(array &$departments, array $filters): void
    {
        $open = $this->ticketQuery($filters)->whereNull('resolved_at')->with('requesterOrgUser')->get();
        foreach ($open as $ticket) {
            $label = $this->departmentLabel($ticket->requesterOrgUser);
            $departments[$label] ??= $this->emptyPerformance($label);
            $departments[$label]['tickets_open']++;
            if ($ticket->sla_response_breached || $ticket->sla_resolve_breached) {
                $departments[$label]['tickets_sla_breached']++;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{start: Carbon, end: Carbon, previous_start: Carbon, previous_end: Carbon, timezone: string, assumed: bool}  $period
     * @return list<array<string, mixed>>
     */
    private function phishingWithoutRemedial(array $filters, array $period): array
    {
        $start = $period['start']->copy()->utc();
        $end = $period['end']->copy()->utc();
        $query = CampaignRecipient::query()->with('orgUser.manager')
            ->where(function (Builder $inner) use ($start, $end): void {
                $inner->whereBetween('clicked_at', [$start, $end])
                    ->orWhereBetween('submitted_at', [$start, $end]);
            });
        if (! empty($filters['department_id']) || ! empty($filters['group_id'])) {
            $query->whereHas('orgUser', function (Builder $orgUser) use ($filters): void {
                if (! empty($filters['department_id'])) {
                    $orgUser->where('department_id', (int) $filters['department_id']);
                }
                if (! empty($filters['group_id'])) {
                    $groupId = (int) $filters['group_id'];
                    $orgUser->whereHas('groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
                }
            });
        }
        $recipients = $query->limit(self::ROW_CAP)->get();
        $userIds = $recipients->pluck('org_user_id')->filter()->all();
        $remedial = $userIds === [] ? collect() : TrainingAssignment::query()
            ->whereIn('org_user_id', $userIds)
            ->where('is_remedial', true)
            ->whereNotNull('sent_at')
            ->get(['org_user_id', 'sent_at'])
            ->groupBy('org_user_id');

        $rows = [];
        foreach ($recipients as $recipient) {
            $eventAt = $recipient->submitted_at ?? $recipient->clicked_at;
            if (! $eventAt instanceof Carbon) {
                continue;
            }
            $covered = ($remedial->get($recipient->org_user_id) ?? collect())->contains(
                fn (TrainingAssignment $assignment): bool => $assignment->sent_at !== null && $assignment->sent_at->gte($eventAt),
            );
            if ($covered) {
                continue;
            }
            $person = $recipient->orgUser;
            $rows[] = $this->exception(
                'phishing_without_remedial',
                $this->personName($person),
                $person?->email,
                $this->personName($person?->manager),
                $person?->department,
                $recipient->submitted_at !== null ? 'submitted' : 'clicked',
                '',
                $eventAt->toIso8601String(),
                $person ? '/org/users/'.$person->id : null,
                $person?->id,
            );
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function exception(
        string $kind,
        ?string $person,
        ?string $email,
        ?string $manager,
        ?string $department,
        ?string $subject,
        ?string $detail,
        ?string $at,
        ?string $href,
        ?int $orgUserId,
    ): array {
        return [
            'kind' => $kind,
            'person' => $person ?? '',
            'email' => $email ?? '',
            'manager' => $manager ?? '',
            'department' => $department ?? '',
            'subject' => $subject ?? '',
            'detail' => $detail ?? '',
            'at' => $at,
            'href' => $href,
            'org_user_id' => $orgUserId,
        ];
    }

    private function isHighPriority(?string $name): bool
    {
        if ($name === null || $name === '') {
            return false;
        }

        return preg_match('/high|critical|urgent|p1/i', $name) === 1;
    }
}
