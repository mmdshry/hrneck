<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Domains\Audit\Actions\LogOrgActivity;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\UsersGroups\Models\Group;
use App\Http\Controllers\Controller;
use App\Support\ApiPagination;
use App\Support\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GroupController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Group::query()->withCount('orgUsers');

        if (! $request->boolean('include_inactive') && ! $request->filled('status')) {
            $query->where('status', 'active');
        }

        ListQuery::applySearch($query, $request, ['name']);
        ListQuery::applyLikeFilters($query, $request, [
            'name' => 'name',
            'source' => 'source',
        ]);
        ListQuery::applyExactFilters($query, $request, [
            'status' => 'status',
        ]);
        ListQuery::applySort($query, $request, [
            'name' => 'name',
            'org_users_count' => 'org_users_count',
            'status' => 'status',
        ], 'id', 'desc');

        $rows = $query->paginate(ApiPagination::perPage($request, max: 500));
        $groupIds = collect($rows->items())->pluck('id')->map(static fn ($id) => (int) $id)->all();
        $orgUserIdsByGroup = $groupIds === []
            ? collect()
            : DB::table('group_org_user')
                ->whereIn('group_id', $groupIds)
                ->get(['group_id', 'org_user_id'])
                ->groupBy('group_id')
                ->map(static fn ($rows) => $rows
                    ->pluck('org_user_id')
                    ->map(static fn ($id) => (int) $id)
                    ->values()
                    ->all());

        return response()->json([
            'data' => collect($rows->items())->map(static function (Group $group) use ($orgUserIdsByGroup): array {
                $payload = $group->toArray();
                $payload['org_user_ids'] = $orgUserIdsByGroup->get((int) $group->id, []);

                return $payload;
            })->values(),
            'meta' => ApiPagination::meta($rows),
        ]);
    }

    public function store(Request $request, LogOrgActivity $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'org_user_ids' => ['array'],
            'org_user_ids.*' => ['integer'],
        ]);

        $group = Group::query()->create([
            'name' => $data['name'],
            'status' => 'active',
            'source' => 'manual',
        ]);
        $group->orgUsers()->sync($data['org_user_ids'] ?? []);

        $audit->handle('groups', 'created', 'Group created', $group, [
            'name' => $group->name,
            'org_user_ids' => $data['org_user_ids'] ?? [],
        ]);

        PublishLive::org([
            LiveTopics::GROUPS,
            LiveTopics::TRAINING_CAMPAIGNS,
            LiveTopics::TRAINING,
            LiveTopics::REPORTS_DETAILED,
        ]);

        return response()->json(['data' => $group->load('orgUsers')], 201);
    }

    public function update(Request $request, Group $group, LogOrgActivity $audit): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive'])],
            'org_user_ids' => ['sometimes', 'array'],
            'org_user_ids.*' => ['integer'],
        ]);

        $before = [
            'name' => $group->name,
            'status' => $group->status,
            'org_user_ids' => $group->orgUsers()->pluck('id')->all(),
        ];

        if (array_key_exists('name', $data)) {
            $group->name = $data['name'];
        }

        if (array_key_exists('status', $data)) {
            $group->status = $data['status'];
        }

        if ($group->isDirty()) {
            $group->save();
        }

        if (array_key_exists('org_user_ids', $data)) {
            $group->orgUsers()->sync($data['org_user_ids']);
        }

        $event = ($data['status'] ?? null) === 'inactive' && $before['status'] !== 'inactive'
            ? 'archived'
            : 'updated';

        $audit->handle('groups', $event, 'Group '.$event, $group, [
            'before' => $before,
            'after' => [
                'name' => $group->name,
                'status' => $group->status,
                'org_user_ids' => $group->orgUsers()->pluck('id')->all(),
            ],
        ]);

        PublishLive::org([
            LiveTopics::GROUPS,
            LiveTopics::TRAINING_CAMPAIGNS,
            LiveTopics::TRAINING,
            LiveTopics::REPORTS_DETAILED,
        ]);

        return response()->json(['data' => $group->load('orgUsers')->loadCount('orgUsers')]);
    }

    public function destroy(Request $request, Group $group, LogOrgActivity $audit): JsonResponse
    {
        if ($request->boolean('force')) {
            $snapshot = ['id' => $group->id, 'name' => $group->name, 'status' => $group->status];
            $group->orgUsers()->detach();
            $group->delete();

            $audit->handle('groups', 'deleted', 'Group deleted', null, [
                'group' => $snapshot,
            ]);

            PublishLive::org([
                LiveTopics::GROUPS,
                LiveTopics::TRAINING_CAMPAIGNS,
                LiveTopics::TRAINING,
                LiveTopics::REPORTS_DETAILED,
            ]);

            return response()->json(['message' => 'Deleted']);
        }

        $before = ['status' => $group->status];
        $group->status = 'inactive';
        $group->save();

        $audit->handle('groups', 'archived', 'Group archived', $group, [
            'before' => $before,
            'after' => ['status' => $group->status],
        ]);

        PublishLive::org([
            LiveTopics::GROUPS,
            LiveTopics::TRAINING_CAMPAIGNS,
            LiveTopics::TRAINING,
            LiveTopics::REPORTS_DETAILED,
        ]);

        return response()->json(['data' => $group->load('orgUsers')->loadCount('orgUsers')]);
    }
}
