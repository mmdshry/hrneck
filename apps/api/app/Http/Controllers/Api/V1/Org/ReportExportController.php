<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Domains\AnalyticsReporting\Actions\BuildExportCalendar;
use App\Domains\AnalyticsReporting\Actions\BuildQuarterlyPdfReport;
use App\Domains\AnalyticsReporting\Models\ReportArchive;
use App\Domains\Audit\Actions\LogOrgActivity;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\UsersGroups\Models\Group;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Http\Controllers\Controller;
use App\Support\ApiPagination;
use App\Support\ListQuery;
use App\Support\OrgTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportExportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ReportArchive::query();
        ListQuery::applySearch($query, $request, ['name', 'scope', 'period_key', 'status']);
        ListQuery::applyLikeFilters($query, $request, [
            'name' => 'name',
            'scope' => 'scope',
            'period' => 'period_key',
        ]);
        ListQuery::applyExactFilters($query, $request, [
            'status' => 'status',
        ]);
        ListQuery::applySort($query, $request, [
            'name' => 'name',
            'status' => 'status',
            'generated_at' => 'generated_at',
        ], 'generated_at', 'desc');

        $rows = $query->paginate(ApiPagination::perPage($request));

        return response()->json([
            'data' => collect($rows->items())->values(),
            'meta' => ApiPagination::meta($rows),
        ]);
    }

    public function calendar(Request $request, BuildExportCalendar $calendar): JsonResponse
    {
        $year = (int) $request->input('year', now()->year);

        return response()->json(['data' => $calendar->handle($year)]);
    }

    /**
     * User and group pickers for the user export. Scoped to the export permission so
     * admins who can export but cannot manage users or groups still get a working picker.
     */
    public function options(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('q', ''));

        $orgUsers = OrgUser::query()
            ->where('status', 'active')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $query->where(function (Builder $inner) use ($like): void {
                    $inner->where('email', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like);
                });
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('email')
            ->limit(50)
            ->get(['id', 'first_name', 'last_name', 'email'])
            ->map(static fn (OrgUser $orgUser): array => [
                'id' => $orgUser->id,
                'name' => trim(implode(' ', array_filter([(string) $orgUser->first_name, (string) $orgUser->last_name]))) ?: (string) $orgUser->email,
                'email' => $orgUser->email,
            ])
            ->values()
            ->all();

        $groups = Group::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(500)
            ->get(['id', 'name'])
            ->map(static fn (Group $group): array => ['id' => $group->id, 'name' => $group->name])
            ->values()
            ->all();

        return response()->json(['data' => ['org_users' => $orgUsers, 'groups' => $groups]]);
    }

    public function generate(Request $request, BuildQuarterlyPdfReport $builder, LogOrgActivity $audit): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'in:business,user'],
            'period_type' => ['required', 'in:monthly,quarterly,custom'],
            'period_key' => ['required', 'string', 'max:32', 'regex:/^\d{4}-(?:0[1-9]|1[0-2]|Q[1-4])$/'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'include_training' => ['sometimes', 'boolean'],
            'mode' => ['nullable', 'in:single,list', 'required_if:scope,user'],
            'org_user_id' => [
                'nullable',
                'integer',
                Rule::requiredIf(fn (): bool => $request->input('scope') === 'user' && $request->input('mode') === 'single'),
                'exists:org_users,id',
            ],
            'group_id' => ['nullable', 'integer', 'exists:groups,id'],
            'org_user_ids' => ['nullable', 'array', 'max:200'],
            'org_user_ids.*' => ['integer', 'exists:org_users,id'],
        ]);

        $mode = $data['mode'] ?? null;
        $orgUserId = isset($data['org_user_id']) ? (int) $data['org_user_id'] : null;
        $groupId = isset($data['group_id']) ? (int) $data['group_id'] : null;
        /** @var list<int> $orgUserIds */
        $orgUserIds = array_values(array_unique(array_map(
            static fn ($id): int => (int) $id,
            $data['org_user_ids'] ?? [],
        )));

        $timezone = $data['timezone'] ?? OrgTimezone::current();

        $result = $builder->handle($data['period_key'], $data['scope'], [
            'timezone' => $timezone,
            'include_training' => $request->boolean('include_training', true),
            'mode' => $mode,
            'org_user_id' => $orgUserId,
            'group_id' => $groupId,
            'org_user_ids' => $orgUserIds,
        ]);

        $archiveName = $this->archiveName($data['scope'], $data['period_key'], $mode, $orgUserId);
        $options = [
            'include_training' => $request->boolean('include_training', true),
        ];
        if ($data['scope'] === 'user') {
            $options['mode'] = $mode;
            $options['org_user_id'] = $orgUserId;
            $options['group_id'] = $groupId;
            $options['org_user_ids'] = $orgUserIds;
        }

        $archive = ReportArchive::query()->create([
            'name' => $archiveName,
            'scope' => $data['scope'],
            'period_type' => $data['period_type'],
            'period_key' => $data['period_key'],
            'format' => 'pdf',
            'disk_path' => $result['path'],
            'timezone' => $timezone,
            'options' => $options,
            'status' => 'ready',
            'generated_at' => now(),
        ]);

        $audit->handle('reports', 'archive_generated', 'Report archive generated', $archive, [
            'period_key' => $archive->period_key,
            'scope' => $archive->scope,
            'mode' => $mode,
        ]);

        PublishLive::org([LiveTopics::REPORTS_EXPORT]);

        return response()->json(['data' => $archive], 201);
    }

    public function download(int $archive): StreamedResponse
    {
        $row = ReportArchive::query()->findOrFail($archive);

        $extension = $row->format === 'csv' ? 'csv' : 'pdf';

        return Storage::disk('local')->download($row->disk_path, $row->period_key.'-'.$row->scope.'.'.$extension);
    }

    public function destroy(int $archive, LogOrgActivity $audit): JsonResponse
    {
        $row = ReportArchive::query()->findOrFail($archive);
        $snapshot = $row->only(['id', 'name', 'period_key', 'scope', 'disk_path']);

        if ($row->disk_path && Storage::disk('local')->exists($row->disk_path)) {
            Storage::disk('local')->delete($row->disk_path);
        }

        $row->delete();

        $audit->handle('reports', 'archive_deleted', 'Report archive deleted', null, [
            'archive' => $snapshot,
        ]);

        PublishLive::org([LiveTopics::REPORTS_EXPORT]);

        return response()->json(['message' => 'Deleted']);
    }

    private function archiveName(string $scope, string $periodKey, ?string $mode, ?int $orgUserId): string
    {
        if ($scope !== 'user') {
            return strtoupper($scope).' '.$periodKey;
        }

        if ($mode === 'list') {
            return 'USER LIST '.$periodKey;
        }

        $label = 'org_user';
        if ($orgUserId !== null) {
            $orgUser = OrgUser::query()->find($orgUserId);
            if ($orgUser !== null) {
                $name = trim(implode(' ', array_filter([(string) $orgUser->first_name, (string) $orgUser->last_name])));
                $label = $name !== '' ? $name : (string) $orgUser->email;
            }
        }

        return 'USER '.$label.' '.$periodKey;
    }
}
