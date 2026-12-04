<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Domains\Audit\Actions\LogOrgActivity;
use App\Domains\Campaigns\Actions\LaunchTrainingCampaign;
use App\Domains\Campaigns\Actions\ResolveCampaignAudience;
use App\Domains\Campaigns\Actions\ScheduleTrainingLaunch;
use App\Domains\Campaigns\Actions\SyncCampaignCourses;
use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Support\CampaignWindow;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Http\Controllers\Controller;
use App\Support\ApiPagination;
use App\Support\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CampaignController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Campaign::query()->with(['courses', 'recipients']);
        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        } else {
            $query->where('type', 'training');
        }

        if ($request->filled('org_user_id')) {
            $orgUserId = (int) $request->input('org_user_id');
            $query->where(function ($builder) use ($orgUserId): void {
                $builder
                    ->whereHas('recipients', fn ($recipients) => $recipients->where('org_user_id', $orgUserId))
                    ->orWhereJsonContains('launch_audience->org_user_ids', $orgUserId);
            });
        }

        ListQuery::applySearch($query, $request, ['name', 'status']);
        ListQuery::applyLikeFilters($query, $request, [
            'name' => 'name',
        ]);
        ListQuery::applyExactFilters($query, $request, [
            'status' => 'status',
        ]);
        ListQuery::applySort($query, $request, [
            'name' => 'name',
            'status' => 'status',
        ], 'id', 'desc');

        $rows = $query->paginate(ApiPagination::perPage($request));

        return response()->json([
            'data' => collect($rows->items())->values(),
            'meta' => ApiPagination::meta($rows),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $type = $request->input('type', 'training');
        $campaigns = Campaign::query()->where('type', $type)->with(['recipients', 'courses'])->get();
        $recipients = $campaigns->flatMap->recipients;

        $courseIds = $campaigns
            ->flatMap(fn (Campaign $campaign) => $campaign->courses->pluck('id'))
            ->unique()
            ->values();
        $enrollments = $courseIds->isEmpty()
            ? collect()
            : Enrollment::query()->whereIn('course_id', $courseIds)->get();
        $enrollmentTotal = $enrollments->count();
        $openedFromEnrollment = $enrollments->whereNotNull('opened_at')->count();
        $completedFromEnrollment = $enrollments->where('status', 'completed')->count();
        $openedRecipients = $recipients->filter(
            fn ($r) => $r->opened_at !== null || $r->status === 'completed' || $r->status === 'opened'
        )->count();
        $completedRecipients = $recipients->where('status', 'completed')->count();

        $openedCount = max($openedFromEnrollment, $openedRecipients);
        $completedCount = max($completedFromEnrollment, $completedRecipients);
        $metricTotal = max($enrollmentTotal, $recipients->count());
        $noAction = $metricTotal === 0 ? 0 : max(0, $metricTotal - $openedCount);

        return response()->json([
            'data' => [
                'campaigns_total' => $campaigns->count(),
                'completed' => $campaigns->where('status', 'completed')->count(),
                'running' => $campaigns->where('status', 'running')->count(),
                'scheduled' => $campaigns->where('status', 'scheduled')->count(),
                'enrollments_total' => $enrollments->count(),
                'enrollments_completed' => $completedFromEnrollment,
                'enrollments_in_progress' => $enrollments->where('status', 'in_progress')->count(),
                'no_action_pct' => $metricTotal === 0 ? 0 : round(($noAction / $metricTotal) * 100, 1),
                'opened_pct' => $metricTotal === 0 ? 0 : round(($openedCount / $metricTotal) * 100, 1),
                'completed_pct' => $metricTotal === 0 ? 0 : round(($completedCount / $metricTotal) * 100, 1),
            ],
        ]);
    }

    public function store(
        Request $request,
        LaunchTrainingCampaign $train,
        ScheduleTrainingLaunch $schedule,
        ResolveCampaignAudience $audience,
        SyncCampaignCourses $sync,
        LogOrgActivity $audit,
    ): JsonResponse {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['sometimes', 'in:training'],
            'course_id' => ['nullable', 'integer'],
            'course_ids' => ['sometimes', 'array'],
            'course_ids.*' => ['integer', 'exists:courses,id'],
            'is_remedial' => ['sometimes', 'boolean'],
            'org_user_ids' => ['required_without:group_ids', 'array'],
            'org_user_ids.*' => ['integer'],
            'group_ids' => ['required_without:org_user_ids', 'array'],
            'group_ids.*' => ['integer'],
            'scheduled_at' => ['nullable', 'date'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'launch' => ['sometimes', 'boolean'],
        ]);

        $launch = $request->boolean('launch', true);
        $startsAt = CampaignWindow::parse($data['starts_at'] ?? null);
        $expiresAt = CampaignWindow::parse($data['expires_at'] ?? null);
        CampaignWindow::assertOrdered($startsAt, $expiresAt);
        $deferred = $launch && CampaignWindow::startsLater($startsAt);

        $orgUserIds = $audience->handle($data['org_user_ids'] ?? [], $data['group_ids'] ?? []);
        $groupIds = array_map(intval(...), $data['group_ids'] ?? []);

        $status = ! empty($data['scheduled_at']) && ! $launch ? 'scheduled' : 'draft';

        $courseIds = collect($data['course_ids'] ?? [])
            ->when(isset($data['course_id']), fn ($ids) => $ids->push((int) $data['course_id']))
            ->map(intval(...))
            ->unique()
            ->values()
            ->all();
        if ($courseIds === []) {
            $defaultCourseId = Course::query()->value('id');
            $courseIds = $defaultCourseId !== null ? [(int) $defaultCourseId] : [];
        }
        if ($launch && $courseIds === []) {
            throw ValidationException::withMessages([
                'course_ids' => ['Add at least one course before launching this campaign.'],
            ]);
        }

        $campaign = Campaign::query()->create([
            'name' => $data['name'],
            'type' => 'training',
            'status' => $status,
            'is_remedial' => $request->boolean('is_remedial'),
            'scheduled_at' => $data['scheduled_at'] ?? null,
            'starts_at' => $startsAt,
            'expires_at' => $expiresAt,
        ]);
        $campaign = $sync->handle($campaign, $courseIds);

        if ($deferred) {
            $campaign = $schedule->handle($campaign, $orgUserIds, $groupIds);
            PublishLive::metricsBundle();
        } elseif ($launch) {
            $campaign = $train->handle($campaign, $orgUserIds, $groupIds);
        } else {
            PublishLive::metricsBundle();
        }

        $audit->handle('campaigns', 'created', 'Campaign created', $campaign, [
            'name' => $campaign->name,
            'status' => $campaign->status,
        ]);

        return response()->json(['data' => $campaign->load(['recipients', 'courses'])], 201);
    }

    public function update(Request $request, Campaign $campaign, LogOrgActivity $audit): JsonResponse
    {
        if (in_array($campaign->status, ['completed', 'cancelled', 'archived'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Completed, cancelled, or archived campaigns cannot be edited.'],
            ]);
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'scheduled_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'string', 'in:draft,scheduled,running,cancelled,archived'],
        ]);

        if (isset($data['status']) && $data['status'] === 'running' && ! in_array($campaign->status, ['draft', 'scheduled', 'running'], true)) {
            throw ValidationException::withMessages([
                'status' => ['Cannot set status to running from the current state.'],
            ]);
        }

        $before = $campaign->only(['name', 'scheduled_at', 'status']);
        $campaign->fill($data)->save();

        $event = match ($campaign->status) {
            'cancelled' => 'cancelled',
            'archived' => 'archived',
            default => 'updated',
        };

        $audit->handle('campaigns', $event, 'Campaign '.$event, $campaign, [
            'before' => $before,
            'after' => $campaign->only(['name', 'scheduled_at', 'status']),
        ]);

        PublishLive::metricsBundle();

        return response()->json(['data' => $campaign->load(['recipients', 'courses'])]);
    }

    public function destroy(Campaign $campaign, LogOrgActivity $audit): JsonResponse
    {
        if (in_array($campaign->status, ['running', 'completed'], true)) {
            $campaign->status = 'archived';
            $campaign->save();

            $audit->handle('campaigns', 'archived', 'Campaign archived', $campaign, [
                'name' => $campaign->name,
            ]);

            PublishLive::metricsBundle();

            return response()->json(['data' => $campaign->fresh(['recipients', 'courses'])]);
        }

        $snapshot = ['id' => $campaign->id, 'name' => $campaign->name, 'status' => $campaign->status];
        $campaign->recipients()->delete();
        $campaign->delete();

        $audit->handle('campaigns', 'deleted', 'Campaign deleted', null, [
            'campaign' => $snapshot,
        ]);

        PublishLive::metricsBundle();

        return response()->json(['message' => 'Deleted']);
    }
}
