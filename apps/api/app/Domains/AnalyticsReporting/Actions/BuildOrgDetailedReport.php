<?php

namespace App\Domains\AnalyticsReporting\Actions;

use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Models\CampaignRecipient;
use App\Domains\Checklists\Models\ChecklistInstance;
use App\Domains\Checklists\Models\ChecklistTemplate;
use App\Domains\Ticketing\Actions\TicketingReports;
use App\Domains\Ticketing\Models\SdTicket;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\UsersGroups\Models\Group;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\TenantMembership;
use App\Models\User;
use App\Support\OrgTimezone;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BuildOrgDetailedReport
{
    public const SECTIONS = [
        'company',
        'users',
        'org_users',
        'campaigns',
        'recipients',
        'training',
        'checklists',
        'ticketing',
        'exceptions',
    ];

    /** Maximum rows written to a section CSV. Larger sets are cut and flagged via X-Report-Truncated. */
    public const CSV_ROW_CAP = 5000;

    public function __construct(
        private readonly BuildCampaignReport $campaignReport,
        private readonly TicketingReports $ticketingReports,
        private readonly BuildOrgOperationalInsights $insights,
    ) {}

    /** @var array<int, list<int>> */
    private array $groupMemberCache = [];

    /** @var array<int, string|null> */
    private array $userNameCache = [];

    /**
     * @param  array{department_id?: int|null, group_id?: int|null, from?: Carbon|null, to?: Carbon|null}  $filters
     * @return array<string, mixed>
     */
    public function overview(array $filters = []): array
    {
        $departmentId = isset($filters['department_id']) ? (int) $filters['department_id'] : null;
        if ($departmentId === 0) {
            $departmentId = null;
        }
        $groupId = isset($filters['group_id']) ? (int) $filters['group_id'] : null;
        if ($groupId === 0) {
            $groupId = null;
        }
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $from = $from instanceof Carbon ? $from : null;
        $to = $to instanceof Carbon ? $to : null;
        $insightFilters = [
            'department_id' => $departmentId,
            'group_id' => $groupId,
            'from' => $from,
            'to' => $to,
        ];

        $campaign = $this->campaignReport->handle(null, $departmentId, $from, $to);
        $ticketing = $this->ticketingReports->summary(null, $from, $to, $departmentId, $groupId);
        $training = $this->trainingBlock($departmentId, $from, $to, $groupId);
        $checklists = $this->checklistsBlock($departmentId, $from, $to, $groupId);

        $orgUsersQuery = OrgUser::query();
        if ($departmentId) {
            $orgUsersQuery->where('department_id', $departmentId);
        }

        return [
            'campaign' => $campaign,
            'blocks' => [
                'training' => $training,
                'checklists' => $checklists,
                'ticketing' => [
                    'open' => $ticketing['total_open'],
                    'resolved' => $ticketing['total_resolved'],
                    'sla_response_breached' => $ticketing['sla_response_breached'],
                    'sla_resolve_breached' => $ticketing['sla_resolve_breached'],
                    'segments' => [
                        'open' => $ticketing['total_open'],
                        'resolved' => $ticketing['total_resolved'],
                    ],
                ],
                'campaigns_people' => [
                    'campaigns_running' => $campaign['campaigns_running'],
                    'opened_pct' => $campaign['opened_pct'],
                    'completed_pct' => $campaign['completed_pct'],
                    'no_action_pct' => $campaign['no_action_pct'],
                    'active_org_users' => $campaign['active_org_users'],
                    'segments' => [
                        'completed' => $campaign['completed'],
                        'opened' => max(0, $campaign['opened'] - $campaign['completed']),
                        'no_action' => $campaign['no_action'],
                    ],
                ],
            ],
            'counts' => [
                'users' => $this->applyUserDepartmentFilter(
                    User::query()->inTenant((string) tenant('id')),
                    $departmentId,
                )->count(),
                'org_users' => $orgUsersQuery->count(),
                'groups' => Group::query()->count(),
                'campaigns' => $campaign['campaigns'],
                'enrollments' => $training['total'],
                'checklist_templates' => ChecklistTemplate::query()->count(),
                'checklist_instances' => $checklists['total'],
                'tickets_open' => $ticketing['total_open'],
                'tickets_resolved' => $ticketing['total_resolved'],
            ],
            'company' => $this->companyPayload($departmentId, $from, $to, $groupId),
            'training_by_status' => $training['by_status'],
            'checklists_by_status' => $checklists['by_status'],
            'ticketing' => $ticketing,
            'exceptions' => $this->insights->exceptions($insightFilters),
            'filters' => $this->insights->filterOptions(),
        ];
    }

    /**
     * @return array{
     *   assigned: int,
     *   in_progress: int,
     *   completed: int,
     *   total: int,
     *   completion_rate: float,
     *   by_status: array<string, int>,
     *   segments: array<string, int>
     * }
     */
    private function trainingBlock(?int $departmentId, ?Carbon $from, ?Carbon $to, ?int $groupId = null): array
    {
        $query = Enrollment::query();
        if ($departmentId) {
            $query->whereHas('orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        if ($groupId) {
            $query->whereHas('orgUser.groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }
        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        $byStatus = (clone $query)
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status')
            ->map(fn ($c) => (int) $c)
            ->all();

        $assigned = (int) ($byStatus['assigned'] ?? 0);
        $inProgress = (int) ($byStatus['in_progress'] ?? 0);
        $completed = (int) ($byStatus['completed'] ?? 0);
        $total = array_sum($byStatus);

        return [
            'assigned' => $assigned,
            'in_progress' => $inProgress,
            'completed' => $completed,
            'total' => $total,
            'completion_rate' => $total > 0 ? round(($completed / $total) * 100, 1) : 0.0,
            'by_status' => $byStatus,
            'segments' => [
                'assigned' => $assigned,
                'in_progress' => $inProgress,
                'completed' => $completed,
            ],
        ];
    }

    /**
     * @return array{
     *   open: int,
     *   completed: int,
     *   total: int,
     *   completion_rate: float,
     *   by_status: array<string, int>,
     *   segments: array<string, int>
     * }
     */
    private function checklistsBlock(?int $departmentId, ?Carbon $from, ?Carbon $to, ?int $groupId = null): array
    {
        $query = ChecklistInstance::query();
        if ($departmentId) {
            $query->whereHas('orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        if ($groupId) {
            $query->whereHas('orgUser.groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }
        if ($from) {
            $query->where('created_at', '>=', $from);
        }
        if ($to) {
            $query->where('created_at', '<=', $to);
        }

        $byStatus = (clone $query)
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status')
            ->map(fn ($c) => (int) $c)
            ->all();

        $open = (int) ($byStatus[ChecklistInstance::STATUS_NOT_STARTED] ?? 0)
            + (int) ($byStatus[ChecklistInstance::STATUS_IN_PROGRESS] ?? 0);
        $completed = (int) ($byStatus[ChecklistInstance::STATUS_COMPLETED] ?? 0);
        $total = array_sum($byStatus);
        $eligible = $open + $completed;

        return [
            'open' => $open,
            'completed' => $completed,
            'cancelled' => (int) ($byStatus[ChecklistInstance::STATUS_CANCELLED] ?? 0),
            'total' => $total,
            'completion_rate' => $eligible > 0 ? round(($completed / $eligible) * 100, 1) : 0.0,
            'by_status' => $byStatus,
            'segments' => $byStatus,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function section(string $section, array $filters = [], int $page = 1, int $perPage = 5): array
    {
        $section = strtolower($section);
        if (! in_array($section, self::SECTIONS, true)) {
            throw new InvalidArgumentException("Unknown report section [{$section}].");
        }

        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        return match ($section) {
            'company' => [
                'section' => 'company',
                'data' => $this->companyPayload(
                    isset($filters['department_id']) ? (int) $filters['department_id'] : null,
                    ($filters['from'] ?? null) instanceof Carbon ? $filters['from'] : null,
                    ($filters['to'] ?? null) instanceof Carbon ? $filters['to'] : null,
                    isset($filters['group_id']) ? (int) $filters['group_id'] : null,
                ),
            ],
            'users' => [
                ...$this->paginateSection('users', $this->usersQuery($filters), $page, $perPage, fn (User $user) => $this->mapUser($user)),
                'summary' => $this->insights->privilegedWithoutMfa($filters),
            ],
            'org_users' => [
                ...$this->paginateSection('org_users', $this->orgUsersQuery($filters), $page, $perPage, fn (OrgUser $orgUser) => $this->mapOrgUser($orgUser)),
                'summary' => [
                    'risk' => $this->insights->risk($filters),
                    'people' => $this->insights->people($filters),
                ],
            ],
            'campaigns' => [
                ...$this->campaignsSection($filters, $page, $perPage),
                'summary' => $this->insights->campaignQueues($filters),
            ],
            'recipients' => $this->paginateSection('recipients', $this->recipientsQuery($filters), $page, $perPage, fn (CampaignRecipient $row) => $this->mapRecipient($row)),
            'training' => [
                ...$this->paginateSection('training', $this->trainingQuery($filters), $page, $perPage, fn (Enrollment $row) => $this->mapEnrollment($row)),
                'summary' => $this->insights->training($filters),
            ],
            'checklists' => [
                'section' => 'checklists',
                'summary' => [
                    ...$this->checklistsSectionSummary($filters),
                    ...$this->insights->checklists($filters),
                ],
                ...$this->paginateSection('checklists', $this->checklistsQuery($filters), $page, $perPage, fn (ChecklistInstance $row) => $this->mapChecklistInstance($row)),
            ],
            'ticketing' => [
                'section' => 'ticketing',
                'summary' => [
                    ...$this->ticketingReports->summary(
                        isset($filters['desk_id']) ? (int) $filters['desk_id'] : null,
                        $filters['from'] ?? null,
                        $filters['to'] ?? null,
                        isset($filters['department_id']) ? (int) $filters['department_id'] : null,
                        isset($filters['group_id']) ? (int) $filters['group_id'] : null,
                    ),
                    ...$this->insights->ticketing($filters),
                ],
                ...$this->paginateSection('ticketing', $this->ticketingQuery($filters), $page, $perPage, fn (SdTicket $row) => $this->mapTicket($row)),
            ],
            'exceptions' => $this->exceptionsSection($filters),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function csv(string $section, array $filters = []): StreamedResponse
    {
        $section = strtolower($section);
        if (! in_array($section, self::SECTIONS, true)) {
            throw new InvalidArgumentException("Unknown report section [{$section}].");
        }

        $filename = 'org-report-'.$section.'-'.now(OrgTimezone::current())->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($section, $filters): void {
            $out = fopen('php://output', 'w');

            $this->writeCsvSection($section, $filters, $out);

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Whether the section holds more rows than one CSV can carry, so the export is cut at CSV_ROW_CAP.
     *
     * @param  array<string, mixed>  $filters
     */
    public function csvTruncated(string $section, array $filters = []): bool
    {
        $query = $this->csvQuery(strtolower($section), $filters);

        return $query !== null && $query->reorder()->count() > self::CSV_ROW_CAP;
    }

    /**
     * Section CSV as a string, used for scheduled report emails.
     *
     * @param  array<string, mixed>  $filters
     */
    public function csvContent(string $section, array $filters = []): string
    {
        $section = strtolower($section);
        if (! in_array($section, self::SECTIONS, true)) {
            throw new InvalidArgumentException("Unknown report section [{$section}].");
        }

        $out = fopen('php://temp', 'r+');
        $this->writeCsvSection($section, $filters, $out);
        rewind($out);
        $content = stream_get_contents($out);
        fclose($out);

        return is_string($content) ? $content : '';
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function csvQuery(string $section, array $filters): ?Builder
    {
        return match ($section) {
            'users' => $this->usersQuery($filters),
            'org_users' => $this->orgUsersQuery($filters),
            'campaigns' => $this->campaignsQuery($filters),
            'recipients' => $this->recipientsQuery($filters),
            'training' => $this->trainingQuery($filters),
            'checklists' => $this->checklistsQuery($filters),
            'ticketing' => $this->ticketingQuery($filters),
            default => null,
        };
    }

    /**
     * A user's department in this organization is the membership's department, falling back to the
     * user row's department. This is the same precedence OrgUserController uses.
     *
     * @template TUser of User
     *
     * @param  Builder<TUser>  $query
     * @return Builder<TUser>
     */
    private function applyUserDepartmentFilter(Builder $query, ?int $departmentId): Builder
    {
        if (! $departmentId) {
            return $query;
        }

        $tenantId = (string) tenant('id');

        return $query->where(function (Builder $scoped) use ($tenantId, $departmentId): void {
            $scoped->whereIn(
                'users.id',
                TenantMembership::query()
                    ->where('tenant_id', $tenantId)
                    ->where('department_id', $departmentId)
                    ->select('user_id'),
            )->orWhere(function (Builder $fallback) use ($tenantId, $departmentId): void {
                $fallback->where('users.department_id', $departmentId)
                    ->whereNotIn(
                        'users.id',
                        TenantMembership::query()
                            ->where('tenant_id', $tenantId)
                            ->whereNotNull('department_id')
                            ->select('user_id'),
                    );
            });
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  resource  $out
     */
    private function writeCsvSection(string $section, array $filters, $out, ?int $limit = self::CSV_ROW_CAP): void
    {
        match ($section) {
            'company' => $this->writeCompanyCsv(
                $out,
                isset($filters['department_id']) ? (int) $filters['department_id'] : null,
                ($filters['from'] ?? null) instanceof Carbon ? $filters['from'] : null,
                ($filters['to'] ?? null) instanceof Carbon ? $filters['to'] : null,
                isset($filters['group_id']) ? (int) $filters['group_id'] : null,
            ),
            'users' => $this->writeMappedCsv(
                $out,
                ['id', 'name', 'email', 'roles', 'mfa_enabled'],
                $this->limited($this->usersQuery($filters), $limit)->map(fn (User $u) => $this->mapUser($u)),
            ),
            'org_users' => $this->writeMappedCsv(
                $out,
                ['id', 'email', 'first_name', 'last_name', 'department', 'job_title', 'manager', 'hire_date', 'location', 'employment_type', 'preferred_language', 'joined_via', 'status', 'risk_score', 'risk_tier', 'risk_source', 'last_training_completed_at', 'notification_opt_out', 'has_login', 'groups'],
                $this->limited($this->orgUsersQuery($filters), $limit)->map(function (OrgUser $t) {
                    $mapped = $this->mapOrgUser($t);
                    $mapped['groups'] = implode('|', $mapped['groups']);

                    return $mapped;
                }),
            ),
            'campaigns' => $this->writeCampaignsCsv($out, $filters, $limit),
            'recipients' => $this->writeMappedCsv(
                $out,
                ['id', 'campaign_id', 'campaign_name', 'email', 'name', 'department', 'status', 'sent_at', 'opened_at', 'completed'],
                $this->limited($this->recipientsQuery($filters), $limit)->map(fn (CampaignRecipient $r) => $this->mapRecipient($r)),
            ),
            'training' => $this->writeMappedCsv(
                $out,
                ['id', 'email', 'name', 'department', 'course', 'status', 'progress', 'opened_at', 'completed_at', 'attested_at', 'attestation_pending', 'source'],
                $this->limited($this->trainingQuery($filters), $limit)->map(fn (Enrollment $e) => $this->mapEnrollment($e)),
            ),
            'checklists' => $this->writeMappedCsv(
                $out,
                ['id', 'title', 'template', 'category', 'email', 'name', 'status', 'progress_pct', 'age_days', 'assigned_by', 'started_at', 'completed_at'],
                $this->limited($this->checklistsQuery($filters), $limit)->map(fn (ChecklistInstance $i) => $this->mapChecklistInstance($i)),
            ),
            'ticketing' => $this->writeMappedCsv(
                $out,
                ['id', 'number', 'summary', 'desk', 'stage', 'priority', 'status', 'requester', 'requester_department', 'assignee', 'assignee_pool', 'sla_response_breached', 'sla_resolve_breached', 'response_lateness_hours', 'resolve_lateness_hours', 'age_days', 'created_at', 'resolved_at'],
                $this->limited($this->ticketingQuery($filters), $limit)->map(fn (SdTicket $t) => $this->mapTicket($t)),
            ),
            'exceptions' => $this->writeExceptionsCsv($out, $filters),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function companyPayload(?int $departmentId = null, ?Carbon $from = null, ?Carbon $to = null, ?int $groupId = null): array
    {
        $row = DB::table('organization_settings')->first();
        $meta = [];
        if ($row) {
            $meta = json_decode((string) ($row->meta ?? '{}'), true) ?: [];
        }

        $orgUsersBase = OrgUser::query();
        if ($departmentId) {
            $orgUsersBase->where('department_id', $departmentId);
        }

        $departmentRows = (clone $orgUsersBase)
            ->selectRaw("coalesce(nullif(trim(department), ''), 'Unassigned') as department_label, count(*) as org_users")
            ->groupBy('department_label')
            ->orderByDesc('org_users')
            ->get();
        $funnelsByDepartment = $this->recipientFunnelsByDepartment(
            $departmentRows->map(fn ($item) => (string) $item->getAttribute('department_label'))->all(),
        );

        $byDepartment = $departmentRows
            ->map(function ($item) use ($funnelsByDepartment) {
                $dept = (string) $item->getAttribute('department_label');
                $recipientStats = $funnelsByDepartment[$dept] ?? $this->emptyRecipientFunnel();

                return [
                    'department' => $dept,
                    'org_users' => (int) $item->getAttribute('org_users'),
                    'sent' => $recipientStats['sent'],
                    'opened' => $recipientStats['opened'],
                    'completed' => $recipientStats['completed'],
                    'no_action' => $recipientStats['no_action'],
                    'opened_pct' => $recipientStats['opened_pct'],
                    'completed_pct' => $recipientStats['completed_pct'],
                    'no_action_pct' => $recipientStats['no_action_pct'],
                ];
            })
            ->values()
            ->all();

        $byGroup = Group::query()
            ->withCount(['orgUsers' => function (Builder $orgUsers) use ($departmentId): void {
                if ($departmentId) {
                    $orgUsers->where('department_id', $departmentId);
                }
            }])
            ->orderBy('name')
            ->get()
            ->map(fn (Group $group) => [
                'id' => $group->id,
                'name' => $group->name,
                'org_users' => $group->org_users_count,
                'source' => $group->source,
            ])
            ->all();

        $tenantId = (string) tenant('id');
        $previousTeam = getPermissionsTeamId();
        setPermissionsTeamId($tenantId);
        try {
            $byRole = $this->applyUserDepartmentFilter(User::query()->inTenant($tenantId), $departmentId)
                ->with('roles')
                ->get()
                ->flatMap(fn (User $user) => $user->getRoleNames())
                ->countBy()
                ->map(fn ($count, $role) => ['role' => (string) $role, 'users' => (int) $count])
                ->values()
                ->all();
        } finally {
            setPermissionsTeamId($previousTeam);
        }

        return [
            'profile' => [
                'display_name' => $row->display_name ?? null,
                'primary_color' => $row->primary_color ?? null,
                'timezone' => $row->timezone ?? null,
                'logo_path' => $row->logo_path ?? null,
                'sending_domain' => $meta['sending_domain'] ?? null,
                'webhook_url' => $meta['webhook_url'] ?? null,
                'updated_at' => $row->updated_at ?? null,
            ],
            'by_department' => $byDepartment,
            'by_group' => $byGroup,
            'by_role' => $byRole,
            'performance' => $this->insights->departmentPerformance([
                'department_id' => $departmentId,
                'group_id' => $groupId,
                'from' => $from,
                'to' => $to,
            ]),
        ];
    }

    /**
     * @return array{
     *   sent: int,
     *   opened: int,
     *   completed: int,
     *   no_action: int,
     *   opened_pct: float,
     *   completed_pct: float,
     *   no_action_pct: float
     * }
     */
    private function emptyRecipientFunnel(): array
    {
        return [
            'sent' => 0,
            'opened' => 0,
            'completed' => 0,
            'no_action' => 0,
            'opened_pct' => 0.0,
            'completed_pct' => 0.0,
            'no_action_pct' => 0.0,
        ];
    }

    /**
     * @param  list<string>  $departmentLabels
     * @return array<string, array{
     *   sent: int,
     *   opened: int,
     *   completed: int,
     *   no_action: int,
     *   opened_pct: float,
     *   completed_pct: float,
     *   no_action_pct: float
     * }>
     */
    private function recipientFunnelsByDepartment(array $departmentLabels): array
    {
        $result = [];
        foreach ($departmentLabels as $label) {
            $result[$label] = $this->emptyRecipientFunnel();
        }

        if ($departmentLabels === []) {
            return $result;
        }

        $rows = CampaignRecipient::query()
            ->join('org_users', 'org_users.id', '=', 'campaign_recipients.org_user_id')
            ->select([
                'campaign_recipients.sent_at',
                'campaign_recipients.opened_at',
                'campaign_recipients.status',
                DB::raw("coalesce(nullif(trim(org_users.department), ''), 'Unassigned') as department_label"),
            ])
            ->get();

        $grouped = $rows->groupBy(fn ($row) => (string) $row->getAttribute('department_label'));
        foreach ($grouped as $label => $recipients) {
            $total = max(1, $recipients->count());
            $sent = $recipients->whereNotNull('sent_at')->count();
            $opened = $recipients->filter(
                fn ($r) => $r->opened_at !== null || $r->status === 'completed' || $r->status === 'opened'
            )->count();
            $completed = $recipients->where('status', 'completed')->count();
            $noAction = max(0, $recipients->count() - $opened);

            $result[(string) $label] = [
                'sent' => $sent,
                'opened' => $opened,
                'completed' => $completed,
                'no_action' => $noAction,
                'opened_pct' => round(($opened / $total) * 100, 1),
                'completed_pct' => round(($completed / $total) * 100, 1),
                'no_action_pct' => round(($noAction / $total) * 100, 1),
            ];
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<User>
     */
    private function usersQuery(array $filters): Builder
    {
        $query = User::query()
            ->inTenant((string) tenant('id'))
            ->with('roles')
            ->orderBy('name');

        $query = $this->applyUserDepartmentFilter($query, isset($filters['department_id']) ? (int) $filters['department_id'] : null);

        if (! empty($filters['q'])) {
            $q = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->where(function (Builder $inner) use ($q): void {
                $inner->where('name', 'like', $q)->orWhere('email', 'like', $q);
            });
        }
        if (! empty($filters['name'])) {
            $query->where('name', 'like', '%'.addcslashes((string) $filters['name'], '%_\\').'%');
        }
        if (! empty($filters['email'])) {
            $query->where('email', 'like', '%'.addcslashes((string) $filters['email'], '%_\\').'%');
        }
        if (! empty($filters['roles'])) {
            $role = '%'.addcslashes((string) $filters['roles'], '%_\\').'%';
            $query->whereHas('roles', fn (Builder $q) => $q->where('name', 'like', $role));
        }
        if (! empty($filters['mfa'])) {
            $mfa = strtolower(trim((string) $filters['mfa']));
            if (in_array($mfa, ['yes', '1', 'true'], true)) {
                $query->where('mfa_enabled', true);
            } elseif (in_array($mfa, ['no', '0', 'false'], true)) {
                $query->where(function (Builder $inner): void {
                    $inner->where('mfa_enabled', false)->orWhereNull('mfa_enabled');
                });
            }
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<OrgUser>
     */
    private function orgUsersQuery(array $filters): Builder
    {
        $query = OrgUser::query()->with(['groups', 'manager'])->latest('id');

        if (! empty($filters['q'])) {
            $q = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->where(function (Builder $inner) use ($q): void {
                $inner->where('email', 'like', $q)
                    ->orWhere('first_name', 'like', $q)
                    ->orWhere('last_name', 'like', $q);
            });
        }
        if (! empty($filters['email'])) {
            $query->where('email', 'like', '%'.addcslashes((string) $filters['email'], '%_\\').'%');
        }
        if (! empty($filters['name'])) {
            $name = '%'.addcslashes((string) $filters['name'], '%_\\').'%';
            $query->where(function (Builder $inner) use ($name): void {
                $inner->where('first_name', 'like', $name)->orWhere('last_name', 'like', $name);
            });
        }
        if (! empty($filters['department_id'])) {
            $query->where('department_id', (int) $filters['department_id']);
        }
        if (! empty($filters['department'])) {
            $query->where('department', 'like', '%'.addcslashes((string) $filters['department'], '%_\\').'%');
        }
        if (! empty($filters['groups'])) {
            $group = '%'.addcslashes((string) $filters['groups'], '%_\\').'%';
            $query->whereHas('groups', fn (Builder $q) => $q->where('name', 'like', $group));
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('groups', fn (Builder $q) => $q->where('groups.id', $groupId));
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['risk'])) {
            $query->where('risk_score', (int) $filters['risk']);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Campaign>
     */
    private function campaignsQuery(array $filters): Builder
    {
        $query = Campaign::query()->where('type', 'training')->with('courses')->latest('id');

        if (! empty($filters['q'])) {
            $q = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->where('name', 'like', $q);
        }
        if (! empty($filters['campaign']) || ! empty($filters['name'])) {
            $name = (string) ($filters['campaign'] ?? $filters['name']);
            $query->where('name', 'like', '%'.addcslashes($name, '%_\\').'%');
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['type'])) {
            $query->where('type', (string) $filters['type']);
        }
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('recipients.orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        if (! empty($filters['from']) && $filters['from'] instanceof Carbon) {
            $from = $filters['from'];
            $query->where(function (Builder $q) use ($from): void {
                $q->whereHas('recipients', fn (Builder $r) => $r->where('sent_at', '>=', $from))
                    ->orWhere(function (Builder $fallback) use ($from): void {
                        $fallback->whereDoesntHave('recipients', fn (Builder $r) => $r->whereNotNull('sent_at'))
                            ->where('starts_at', '>=', $from);
                    });
            });
        }
        if (! empty($filters['to']) && $filters['to'] instanceof Carbon) {
            $to = $filters['to'];
            $query->where(function (Builder $q) use ($to): void {
                $q->whereHas('recipients', fn (Builder $r) => $r->where('sent_at', '<=', $to))
                    ->orWhere(function (Builder $fallback) use ($to): void {
                        $fallback->whereDoesntHave('recipients', fn (Builder $r) => $r->whereNotNull('sent_at'))
                            ->where('starts_at', '<=', $to);
                    });
            });
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<CampaignRecipient>
     */
    private function recipientsQuery(array $filters): Builder
    {
        $query = CampaignRecipient::query()
            ->with(['orgUser', 'campaign'])
            ->latest('id');

        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', (int) $filters['campaign_id']);
        }
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        if (! empty($filters['from']) && $filters['from'] instanceof Carbon) {
            $query->where('sent_at', '>=', $filters['from']);
        }
        if (! empty($filters['to']) && $filters['to'] instanceof Carbon) {
            $query->where('sent_at', '<=', $filters['to']);
        }
        if (! empty($filters['q'])) {
            $q = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->whereHas('orgUser', function (Builder $inner) use ($q): void {
                $inner->where('email', 'like', $q)
                    ->orWhere('first_name', 'like', $q)
                    ->orWhere('last_name', 'like', $q);
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Enrollment>
     */
    private function trainingQuery(array $filters): Builder
    {
        $query = Enrollment::query()
            ->with(['course', 'orgUser'])
            ->latest('id');

        if (! empty($filters['course_id'])) {
            $query->where('course_id', (int) $filters['course_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        $dateColumn = ($filters['date_basis'] ?? 'created') === 'completed' ? 'completed_at' : 'created_at';
        if (! empty($filters['from']) && $filters['from'] instanceof Carbon) {
            $query->where($dateColumn, '>=', $filters['from']);
        }
        if (! empty($filters['to']) && $filters['to'] instanceof Carbon) {
            $query->where($dateColumn, '<=', $filters['to']);
        }
        if (! empty($filters['q'])) {
            $q = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->whereHas('orgUser', function (Builder $inner) use ($q): void {
                $inner->where('email', 'like', $q)
                    ->orWhere('first_name', 'like', $q)
                    ->orWhere('last_name', 'like', $q);
            });
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('orgUser.groups', fn (Builder $q) => $q->where('groups.id', $groupId));
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ChecklistInstance>
     */
    private function checklistsQuery(array $filters): Builder
    {
        $query = ChecklistInstance::query()
            ->with(['template', 'orgUser'])
            ->latest('id');

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['category'])) {
            $category = (string) $filters['category'];
            $query->whereHas('template', fn (Builder $q) => $q->where('category', $category));
        }
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        if (! empty($filters['from']) && $filters['from'] instanceof Carbon) {
            $query->where('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to']) && $filters['to'] instanceof Carbon) {
            $query->where('created_at', '<=', $filters['to']);
        }
        if (! empty($filters['q'])) {
            $q = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->where(function (Builder $inner) use ($q): void {
                $inner->where('title', 'like', $q)
                    ->orWhereHas('orgUser', function (Builder $t) use ($q): void {
                        $t->where('email', 'like', $q)
                            ->orWhere('first_name', 'like', $q)
                            ->orWhere('last_name', 'like', $q);
                    });
            });
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('orgUser.groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<SdTicket>
     */
    private function ticketingQuery(array $filters): Builder
    {
        $query = SdTicket::query()
            ->with(['desk', 'stage', 'priority', 'status', 'requesterOrgUser', 'assignee'])
            ->active()
            ->latest('id');

        if (! empty($filters['desk_id'])) {
            $query->where('desk_id', (int) $filters['desk_id']);
        }
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('requesterOrgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        if (! empty($filters['group_id'])) {
            $groupId = (int) $filters['group_id'];
            $query->whereHas('requesterOrgUser.groups', fn (Builder $groups) => $groups->where('groups.id', $groupId));
        }
        if (! empty($filters['from']) && $filters['from'] instanceof Carbon) {
            $query->where('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to']) && $filters['to'] instanceof Carbon) {
            $query->where('created_at', '<=', $filters['to']);
        }
        if (! empty($filters['q'])) {
            $q = '%'.addcslashes((string) $filters['q'], '%_\\').'%';
            $query->where(function (Builder $inner) use ($q): void {
                $inner->where('summary', 'like', $q)->orWhere('number', 'like', $q);
            });
        }
        if (! empty($filters['number'])) {
            $query->where('number', 'like', '%'.addcslashes((string) $filters['number'], '%_\\').'%');
        }
        if (! empty($filters['summary'])) {
            $query->where('summary', 'like', '%'.addcslashes((string) $filters['summary'], '%_\\').'%');
        }
        if (! empty($filters['desk'])) {
            $desk = '%'.addcslashes((string) $filters['desk'], '%_\\').'%';
            $query->whereHas('desk', fn (Builder $q) => $q->where('name', 'like', $desk));
        }
        if (! empty($filters['stage'])) {
            $stage = '%'.addcslashes((string) $filters['stage'], '%_\\').'%';
            $query->whereHas('stage', fn (Builder $q) => $q->where('name', 'like', $stage));
        }
        if (! empty($filters['priority'])) {
            $priority = '%'.addcslashes((string) $filters['priority'], '%_\\').'%';
            $query->whereHas('priority', fn (Builder $q) => $q->where('name', 'like', $priority));
        }
        if (! empty($filters['status'])) {
            $status = '%'.addcslashes((string) $filters['status'], '%_\\').'%';
            $query->whereHas('status', fn (Builder $q) => $q->where('name', 'like', $status));
        }
        if (! empty($filters['sla'])) {
            $sla = strtolower(trim((string) $filters['sla']));
            if (in_array($sla, ['breach', 'breached', 'yes'], true)) {
                $query->where(function (Builder $b): void {
                    $b->where('sla_response_breached', true)->orWhere('sla_resolve_breached', true);
                });
            } elseif (in_array($sla, ['ok', 'no'], true)) {
                $query->where('sla_response_breached', false)->where('sla_resolve_breached', false);
            }
        }

        return $query;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): array<string, mixed>  $mapper
     * @return array<string, mixed>
     */
    private function paginateSection(string $section, Builder $query, int $page, int $perPage, callable $mapper): array
    {
        /** @var LengthAwarePaginator<int, TModel> $paginator */
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return [
            'section' => $section,
            'data' => collect($paginator->items())->map($mapper)->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapUser(User $user): array
    {
        $tenantId = (string) tenant('id');
        $previousTeam = getPermissionsTeamId();
        setPermissionsTeamId($tenantId);
        try {
            if ($user->relationLoaded('roles')) {
                $roles = $user->roles->pluck('name')->values()->all();
            } else {
                $roles = $user->getRoleNames()->values()->all();
            }
        } finally {
            setPermissionsTeamId($previousTeam);
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $roles,
            'mfa_enabled' => (bool) $user->mfa_enabled,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapOrgUser(OrgUser $orgUser): array
    {
        return [
            'id' => $orgUser->id,
            'email' => $orgUser->email,
            'first_name' => $orgUser->first_name,
            'last_name' => $orgUser->last_name,
            'department' => $orgUser->department,
            'job_title' => $orgUser->job_title,
            'manager' => trim(($orgUser->manager?->first_name ?? '').' '.($orgUser->manager?->last_name ?? '')),
            'hire_date' => optional($orgUser->hire_date)?->toDateString(),
            'location' => $orgUser->location,
            'employment_type' => $orgUser->employment_type,
            'preferred_language' => $orgUser->preferred_language,
            'joined_via' => $orgUser->joined_via,
            'status' => $orgUser->status,
            'risk_score' => $orgUser->risk_score,
            'risk_tier' => $orgUser->risk_tier,
            'risk_source' => $orgUser->risk_source,
            'last_training_completed_at' => optional($orgUser->last_training_completed_at)?->toIso8601String(),
            'notification_opt_out' => (bool) $orgUser->notification_opt_out,
            'has_login' => $orgUser->user_id !== null,
            'groups' => $orgUser->groups->pluck('name')->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function campaignsSection(array $filters, int $page, int $perPage): array
    {
        $paginator = $this->campaignsQuery($filters)->paginate($perPage, ['*'], 'page', $page);
        $stats = $this->campaignFunnelByIds(collect($paginator->items())->pluck('id')->all(), $filters);

        return [
            'section' => 'campaigns',
            'data' => collect($paginator->items())
                ->map(fn (Campaign $campaign) => $this->mapCampaign($campaign, $stats[$campaign->id] ?? null))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  resource  $out
     */
    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function checklistsSectionSummary(array $filters): array
    {
        $departmentId = isset($filters['department_id']) ? (int) $filters['department_id'] : null;
        $from = ($filters['from'] ?? null) instanceof Carbon ? $filters['from'] : null;
        $to = ($filters['to'] ?? null) instanceof Carbon ? $filters['to'] : null;
        $block = $this->checklistsBlock($departmentId, $from, $to);

        return [
            'by_category' => ChecklistTemplate::query()
                ->selectRaw('category, count(*) as c')
                ->groupBy('category')
                ->pluck('c', 'category'),
            'by_status' => $block['by_status'],
            'templates' => ChecklistTemplate::query()->count(),
            'instances' => $block['total'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  resource  $out
     */
    private function writeCampaignsCsv($out, array $filters, ?int $limit = self::CSV_ROW_CAP): void
    {
        $query = $this->campaignsQuery($filters);
        if ($limit !== null) {
            $query->limit($limit);
        }
        $campaigns = $query->get();
        $stats = $this->campaignFunnelByIds($campaigns->pluck('id')->all(), $filters);
        $this->writeMappedCsv(
            $out,
            ['id', 'name', 'type', 'course', 'status', 'is_remedial', 'scheduled_at', 'starts_at', 'expires_at', 'ends_at', 'operational_status', 'audience_size', 'audience_gap', 'recipients', 'sent', 'opened', 'completed', 'no_action', 'opened_pct', 'completed_pct', 'no_action_pct'],
            $campaigns->map(fn (Campaign $c) => $this->mapCampaign($c, $stats[$c->id] ?? null)),
        );
    }

    /**
     * @param  list<int>  $campaignIds
     * @param  array<string, mixed>  $filters
     * @return array<int, array{recipients: int, sent: int, opened: int, completed: int, no_action: int}>
     */
    private function campaignFunnelByIds(array $campaignIds, array $filters = []): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $query = CampaignRecipient::query()->whereIn('campaign_id', $campaignIds);
        if (! empty($filters['department_id'])) {
            $departmentId = (int) $filters['department_id'];
            $query->whereHas('orgUser', fn (Builder $t) => $t->where('department_id', $departmentId));
        }
        if (! empty($filters['from']) && $filters['from'] instanceof Carbon) {
            $query->where('sent_at', '>=', $filters['from']);
        }
        if (! empty($filters['to']) && $filters['to'] instanceof Carbon) {
            $query->where('sent_at', '<=', $filters['to']);
        }

        return $query
            ->selectRaw('campaign_id')
            ->selectRaw('count(*) as recipients')
            ->selectRaw('sum(case when sent_at is not null then 1 else 0 end) as sent')
            ->selectRaw("sum(case when opened_at is not null or status in ('opened', 'completed') then 1 else 0 end) as opened")
            ->selectRaw("sum(case when status = 'completed' then 1 else 0 end) as completed")
            ->groupBy('campaign_id')
            ->get()
            ->mapWithKeys(function ($row) {
                $attrs = $row->getAttributes();
                $recipients = (int) ($attrs['recipients'] ?? 0);
                $opened = (int) ($attrs['opened'] ?? 0);
                $completed = (int) ($attrs['completed'] ?? 0);

                return [
                    (int) $row->campaign_id => [
                        'recipients' => $recipients,
                        'sent' => (int) ($attrs['sent'] ?? 0),
                        'opened' => $opened,
                        'completed' => $completed,
                        'no_action' => max(0, $recipients - $opened),
                    ],
                ];
            })
            ->all();
    }

    /**
     * @param  array{recipients: int, sent: int, opened: int, completed: int, no_action: int}|null  $stats
     * @return array<string, mixed>
     */
    private function mapCampaign(Campaign $campaign, ?array $stats = null): array
    {
        $stats ??= [
            'recipients' => 0,
            'sent' => 0,
            'opened' => 0,
            'completed' => 0,
            'no_action' => 0,
        ];
        $total = max(1, $stats['recipients']);
        $opened = $stats['opened'];
        $completed = $stats['completed'];
        $noAction = $stats['no_action'];

        $audience = $this->audienceSize($campaign);

        return [
            'id' => $campaign->id,
            'name' => $campaign->name,
            'type' => $campaign->type,
            'status' => $campaign->status,
            'course' => $campaign->courses->isEmpty() ? null : $campaign->courses->pluck('title')->implode(', '),
            'recipients' => $stats['recipients'],
            'sent' => $stats['sent'],
            'opened' => $opened,
            'completed' => $completed,
            'no_action' => $noAction,
            'opened_pct' => round(($opened / $total) * 100, 1),
            'completed_pct' => round(($completed / $total) * 100, 1),
            'no_action_pct' => round(($noAction / $total) * 100, 1),
            'is_remedial' => (bool) $campaign->is_remedial,
            'scheduled_at' => optional($campaign->scheduled_at)?->toIso8601String(),
            'starts_at' => optional($campaign->starts_at)?->toIso8601String(),
            'expires_at' => optional($campaign->expires_at)?->toIso8601String(),
            'ends_at' => optional($campaign->ends_at)?->toIso8601String(),
            'audience_size' => $audience,
            'audience_gap' => $audience === null ? null : $audience - $stats['recipients'],
            'operational_status' => $this->campaignOperationalStatus($campaign),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRecipient(CampaignRecipient $row): array
    {
        $orgUser = $row->orgUser;

        return [
            'id' => $row->id,
            'campaign_id' => $row->campaign_id,
            'campaign_name' => $row->campaign?->name,
            'email' => $orgUser?->email,
            'name' => trim(($orgUser?->first_name ?? '').' '.($orgUser?->last_name ?? '')),
            'department' => $orgUser?->department,
            'status' => $row->status,
            'sent_at' => optional($row->sent_at)?->toIso8601String(),
            'opened_at' => optional($row->opened_at)?->toIso8601String(),
            'completed' => $row->status === 'completed',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapEnrollment(Enrollment $row): array
    {
        $orgUser = $row->orgUser;

        return [
            'id' => $row->id,
            'email' => $orgUser?->email,
            'name' => trim(($orgUser?->first_name ?? '').' '.($orgUser?->last_name ?? '')),
            'department' => $orgUser?->department,
            'course' => $row->course?->title,
            'course_id' => $row->course_id,
            'status' => $row->status,
            'progress' => $row->progress,
            'opened_at' => optional($row->opened_at)?->toIso8601String(),
            'completed_at' => optional($row->completed_at)?->toIso8601String(),
            'attested_at' => optional($row->attested_at)?->toIso8601String(),
            'attestation_pending' => (bool) $row->attestation_pending,
            'source' => $row->source,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapChecklistInstance(ChecklistInstance $row): array
    {
        $orgUser = $row->orgUser;

        return [
            'id' => $row->id,
            'title' => $row->title,
            'template' => $row->template?->name,
            'category' => $row->template?->category,
            'email' => $orgUser?->email,
            'name' => trim(($orgUser->first_name ?? '').' '.($orgUser->last_name ?? '')),
            'status' => $row->status,
            'progress_pct' => $row->progress_pct,
            'age_days' => $this->checklistAgeDays($row),
            'assigned_by' => $this->userName($row->assigned_by),
            'started_at' => optional($row->started_at)?->toIso8601String(),
            'completed_at' => optional($row->completed_at)?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapTicket(SdTicket $row): array
    {
        return [
            'id' => $row->id,
            'number' => $row->number,
            'summary' => $row->summary,
            'desk' => $row->desk?->name,
            'stage' => $row->stage?->name,
            'priority' => $row->priority?->name,
            'status' => $row->status?->name,
            'requester' => trim(($row->requesterOrgUser->first_name ?? '').' '.($row->requesterOrgUser->last_name ?? '')),
            'requester_department' => $row->requesterOrgUser?->department,
            'assignee' => $row->assignee?->name,
            'assignee_pool' => $row->assignee_pool,
            'sla_response_breached' => (bool) $row->sla_response_breached,
            'sla_resolve_breached' => (bool) $row->sla_resolve_breached,
            'response_lateness_hours' => $this->latenessHours($row->sla_response_due_at, $row->first_responded_at, (bool) $row->sla_response_breached),
            'resolve_lateness_hours' => $this->latenessHours($row->sla_resolve_due_at, $row->resolved_at, (bool) $row->sla_resolve_breached),
            'age_days' => $row->created_at === null ? null : (int) $row->created_at->diffInDays(now()),
            'created_at' => optional($row->created_at)?->toIso8601String(),
            'resolved_at' => optional($row->resolved_at)?->toIso8601String(),
        ];
    }

    /**
     * @param  resource  $out
     * @param  list<string>  $headers
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function writeMappedCsv($out, array $headers, Collection $rows): void
    {
        fputcsv($out, $headers);
        foreach ($rows as $row) {
            $line = [];
            foreach ($headers as $header) {
                $value = $row[$header] ?? '';
                if (is_bool($value)) {
                    $value = $value ? '1' : '0';
                } elseif (is_array($value)) {
                    $value = implode('|', $value);
                }
                $line[] = $value;
            }
            fputcsv($out, $line);
        }
    }

    /**
     * @param  resource  $out
     */
    private function writeCompanyCsv($out, ?int $departmentId = null, ?Carbon $from = null, ?Carbon $to = null, ?int $groupId = null): void
    {
        $company = $this->companyPayload($departmentId, $from, $to, $groupId);

        fputcsv($out, ['section', 'key', 'value']);
        foreach ($company['profile'] as $key => $value) {
            fputcsv($out, ['profile', $key, is_scalar($value) || $value === null ? (string) ($value ?? '') : json_encode($value)]);
        }

        fputcsv($out, []);
        fputcsv($out, ['department', 'org_users', 'sent', 'opened', 'completed', 'no_action', 'opened_pct', 'completed_pct', 'no_action_pct']);
        foreach ($company['by_department'] as $row) {
            fputcsv($out, [
                $row['department'],
                $row['org_users'],
                $row['sent'],
                $row['opened'],
                $row['completed'],
                $row['no_action'],
                $row['opened_pct'],
                $row['completed_pct'],
                $row['no_action_pct'],
            ]);
        }

        fputcsv($out, []);
        fputcsv($out, ['group_id', 'group_name', 'org_users', 'source']);
        foreach ($company['by_group'] as $row) {
            fputcsv($out, [$row['id'], $row['name'], $row['org_users'], $row['source']]);
        }

        fputcsv($out, []);
        fputcsv($out, ['role', 'users']);
        foreach ($company['by_role'] as $row) {
            fputcsv($out, [$row['role'], $row['users']]);
        }

        fputcsv($out, []);
        fputcsv($out, ['department', 'active_org_users', 'high_risk', 'training_assigned', 'training_passed', 'training_failed', 'training_incomplete', 'training_no_action', 'phishing_sent', 'phishing_clicked', 'phishing_submitted', 'phishing_reported', 'checklists_open', 'checklists_completed', 'tickets_open', 'tickets_sla_breached']);
        foreach ($company['performance']['by_department'] as $row) {
            fputcsv($out, [
                $row['department'],
                $row['active_org_users'],
                $row['high_risk'],
                $row['training_assigned'],
                $row['training_passed'],
                $row['training_failed'],
                $row['training_incomplete'],
                $row['training_no_action'],
                $row['phishing_sent'],
                $row['phishing_clicked'],
                $row['phishing_submitted'],
                $row['phishing_reported'],
                $row['checklists_open'],
                $row['checklists_completed'],
                $row['tickets_open'],
                $row['tickets_sla_breached'],
            ]);
        }
    }

    /**
     * Writes one section with no row cap. Used by the queued full export.
     *
     * @param  array<string, mixed>  $filters
     */
    public function writeCsvFile(string $section, array $filters, string $absolutePath): void
    {
        $handle = fopen($absolutePath, 'w');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the report export file.');
        }

        try {
            $this->writeCsvSection($section, $filters, $handle, null);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function exceptionsSection(array $filters): array
    {
        $payload = $this->insights->exceptions($filters);

        return [
            'section' => 'exceptions',
            'summary' => [
                'period' => $payload['period'],
                'total' => $payload['total'],
            ],
            'data' => $payload['rows'],
            'meta' => [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => max(1, count($payload['rows'])),
                'total' => $payload['total'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  resource  $out
     */
    private function writeExceptionsCsv($out, array $filters): void
    {
        $rows = collect($this->insights->exceptions($filters)['rows']);
        $this->writeMappedCsv(
            $out,
            ['kind', 'person', 'email', 'manager', 'department', 'subject', 'detail', 'at'],
            $rows,
        );
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    private function limited(Builder $query, ?int $limit): Collection
    {
        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get();
    }

    private function audienceSize(Campaign $campaign): ?int
    {
        $audience = $campaign->launchAudience();
        if ($audience === null) {
            return null;
        }

        $ids = collect($audience['org_user_ids']);
        foreach ($audience['group_ids'] as $groupId) {
            if (! isset($this->groupMemberCache[$groupId])) {
                $group = Group::query()->find($groupId);
                $this->groupMemberCache[$groupId] = $group === null
                    ? []
                    : $group->orgUsers()->pluck('org_users.id')->map(fn ($id): int => (int) $id)->all();
            }
            $ids = $ids->merge($this->groupMemberCache[$groupId]);
        }

        return $ids->unique()->count();
    }

    private function campaignOperationalStatus(Campaign $campaign): string
    {
        $now = now(OrgTimezone::current());
        if (in_array($campaign->status, ['cancelled', 'archived'], true)) {
            return 'closed';
        }
        if ($campaign->isUpcomingAt($now)) {
            return 'upcoming';
        }
        if ($campaign->isExpiredAt($now)) {
            return 'expired';
        }

        return 'accessible';
    }

    private function userName(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        if (! array_key_exists($id, $this->userNameCache)) {
            $name = User::query()->whereKey($id)->value('name');
            $this->userNameCache[$id] = is_string($name) ? $name : null;
        }

        return $this->userNameCache[$id];
    }

    private function checklistAgeDays(ChecklistInstance $row): ?int
    {
        if (in_array($row->status, [ChecklistInstance::STATUS_COMPLETED, ChecklistInstance::STATUS_CANCELLED], true)) {
            return null;
        }
        $anchor = $row->status === ChecklistInstance::STATUS_IN_PROGRESS
            ? ($row->started_at ?? $row->created_at)
            : $row->created_at;

        return $anchor === null ? null : (int) $anchor->diffInDays(now());
    }

    private function latenessHours(?CarbonInterface $due, ?CarbonInterface $end, bool $breached): ?float
    {
        if (! $breached || $due === null) {
            return null;
        }
        $end ??= now();

        return round(max(0, ($end->getTimestamp() - $due->getTimestamp()) / 3600), 1);
    }
}
