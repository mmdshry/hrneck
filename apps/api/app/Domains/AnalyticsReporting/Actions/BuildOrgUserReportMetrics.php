<?php

namespace App\Domains\AnalyticsReporting\Actions;

use App\Domains\Campaigns\Models\TrainingAssignment;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Support\OrgTimezone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BuildOrgUserReportMetrics
{
    private const LIST_CAP = 500;

    public function __construct(
        private readonly ResolveBusinessReportPeriod $periods,
        private readonly ClassifyTrainingAssignmentOutcome $classifier,
    ) {}

    /**
     * @param  array{
     *   mode?: string,
     *   org_user_id?: int|null,
     *   group_id?: int|null,
     *   org_user_ids?: list<int>,
     *   include_training?: bool
     * }  $options
     * @return array<string, mixed>
     */
    public function handle(string $periodKey, ?string $timezone = null, array $options = []): array
    {
        $mode = $options['mode'] ?? 'single';
        if (! in_array($mode, ['single', 'list'], true)) {
            throw new InvalidArgumentException("Unsupported user report mode [{$mode}].");
        }

        $includeTraining = (bool) ($options['include_training'] ?? true);
        $period = $this->periods->parse($periodKey, $timezone ?? OrgTimezone::current());
        $organization = $this->organizationName();

        $orgUserId = isset($options['org_user_id']) ? (int) $options['org_user_id'] : null;
        $groupId = isset($options['group_id']) ? (int) $options['group_id'] : null;
        /** @var list<int> $orgUserIds */
        $orgUserIds = array_values(array_unique(array_map(
            static fn ($id): int => (int) $id,
            $options['org_user_ids'] ?? [],
        )));

        if ($mode === 'single') {
            if ($orgUserId === null || $orgUserId <= 0) {
                throw new InvalidArgumentException('A org_user_id is required for single org_user reports.');
            }
            $orgUserIds = [$orgUserId];
        }

        $assignments = $includeTraining
            ? $this->loadAssignments($period['start'], $period['end'], $orgUserIds, $groupId)
            : collect();

        $classified = $this->classifier->classify(
            $assignments,
            $period['start'],
            $period['end'],
            $period['timezone'],
        );
        $summary = $this->classifier->summarize($classified);

        $filters = [
            'mode' => $mode,
            'org_user_id' => $mode === 'single' ? $orgUserId : null,
            'group_id' => $groupId,
            'org_user_ids' => $mode === 'list' ? $orgUserIds : [],
        ];

        $base = [
            'title' => $mode === 'single' ? 'User Training Report' : 'User Training Roster',
            'mode' => $mode,
            'period_type' => $period['type'],
            'period_key' => $period['key'],
            'period_label' => $period['label'],
            'timezone' => $period['timezone'],
            'brand' => (string) config('brand.name'),
            'organization' => $organization,
            'generated_at' => now($period['timezone'])->format('m/d/Y H:i').' '.$period['timezone'],
            'filters' => $filters,
            'summary' => $summary,
            'status_order' => ClassifyTrainingAssignmentOutcome::STATUS_ORDER,
            'status_labels' => ClassifyTrainingAssignmentOutcome::STATUS_LABELS,
            'org_user' => null,
            'assignments' => [],
            'org_users' => [],
            'truncated' => false,
            'contents' => $mode === 'single'
                ? [
                    ['number' => '01', 'title' => 'org_user'],
                    ['number' => '02', 'title' => 'Summary'],
                    ['number' => '03', 'title' => 'Assignments'],
                ]
                : [
                    ['number' => '01', 'title' => 'Summary'],
                    ['number' => '02', 'title' => 'org_users'],
                ],
        ];

        if ($mode === 'single') {
            $orgUser = OrgUser::query()->findOrFail($orgUserId);
            $base['org_user'] = $this->orgUserProfile($orgUser, $classified);
            $base['assignments'] = $this->assignmentRows($classified);

            return $base;
        }

        $roster = $this->orgUserRows($classified);
        $truncated = count($roster) > self::LIST_CAP;
        $base['org_users'] = array_slice($roster, 0, self::LIST_CAP);
        $base['truncated'] = $truncated;

        return $base;
    }

    /**
     * @param  list<int>  $orgUserIds
     * @return Collection<int, TrainingAssignment>
     */
    private function loadAssignments(Carbon $from, Carbon $to, array $orgUserIds, ?int $groupId): Collection
    {
        $start = $from->copy()->utc();
        $end = $to->copy()->utc();

        $query = TrainingAssignment::query()
            ->with(['events' => function ($events) use ($start, $end): void {
                $events->whereBetween('occurred_at', [$start, $end]);
            }])
            ->whereHas('events', function ($events) use ($start, $end): void {
                $events->whereBetween('occurred_at', [$start, $end]);
            });

        if ($orgUserIds !== []) {
            $query->whereIn('org_user_id', $orgUserIds);
        }

        if ($groupId !== null && $groupId > 0) {
            $query->where('group_id', $groupId);
        }

        return $query->get();
    }

    /**
     * @param  Collection<int, array{assignment: TrainingAssignment, status: string, at: Carbon}>  $rows
     * @return array<string, mixed>
     */
    private function orgUserProfile(OrgUser $orgUser, Collection $rows): array
    {
        $name = trim(implode(' ', array_filter([(string) $orgUser->first_name, (string) $orgUser->last_name])));
        if ($name === '') {
            $first = $rows->first();
            $name = $first !== null
                ? (string) $first['assignment']->org_user_name
                : (string) $orgUser->email;
        }

        $group = $rows
            ->map(fn (array $row): string => trim((string) $row['assignment']->group_name))
            ->filter()
            ->first() ?? '';

        $remedialCount = $rows->filter(fn (array $row): bool => (bool) $row['assignment']->is_remedial)->count();

        return [
            'id' => $orgUser->id,
            'name' => $name,
            'email' => (string) $orgUser->email,
            'department' => (string) ($orgUser->department ?? ''),
            'job_title' => (string) ($orgUser->job_title ?? ''),
            'group' => $group,
            'org_user_number' => (string) ($orgUser->org_user_number ?? ''),
            'remedial_count' => $remedialCount,
        ];
    }

    /**
     * @param  Collection<int, array{assignment: TrainingAssignment, status: string, at: Carbon}>  $rows
     * @return list<array<string, mixed>>
     */
    private function assignmentRows(Collection $rows): array
    {
        $items = $rows->map(function (array $row): array {
            return [
                'campaign' => (string) $row['assignment']->campaign_name,
                'course' => (string) $row['assignment']->course_title,
                'group' => (string) $row['assignment']->group_name,
                'status' => $row['status'],
                'status_label' => ClassifyTrainingAssignmentOutcome::STATUS_LABELS[$row['status']],
                'is_remedial' => (bool) $row['assignment']->is_remedial,
                'date' => $row['at']->format('m/d/Y'),
                'sort_at' => $row['at']->getTimestamp(),
            ];
        })->all();

        usort($items, function (array $left, array $right): int {
            $byDate = $left['sort_at'] <=> $right['sort_at'];
            if ($byDate !== 0) {
                return $byDate;
            }

            return strcmp($left['course'], $right['course']);
        });

        foreach ($items as $index => $item) {
            unset($items[$index]['sort_at']);
        }

        return $items;
    }

    /**
     * @param  Collection<int, array{assignment: TrainingAssignment, status: string, at: Carbon}>  $rows
     * @return list<array<string, mixed>>
     */
    private function orgUserRows(Collection $rows): array
    {
        $grouped = $rows->groupBy(function (array $row): string {
            $id = $row['assignment']->org_user_id;
            if ($id !== null) {
                return 'id:'.$id;
            }

            $email = strtolower(trim((string) $row['assignment']->org_user_email));

            return $email !== '' ? 'email:'.$email : 'name:'.$row['assignment']->org_user_name;
        });

        $orgUsers = [];
        foreach ($grouped as $group) {
            $first = $group->first();
            if ($first === null) {
                continue;
            }
            $summary = $this->classifier->summarize($group);
            $orgUsers[] = [
                'name' => (string) $first['assignment']->org_user_name,
                'email' => (string) $first['assignment']->org_user_email,
                'group' => (string) $first['assignment']->group_name,
                'assigned' => $summary['assigned'],
                'no_action' => $summary['counts']['no_action'],
                'incomplete' => $summary['counts']['incomplete'],
                'failed' => $summary['counts']['failed'],
                'passed' => $summary['counts']['passed'],
                'completion_rate' => $this->classifier->pct($summary['counts']['passed'], $summary['assigned']),
                'remedial_count' => $group->filter(fn (array $row): bool => (bool) $row['assignment']->is_remedial)->count(),
            ];
        }

        usort($orgUsers, function (array $left, array $right): int {
            return strcmp(strtolower($left['email']), strtolower($right['email']));
        });

        return $orgUsers;
    }

    private function organizationName(): string
    {
        $name = DB::table('organization_settings')->value('display_name');
        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        $tenant = tenant('id');

        return is_string($tenant) && $tenant !== '' ? $tenant : (string) config('brand.name');
    }
}
