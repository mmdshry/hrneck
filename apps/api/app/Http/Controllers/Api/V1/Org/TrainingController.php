<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Domains\AnalyticsReporting\Support\ReportPdf;
use App\Domains\Audit\Actions\LogOrgActivity;
use App\Domains\Campaigns\Actions\LaunchTrainingCampaign;
use App\Domains\Campaigns\Actions\ResolveCampaignAudience;
use App\Domains\Campaigns\Actions\ResolveEnrollmentAccess;
use App\Domains\Campaigns\Actions\ScheduleTrainingLaunch;
use App\Domains\Campaigns\Actions\SyncCampaignCourses;
use App\Domains\Campaigns\Models\Campaign;
use App\Domains\Campaigns\Support\CampaignWindow;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\Subscriptions\Models\TenantStorageFile;
use App\Domains\Subscriptions\Support\StorageQuota;
use App\Domains\TrainingLms\Actions\RecordTrainingAttestation;
use App\Domains\TrainingLms\Actions\SyncEnrollmentProgress;
use App\Domains\TrainingLms\Models\Course;
use App\Domains\TrainingLms\Models\Enrollment;
use App\Domains\TrainingLms\Models\Lesson;
use App\Domains\TrainingLms\Models\LessonProgress;
use App\Domains\TrainingLms\Models\Quiz;
use App\Domains\TrainingLms\Models\QuizAttempt;
use App\Domains\TrainingLms\Models\QuizQuestion;
use App\Domains\UsersGroups\Support\ResolveActiveOrgUser;
use App\Http\Controllers\Controller;
use App\Support\ApiPagination;
use App\Support\ListQuery;
use App\Support\Storage\AssertTenantStoragePath;
use App\Support\Storage\StorageLedger;
use App\Support\Storage\StorageSource;
use App\Support\Uploads\UploadedFileStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TrainingController extends Controller
{
    public function courses(Request $request): JsonResponse
    {
        $query = Course::query()->with(['lessons', 'quizzes.questions']);
        ListQuery::applySearch($query, $request, ['title', 'description']);
        ListQuery::applyLikeFilters($query, $request, [
            'title' => 'title',
            'description' => 'description',
        ]);
        ListQuery::applySort($query, $request, [
            'title' => 'title',
            'duration_minutes' => 'duration_minutes',
        ], 'id', 'desc');

        $rows = $query->paginate(ApiPagination::perPage($request));

        return response()->json([
            'data' => collect($rows->items())->values(),
            'meta' => ApiPagination::meta($rows),
        ]);
    }

    public function storeCourse(Request $request, LogOrgActivity $audit): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string'],
            'duration_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'is_sample' => ['sometimes', 'boolean'],
        ]);

        $course = Course::query()->create([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'duration_minutes' => $data['duration_minutes'] ?? 8,
            'is_sample' => $request->boolean('is_sample', false),
        ]);

        $audit->handle('training', 'course_created', 'Course created', $course, [
            'title' => $course->title,
        ]);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['data' => $course->load(['lessons', 'quizzes.questions'])], 201);
    }

    public function updateCourse(Request $request, int $course, LogOrgActivity $audit): JsonResponse
    {
        $model = Course::query()->findOrFail($course);
        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:160'],
            'description' => ['nullable', 'string'],
            'duration_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'is_sample' => ['sometimes', 'boolean'],
        ]);

        if ($request->has('is_sample')) {
            $data['is_sample'] = $request->boolean('is_sample');
        }

        $before = $model->only(['title', 'description', 'duration_minutes', 'is_sample']);
        $model->fill($data)->save();

        $audit->handle('training', 'course_updated', 'Course updated', $model, [
            'before' => $before,
            'after' => $model->only(['title', 'description', 'duration_minutes', 'is_sample']),
        ]);

        return response()->json(['data' => $model->fresh(['lessons', 'quizzes.questions'])]);
    }

    public function destroyCourse(int $course, LogOrgActivity $audit, StorageLedger $ledger): JsonResponse
    {
        $model = Course::query()->findOrFail($course);
        if (Campaign::query()->whereHas('courses', fn ($query) => $query->where('courses.id', $model->id))->exists()) {
            throw ValidationException::withMessages([
                'course' => ['This course is still used by a campaign. Archive or delete that campaign first.'],
            ]);
        }

        $mediaPaths = Lesson::query()
            ->where('course_id', $model->id)
            ->whereNotNull('media_disk_path')
            ->pluck('media_disk_path')
            ->filter(fn ($path) => is_string($path) && $path !== '')
            ->values()
            ->all();

        $snapshot = ['id' => $model->id, 'title' => $model->title];
        $model->delete();

        foreach ($mediaPaths as $path) {
            $this->releaseLessonMedia($ledger, $path);
        }

        $audit->handle('training', 'course_deleted', 'Course deleted', null, [
            'course' => $snapshot,
        ]);

        PublishLive::metricsBundle();

        return response()->json(['deleted' => true]);
    }

    public function storeLesson(Request $request, int $course, LogOrgActivity $audit, StorageLedger $ledger): JsonResponse
    {
        Course::query()->findOrFail($course);
        $data = $this->validatedLesson($request, true);
        $data['course_id'] = $course;
        $data['sort_order'] = $data['sort_order'] ?? ((int) Lesson::query()->where('course_id', $course)->max('sort_order') + 1);
        $data['body'] = $data['body'] ?? '';

        $lesson = Lesson::query()->create($data);
        $this->recordLessonMedia($ledger, $lesson);

        $audit->handle('training', 'lesson_created', 'Lesson created', $lesson, [
            'course_id' => $course,
            'title' => $lesson->title ?? null,
        ]);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['data' => $lesson], 201);
    }

    public function updateLesson(Request $request, int $course, int $lesson, LogOrgActivity $audit, StorageLedger $ledger): JsonResponse
    {
        $model = Lesson::query()->where('course_id', $course)->findOrFail($lesson);
        $data = $this->validatedLesson($request, false);
        if (array_key_exists('body', $data) && $data['body'] === null) {
            $data['body'] = '';
        }
        $previousPath = $model->media_disk_path;
        $model->fill($data)->save();

        if (is_string($previousPath) && $previousPath !== '' && $previousPath !== $model->media_disk_path) {
            $this->releaseLessonMedia($ledger, $previousPath, exceptLessonId: $model->id);
        }
        $this->recordLessonMedia($ledger, $model);

        $audit->handle('training', 'lesson_updated', 'Lesson updated', $model, [
            'course_id' => $course,
        ]);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['data' => $model->fresh()]);
    }

    public function destroyLesson(int $course, int $lesson, LogOrgActivity $audit, StorageLedger $ledger): JsonResponse
    {
        $model = Lesson::query()->where('course_id', $course)->findOrFail($lesson);
        $snapshot = ['id' => $model->id, 'course_id' => $course];
        $mediaPath = $model->media_disk_path;
        $model->delete();

        if (is_string($mediaPath) && $mediaPath !== '') {
            $this->releaseLessonMedia($ledger, $mediaPath);
        }

        $audit->handle('training', 'lesson_deleted', 'Lesson deleted', null, [
            'lesson' => $snapshot,
        ]);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['deleted' => true]);
    }

    public function uploadMedia(Request $request, StorageQuota $quota, StorageLedger $ledger): JsonResponse
    {
        $data = $request->validate([
            'file' => [
                'required',
                'file',
                UploadedFileStore::sizeRule(),
                'mimetypes:'.implode(',', self::UPLOAD_MIMETYPES),
            ],
            'content_type' => ['required', 'in:video,audio,document,pdf'],
        ], UploadedFileStore::validationMessages());

        $file = $data['file'];
        $contentType = $data['content_type'] === 'pdf' ? 'document' : $data['content_type'];
        $mime = (string) ($file->getMimeType() ?: '');
        $this->assertUploadMimeMatchesContentType($contentType, $mime);

        $tenant = (string) (tenant('id') ?: 'central');
        $ext = $file->getClientOriginalExtension()
            ?: match ($contentType) {
                'audio' => 'mp3',
                'document' => 'pdf',
                default => 'mp4',
            };
        $disk = $this->trainingDisk();
        $mimeType = $mime !== '' ? $mime : (string) $file->getClientMimeType();

        // Streamed to the disk: media can be up to the upload cap, so it must not be read into memory.
        // Written under the quota lock; the file stays unlinked until a lesson saves it.
        $stored = $quota->writeWithinQuota($tenant, (int) $file->getSize(), function () use ($tenant, $disk, $file, $ext, $mimeType, $ledger): TenantStorageFile {
            $path = Storage::disk($disk)->putFileAs(
                sprintf('tenants/%s/training', $tenant),
                $file,
                Str::uuid()->toString().'.'.$ext,
            );
            if ($path === false) {
                throw new RuntimeException('Unable to store uploaded training media.');
            }

            return $ledger->record($tenant, $disk, $path, StorageSource::TrainingMedia, null, $file->getClientOriginalName(), $mimeType);
        });

        return response()->json([
            'data' => [
                'media_disk_path' => $stored->path,
                'media_mime' => $mimeType,
                'media_size' => $stored->size_bytes,
                'content_type' => $contentType,
            ],
        ], 201);
    }

    public function streamMedia(Request $request, int $lesson): BinaryFileResponse|StreamedResponse
    {
        $model = Lesson::query()->findOrFail($lesson);
        $canManage = $request->user()?->can(OrgPermissionCatalog::TRAINING_MANAGE) === true;

        if (! $canManage) {
            $orgUserId = $this->ownedOrgUserId($request);
            if ($orgUserId === null) {
                $this->abortWithoutLearnerProfile();
            }
            $enrollment = Enrollment::query()
                ->where('org_user_id', $orgUserId)
                ->where('course_id', $model->course_id)
                ->first();
            abort_unless($enrollment !== null, 403);
            $this->assertEnrollmentAvailable($enrollment);
        }

        abort_unless($model->media_disk_path && Storage::disk($this->trainingDisk())->exists($model->media_disk_path), 404);

        return $this->streamTrainingFile($model);
    }

    public function enrollments(Request $request): JsonResponse
    {
        $paginator = $this->enrollmentQuery($request)
            ->paginate(ApiPagination::perPage($request));

        $data = collect($paginator->items())
            ->map(fn (Enrollment $enrollment) => $this->serializeEnrollment($enrollment))
            ->values();

        return response()->json([
            'data' => $data,
            'meta' => ApiPagination::meta($paginator),
        ]);
    }

    public function exportEnrollments(Request $request): StreamedResponse
    {
        $rows = $this->enrollmentRows($request);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'enrollment_id',
                'learner_email',
                'learner_name',
                'course',
                'lesson',
                'lesson_type',
                'lesson_status',
                'lesson_progress_pct',
                'watched_seconds',
                'lesson_opened_at',
                'lesson_completed_at',
                'enrollment_status',
                'enrollment_progress',
                'enrollment_opened_at',
                'enrollment_completed_at',
                'quiz_score',
                'quiz_passed',
            ]);

            foreach ($rows as $enrollment) {
                $lessons = $enrollment['course']['lessons'] ?? [];
                $progressByLesson = collect($enrollment['lesson_progress'] ?? [])
                    ->keyBy('lesson_id');

                if ($lessons === []) {
                    fputcsv($out, [
                        $enrollment['id'] ?? '',
                        $enrollment['org_user']['email'] ?? '',
                        trim(($enrollment['org_user']['first_name'] ?? '').' '.($enrollment['org_user']['last_name'] ?? '')),
                        $enrollment['course']['title'] ?? '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        '',
                        $enrollment['status'] ?? '',
                        $enrollment['progress'] ?? '',
                        $enrollment['opened_at'] ?? '',
                        $enrollment['completed_at'] ?? '',
                        $enrollment['quiz_score'] ?? '',
                        isset($enrollment['quiz_passed']) ? ($enrollment['quiz_passed'] ? '1' : '0') : '',
                    ]);

                    continue;
                }

                foreach ($lessons as $lesson) {
                    $progress = $progressByLesson->get($lesson['id'] ?? 0) ?? [];
                    fputcsv($out, [
                        $enrollment['id'] ?? '',
                        $enrollment['org_user']['email'] ?? '',
                        trim(($enrollment['org_user']['first_name'] ?? '').' '.($enrollment['org_user']['last_name'] ?? '')),
                        $enrollment['course']['title'] ?? '',
                        $lesson['title'] ?? '',
                        $lesson['content_type'] ?? '',
                        $progress['status'] ?? 'not_started',
                        $progress['progress_pct'] ?? 0,
                        $progress['watched_seconds'] ?? 0,
                        $progress['opened_at'] ?? '',
                        $progress['completed_at'] ?? '',
                        $enrollment['status'] ?? '',
                        $enrollment['progress'] ?? '',
                        $enrollment['opened_at'] ?? '',
                        $enrollment['completed_at'] ?? '',
                        $enrollment['quiz_score'] ?? '',
                        isset($enrollment['quiz_passed']) ? ($enrollment['quiz_passed'] ? '1' : '0') : '',
                    ]);
                }
            }

            fclose($out);
        }, 'training-viewing-report.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function exportEnrollmentsPdf(Request $request): StreamedResponse
    {
        $enrollments = $this->enrollmentRows($request);
        $maxRows = 2000;
        $flat = [];
        $truncated = false;

        foreach ($enrollments as $enrollment) {
            $lessons = $enrollment['course']['lessons'] ?? [];
            $progressByLesson = collect($enrollment['lesson_progress'] ?? [])
                ->keyBy('lesson_id');
            $learner = trim(($enrollment['org_user']['first_name'] ?? '').' '.($enrollment['org_user']['last_name'] ?? ''));
            $email = $enrollment['org_user']['email'] ?? '';
            $course = $enrollment['course']['title'] ?? '';

            if ($lessons === []) {
                $flat[] = [
                    'learner' => $learner !== '' ? $learner : $email,
                    'email' => $email,
                    'course' => $course,
                    'lesson' => '',
                    'status' => '',
                    'progress_pct' => '',
                    'watched_seconds' => '',
                    'enrollment_status' => $enrollment['status'] ?? '',
                    'quiz_score' => $enrollment['quiz_score'] ?? '',
                ];
                if (count($flat) >= $maxRows) {
                    $truncated = true;
                    break;
                }

                continue;
            }

            foreach ($lessons as $lesson) {
                $progress = $progressByLesson->get($lesson['id'] ?? 0) ?? [];
                $flat[] = [
                    'learner' => $learner !== '' ? $learner : $email,
                    'email' => $email,
                    'course' => $course,
                    'lesson' => $lesson['title'] ?? '',
                    'status' => $progress['status'] ?? 'not_started',
                    'progress_pct' => $progress['progress_pct'] ?? 0,
                    'watched_seconds' => $progress['watched_seconds'] ?? 0,
                    'enrollment_status' => $enrollment['status'] ?? '',
                    'quiz_score' => $enrollment['quiz_score'] ?? '',
                ];
                if (count($flat) >= $maxRows) {
                    $truncated = true;
                    break 2;
                }
            }
        }

        $html = view('reports.training-viewing', [
            'rows' => $flat,
            'truncated' => $truncated,
            'maxRows' => $maxRows,
            'tenant' => tenant('id'),
            'brand' => config('brand.name'),
            'generatedAt' => now()->toIso8601String(),
        ])->render();

        $pdf = ReportPdf::render($html);

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf;
        }, 'training-viewing-report.pdf', [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function assign(
        Request $request,
        LaunchTrainingCampaign $train,
        ResolveCampaignAudience $audience,
        ScheduleTrainingLaunch $schedule,
        SyncCampaignCourses $syncCourses,
        LogOrgActivity $audit,
        StorageLedger $ledger,
    ): JsonResponse {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'course_id' => ['required_without_all:course_ids,content', 'nullable', 'integer'],
            'course_ids' => ['required_without_all:course_id,content', 'nullable', 'array', 'min:1'],
            'course_ids.*' => ['integer'],
            'content' => ['required_without_all:course_id,course_ids', 'nullable', 'array'],
            'content.title' => ['required_with:content', 'string', 'max:160'],
            'content.content_type' => ['required_with:content', 'in:text,video,audio,document,pdf'],
            'content.body' => ['nullable', 'string'],
            'content.media_url' => ['nullable', 'string', 'max:2048'],
            'content.media_disk_path' => ['nullable', 'string', 'max:512'],
            'content.media_mime' => ['nullable', 'string', 'max:120'],
            'content.duration_seconds' => ['nullable', 'integer', 'min:0'],
            'content.duration_minutes' => ['nullable', 'integer', 'min:1', 'max:600'],
            'content.description' => ['nullable', 'string'],
            'org_user_ids' => ['required_without:group_ids', 'array'],
            'org_user_ids.*' => ['integer'],
            'group_ids' => ['required_without:org_user_ids', 'array'],
            'group_ids.*' => ['integer'],
            'is_remedial' => ['sometimes', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'launch' => ['sometimes', 'boolean'],
        ]);

        $orgUserIds = $audience->handle($data['org_user_ids'] ?? [], $data['group_ids'] ?? []);
        $groupIds = array_map(intval(...), $data['group_ids'] ?? []);
        $shouldLaunch = $request->boolean('launch', true);
        $startsAt = CampaignWindow::parse($data['starts_at'] ?? null);
        $expiresAt = CampaignWindow::parse($data['expires_at'] ?? null);
        CampaignWindow::assertOrdered($startsAt, $expiresAt);
        $deferred = $shouldLaunch && CampaignWindow::startsLater($startsAt);
        $courses = collect();

        if (! empty($data['content'])) {
            $content = $data['content'];
            if (filled($content['media_disk_path'] ?? null)) {
                $content['media_disk_path'] = AssertTenantStoragePath::handle(
                    (string) $content['media_disk_path'],
                    'training',
                    $this->trainingDisk(),
                    mustExist: true,
                    attribute: 'content.media_disk_path',
                );
            }
            $course = Course::query()->create([
                'title' => $content['title'],
                'description' => $content['description'] ?? null,
                'duration_minutes' => $content['duration_minutes'] ?? (
                    ((int) ($content['duration_seconds'] ?? 0)) > 0
                        ? max(1, (int) ceil(((int) $content['duration_seconds']) / 60))
                        : 8
                ),
                'is_sample' => false,
            ]);
            $lesson = Lesson::query()->create([
                'course_id' => $course->id,
                'title' => $content['title'],
                'content_type' => $content['content_type'],
                'body' => $content['body'] ?? '',
                'media_url' => $content['media_url'] ?? null,
                'media_disk_path' => $content['media_disk_path'] ?? null,
                'media_mime' => $content['media_mime'] ?? null,
                'media_size' => $this->serverMediaSize($content['media_disk_path'] ?? null),
                'duration_seconds' => $content['duration_seconds'] ?? null,
                'sort_order' => 1,
            ]);
            $this->recordLessonMedia($ledger, $lesson);
            $courses = collect([$course->fresh(['lessons'])]);
        } else {
            $courseIds = collect($data['course_ids'] ?? [])
                ->when(isset($data['course_id']), fn ($ids) => $ids->push((int) $data['course_id']))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $courses = Course::query()
                ->with('lessons')
                ->whereIn('id', $courseIds->all())
                ->get();

            if ($courses->count() !== $courseIds->count()) {
                abort(404, 'One or more courses were not found.');
            }

            // Preserve request order.
            $courses = $courseIds
                ->map(fn (int $id) => $courses->firstWhere('id', $id))
                ->filter()
                ->values();
        }

        $campaigns = collect();
        $sharedName = $data['name'] ?? null;

        foreach ($courses as $course) {
            $campaignName = $sharedName
                ?? ('Assign: '.($course->title ?? 'training'));

            if ($sharedName !== null && $courses->count() > 1) {
                $campaignName = $sharedName.' · '.$course->title;
            }

            $campaign = Campaign::query()->create([
                'name' => $campaignName,
                'type' => 'training',
                'status' => 'draft',
                'is_remedial' => $request->boolean('is_remedial'),
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
            ]);
            $campaign = $syncCourses->handle($campaign, [(int) $course->id]);

            if ($deferred) {
                $campaign = $schedule->handle($campaign, $orgUserIds, $groupIds);
            } elseif ($shouldLaunch) {
                $campaign = $train->handle($campaign, $orgUserIds, $groupIds);
            }

            $campaigns->push($campaign->load(['recipients', 'courses.lessons']));
        }

        if (! $shouldLaunch || $deferred) {
            PublishLive::metricsBundle();
        }

        $courseIds = $courses->pluck('id')->values()->all();
        $primaryCampaign = $campaigns->first();
        $primaryCourse = $courses->first();

        $audit->handle('training', 'assigned', 'Training assigned', $primaryCampaign, [
            'course_id' => $courseIds[0] ?? null,
            'course_ids' => $courseIds,
            'campaign_count' => $campaigns->count(),
            'org_user_count' => count($orgUserIds),
        ]);

        $payload = [
            'campaign' => $primaryCampaign,
            'course' => $primaryCourse?->loadMissing('lessons'),
            'assigned_org_user_ids' => $orgUserIds,
        ];

        if ($campaigns->count() > 1) {
            $payload['campaigns'] = $campaigns->values();
            $payload['courses'] = $courses->values();
        }

        return response()->json(['data' => $payload], 201);
    }

    public function completeLesson(Request $request, SyncEnrollmentProgress $sync): JsonResponse
    {
        $data = $request->validate([
            'enrollment_id' => ['required', 'integer'],
            'assignment_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $assignmentId = isset($data['assignment_id']) ? (int) $data['assignment_id'] : null;
        $enrollment = $this->ownedEnrollment($request, (int) $data['enrollment_id']);
        $this->assertEnrollmentAvailable($enrollment);
        $sync->markOpened($enrollment, $assignmentId);

        // Completion is derived from lessons, required quizzes and the attestation.
        // A client-supplied progress value cannot mark the course complete.
        $enrollment = $sync->recompute(
            $enrollment->fresh(['course.lessons', 'course.quizzes', 'orgUser']) ?? $enrollment,
            $assignmentId,
        );

        PublishLive::metricsBundle(throttled: true);
        if ($enrollment->orgUser?->email) {
            PublishLive::learnForOrgUserEmail((string) $enrollment->orgUser->email);
        }

        return response()->json(['data' => $enrollment]);
    }

    public function attest(Request $request, RecordTrainingAttestation $attestation): JsonResponse
    {
        $data = $request->validate([
            'enrollment_id' => ['required', 'integer'],
            'accepted' => ['required', 'accepted'],
            'assignment_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $assignmentId = isset($data['assignment_id']) ? (int) $data['assignment_id'] : null;
        $enrollment = $this->ownedEnrollment($request, (int) $data['enrollment_id']);
        $this->assertEnrollmentAvailable($enrollment);

        $enrollment = $attestation->handle($enrollment, $request->ip(), $request->userAgent(), $assignmentId);

        PublishLive::metricsBundle(throttled: true);
        if ($enrollment->orgUser?->email) {
            PublishLive::learnForOrgUserEmail((string) $enrollment->orgUser->email);
        }

        return response()->json(['data' => $enrollment]);
    }

    public function updateLessonProgress(Request $request, SyncEnrollmentProgress $sync): JsonResponse
    {
        $data = $request->validate([
            'enrollment_id' => ['required', 'integer'],
            'lesson_id' => ['required', 'integer'],
            'progress_pct' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'watched_seconds' => ['sometimes', 'integer', 'min:0'],
            'media_duration_seconds' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'ended' => ['sometimes', 'boolean'],
            'completed' => ['sometimes', 'boolean'],
            'opened' => ['sometimes', 'boolean'],
            'assignment_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $assignmentId = isset($data['assignment_id']) ? (int) $data['assignment_id'] : null;
        $enrollment = $this->ownedEnrollment($request, (int) $data['enrollment_id']);
        $this->assertEnrollmentAvailable($enrollment);
        $enrollment->load('course.lessons');
        $lesson = Lesson::query()->where('course_id', $enrollment->course_id)->findOrFail($data['lesson_id']);

        $row = LessonProgress::query()->firstOrNew([
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $lesson->id,
        ]);

        $isTimedMedia = in_array($lesson->content_type, ['video', 'audio'], true);
        $mediaDuration = $isTimedMedia ? $this->timedMediaDuration($data, $lesson) : null;
        $watched = max((int) $row->watched_seconds, (int) ($data['watched_seconds'] ?? 0));
        $playbackEnded = $isTimedMedia && $this->playbackReachedEnd($request->boolean('ended'), $watched, $mediaDuration);
        $alreadyCompleted = $row->status === 'completed';

        if ($isTimedMedia && $request->boolean('completed') && ! $playbackEnded && ! $alreadyCompleted) {
            abort(response()->json([
                'message' => 'Watch this lesson to the end before it can be completed.',
                'code' => 'lesson_not_finished',
            ], 422));
        }

        $sync->markOpened($enrollment, $assignmentId);

        if (! $row->exists || $row->opened_at === null || $request->boolean('opened', true)) {
            $row->opened_at = $row->opened_at ?? now();
        }

        $pct = (int) ($data['progress_pct'] ?? $row->progress_pct ?? 0);
        if ($isTimedMedia) {
            if ($mediaDuration !== null && $watched > 0) {
                $pct = max($pct, (int) min(100, round(($watched / $mediaDuration) * 100)));
            }
            // Client-reported percentages cannot complete timed media; only reaching the end can.
            $pct = ($playbackEnded || $alreadyCompleted) ? 100 : min($pct, 99);
        }

        $markComplete = $isTimedMedia ? $playbackEnded : $request->boolean('completed');
        if ($markComplete) {
            $pct = 100;
        }

        $row->fill([
            'watched_seconds' => $watched,
            'progress_pct' => $pct,
            'status' => $pct >= 100 ? 'completed' : ($pct > 0 || $row->opened_at ? 'in_progress' : 'not_started'),
            'completed_at' => $pct >= 100 ? ($row->completed_at ?? now()) : null,
        ])->save();

        $enrollment = $sync->recompute(
            $enrollment->fresh(['course.lessons', 'course.quizzes', 'orgUser']) ?? $enrollment,
            $assignmentId,
        );

        PublishLive::metricsBundle(throttled: true);
        if ($enrollment->orgUser?->email) {
            PublishLive::learnForOrgUserEmail((string) $enrollment->orgUser->email);
        }

        return response()->json([
            'data' => [
                'lesson_progress' => $row->fresh(),
                'enrollment' => $enrollment,
            ],
        ]);
    }

    public function submitQuiz(Request $request, SyncEnrollmentProgress $sync): JsonResponse
    {
        $data = $request->validate([
            'quiz_id' => ['required', 'integer'],
            'org_user_id' => ['sometimes', 'integer'],
            'enrollment_id' => ['sometimes', 'integer'],
            'answers' => ['required', 'array'],
            'started_at' => ['nullable', 'date'],
            'assignment_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $orgUserId = $this->ownedOrgUserId($request);
        if ($orgUserId === null) {
            $this->abortWithoutLearnerProfile();
        }

        $quiz = Quiz::query()->with('questions')->findOrFail($data['quiz_id']);
        $startedAt = isset($data['started_at']) ? Carbon::parse($data['started_at']) : null;

        if ($quiz->time_limit_seconds !== null && $quiz->time_limit_seconds > 0) {
            if ($startedAt === null) {
                abort(422, 'started_at is required for timed quizzes.');
            }
            $elapsed = $startedAt->diffInSeconds(now());
            // Allow a small grace window for network latency.
            if ($elapsed > $quiz->time_limit_seconds + 15) {
                abort(422, 'Time limit exceeded for this quiz.');
            }
        }

        $enrollment = null;
        if (! empty($data['enrollment_id'])) {
            $enrollment = $this->ownedEnrollment($request, (int) $data['enrollment_id']);
        }
        if (! $enrollment) {
            $enrollment = Enrollment::query()
                ->where('course_id', $quiz->course_id)
                ->where('org_user_id', $orgUserId)
                ->first();
        }
        if ($enrollment) {
            $this->assertEnrollmentAvailable($enrollment);
        }

        $correct = 0;
        $mcqTotal = 0;
        foreach ($quiz->questions as $index => $question) {
            if ($question->isEssay()) {
                continue;
            }
            $mcqTotal++;
            $answer = $data['answers'][$index] ?? null;
            if (is_numeric($answer) && (int) $answer === (int) $question->correct_index) {
                $correct++;
            }
        }

        $score = $mcqTotal > 0 ? (int) round(($correct / $mcqTotal) * 100) : 100;
        $attempt = QuizAttempt::query()->create([
            'quiz_id' => $quiz->id,
            'org_user_id' => $orgUserId,
            'score' => $score,
            'passed' => $score >= $quiz->pass_score,
            'answers' => $data['answers'],
            'started_at' => $startedAt,
        ]);

        if ($enrollment) {
            $assignmentId = isset($data['assignment_id']) ? (int) $data['assignment_id'] : null;
            $sync->markOpened($enrollment, $assignmentId);
            $enrollment = $sync->recompute(
                $enrollment->fresh(['course.lessons', 'course.quizzes', 'orgUser']) ?? $enrollment,
                $assignmentId,
            );
        }

        PublishLive::metricsBundle(throttled: true);
        if ($enrollment?->orgUser?->email) {
            PublishLive::learnForOrgUserEmail((string) $enrollment->orgUser->email);
        }

        return response()->json([
            'data' => array_merge($attempt->toArray(), [
                'enrollment' => $enrollment,
            ]),
        ]);
    }

    public function storeQuiz(Request $request, int $course, LogOrgActivity $audit): JsonResponse
    {
        Course::query()->findOrFail($course);
        $data = $this->validatedQuizPayload($request, creating: true);
        $quiz = $this->persistQuiz($course, null, $data);

        $audit->handle('training', 'quiz_created', 'Quiz created', $quiz, [
            'course_id' => $course,
            'title' => $quiz->title,
        ]);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['data' => $quiz->load('questions')], 201);
    }

    public function updateQuiz(Request $request, int $course, int $quiz, LogOrgActivity $audit): JsonResponse
    {
        $model = Quiz::query()->where('course_id', $course)->whereKey($quiz)->firstOrFail();
        $data = $this->validatedQuizPayload($request, creating: false);
        $model = $this->persistQuiz($course, $model, $data);

        $audit->handle('training', 'quiz_updated', 'Quiz updated', $model, [
            'course_id' => $course,
            'title' => $model->title,
        ]);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['data' => $model->load('questions')]);
    }

    public function destroyQuiz(int $course, int $quiz, LogOrgActivity $audit): JsonResponse
    {
        $model = Quiz::query()->where('course_id', $course)->whereKey($quiz)->firstOrFail();
        $title = $model->title;
        $model->questions()->delete();
        $model->delete();

        $audit->handle('training', 'quiz_deleted', 'Quiz deleted', null, [
            'course_id' => $course,
            'quiz_id' => $quiz,
            'title' => $title,
        ]);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['data' => ['ok' => true]]);
    }

    /**
     * Back-compat: upsert the first quiz (or create one) for a course.
     */
    public function upsertQuiz(Request $request, int $course): JsonResponse
    {
        Course::query()->findOrFail($course);
        $data = $this->validatedQuizPayload($request, creating: true);
        $existing = Quiz::query()->where('course_id', $course)->orderBy('sort_order')->orderBy('id')->first();
        $quiz = $this->persistQuiz($course, $existing, $data);

        PublishLive::org([LiveTopics::TRAINING_CAMPAIGNS, LiveTopics::TRAINING, LiveTopics::REPORTS_DETAILED]);

        return response()->json(['data' => $quiz->load('questions')]);
    }

    public function myAssignments(Request $request): JsonResponse
    {
        app(ResolveActiveOrgUser::class)->assertOrgUserAccessAllowed($request->user());

        $orgUserId = $this->ownedOrgUserId($request);
        if ($orgUserId === null) {
            return response()->json(['data' => []]);
        }
        $courseId = $request->integer('course_id') ?: null;

        $query = Enrollment::query()
            ->with(['course.lessons', 'course.quizzes.questions', 'lessonProgress', 'orgUser', 'assignments.campaign'])
            ->where('org_user_id', $orgUserId)
            ->latest();

        if ($courseId) {
            $query->where('course_id', $courseId);
        }

        $enrollments = $query->get();
        $access = app(ResolveEnrollmentAccess::class);
        $enrollments->each(function (Enrollment $enrollment) use ($access): void {
            $enrollment->setAttribute('availability', $access->handle($enrollment)->value);
            $enrollment->makeHidden('assignments');
        });

        return response()->json(['data' => $enrollments]);
    }

    /**
     * Uses the longer of the player-reported and configured duration so a client cannot shorten the media.
     *
     * @param  array{media_duration_seconds?: float|int|string|null}  $data
     */
    private function timedMediaDuration(array $data, Lesson $lesson): ?float
    {
        $reported = (float) ($data['media_duration_seconds'] ?? 0);
        $configured = (float) ($lesson->duration_seconds ?? 0);
        $duration = max($reported, $configured);

        return $duration > 0 ? $duration : null;
    }

    private function playbackReachedEnd(bool $ended, int $watched, ?float $duration): bool
    {
        if ($ended) {
            return true;
        }

        return $duration !== null && $watched >= $duration - min(2.0, $duration / 2);
    }

    private function abortWithoutLearnerProfile(): never
    {
        abort(response()->json([
            'message' => 'No assigned training found for this account yet.',
        ], 403));
    }

    private function ownedOrgUserId(Request $request): ?int
    {
        return app(ResolveActiveOrgUser::class)->idForUser($request->user());
    }

    private function assertEnrollmentAvailable(Enrollment $enrollment): void
    {
        $message = app(ResolveEnrollmentAccess::class)->handle($enrollment)->message();
        if ($message !== null) {
            abort(response()->json(['message' => $message], 403));
        }
    }

    private function ownedEnrollment(Request $request, int $enrollmentId): Enrollment
    {
        $orgUserId = $this->ownedOrgUserId($request);
        if ($orgUserId === null) {
            $this->abortWithoutLearnerProfile();
        }

        $enrollment = Enrollment::query()
            ->whereKey($enrollmentId)
            ->where('org_user_id', $orgUserId)
            ->first();

        abort_unless($enrollment !== null, 404);

        return $enrollment;
    }

    private function enrollmentQuery(Request $request)
    {
        $query = Enrollment::query()
            ->with(['course.lessons', 'course.quizzes', 'orgUser', 'lessonProgress'])
            ->latest();

        if ($request->filled('course_id')) {
            $query->where('course_id', (int) $request->input('course_id'));
        }
        if ($request->filled('org_user_id')) {
            $query->where('org_user_id', (int) $request->input('org_user_id'));
        }
        if ($request->filled('email')) {
            $email = (string) $request->input('email');
            $query->whereHas('orgUser', fn ($q) => $q->where('email', $email));
        }
        if ($request->filled('group_id')) {
            $groupId = (int) $request->input('group_id');
            $query->whereHas('orgUser.groups', fn ($q) => $q->where('groups.id', $groupId));
        }
        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('q')) {
            $like = ListQuery::likePattern(trim((string) $request->input('q')));
            $query->where(function ($builder) use ($like): void {
                $builder->whereHas('orgUser', function ($t) use ($like): void {
                    $t->where('email', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like);
                })->orWhereHas('course', function ($c) use ($like): void {
                    $c->where('title', 'like', $like);
                });
            });
        }
        ListQuery::applyLikeFilters($query, $request, [
            'learner' => 'orgUser.email',
            'course' => 'course.title',
        ]);

        return $query;
    }

    /**
     * quiz_passed is null when there is no attempt to judge. For courses with only optional quizzes it
     * reflects the latest attempt, so a low score is never reported as a pass.
     *
     * @return array<string, mixed>
     */
    private function serializeEnrollment(Enrollment $enrollment): array
    {
        $enrollment->loadMissing(['course.quizzes']);
        $required = $enrollment->course?->quizzes->where('is_required', true)->values() ?? collect();
        $hasRequiredQuiz = $required->isNotEmpty();
        $quizPassed = null;
        $latestScore = null;

        if (! $hasRequiredQuiz) {
            $optionalQuiz = $enrollment->course?->quizzes->first();
            if ($optionalQuiz) {
                $latestAttempt = QuizAttempt::query()
                    ->where('quiz_id', $optionalQuiz->id)
                    ->where('org_user_id', $enrollment->org_user_id)
                    ->latest()
                    ->first();
                $latestScore = $latestAttempt?->score;
                $quizPassed = $latestAttempt?->passed;
            }
        } else {
            $quizPassed = true;
            foreach ($required as $quiz) {
                $attempt = QuizAttempt::query()
                    ->where('quiz_id', $quiz->id)
                    ->where('org_user_id', $enrollment->org_user_id)
                    ->latest()
                    ->first();
                if ($latestScore === null && $attempt) {
                    $latestScore = $attempt->score;
                }
                $passed = QuizAttempt::query()
                    ->where('quiz_id', $quiz->id)
                    ->where('org_user_id', $enrollment->org_user_id)
                    ->where('passed', true)
                    ->exists();
                if (! $passed) {
                    $quizPassed = false;
                }
            }
        }

        return array_merge($enrollment->toArray(), [
            'quiz_required' => $hasRequiredQuiz,
            'quiz_passed' => $quizPassed,
            'quiz_score' => $latestScore,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedQuizPayload(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'pass_score' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'is_required' => ['sometimes', 'boolean'],
            'time_limit_seconds' => ['nullable', 'integer', 'min:30', 'max:86400'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'questions' => [$creating ? 'required' : 'sometimes', 'array', 'min:1'],
            'questions.*.type' => ['sometimes', 'in:mcq,essay'],
            'questions.*.prompt' => ['required', 'string'],
            'questions.*.options' => ['nullable', 'array'],
            'questions.*.correct_index' => ['nullable', 'integer', 'min:0'],
        ]);

        if (array_key_exists('questions', $data)) {
            foreach ($data['questions'] as $index => $question) {
                $type = $question['type'] ?? QuizQuestion::TYPE_MCQ;
                if ($type === QuizQuestion::TYPE_ESSAY) {
                    $data['questions'][$index]['options'] = null;
                    $data['questions'][$index]['correct_index'] = null;

                    continue;
                }
                $options = array_values(array_filter(
                    array_map(
                        static fn ($option) => is_string($option) ? trim($option) : '',
                        $question['options'] ?? [],
                    ),
                    static fn (string $option) => $option !== '',
                ));
                if (count($options) < 2) {
                    abort(422, "Question #{$index} must include at least 2 options.");
                }
                $correct = (int) ($question['correct_index'] ?? 0);
                if ($correct < 0 || $correct >= count($options)) {
                    abort(422, "Question #{$index} has an invalid correct_index.");
                }
                $data['questions'][$index]['type'] = QuizQuestion::TYPE_MCQ;
                $data['questions'][$index]['options'] = $options;
                $data['questions'][$index]['correct_index'] = $correct;
            }
        }

        if ($request->has('is_required')) {
            $data['is_required'] = $request->boolean('is_required');
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistQuiz(int $courseId, ?Quiz $quiz, array $data): Quiz
    {
        if ($quiz === null) {
            $nextOrder = (int) (Quiz::query()->where('course_id', $courseId)->max('sort_order') ?? -1) + 1;
            $quiz = Quiz::query()->create([
                'course_id' => $courseId,
                'title' => $data['title'],
                'pass_score' => $data['pass_score'] ?? 70,
                'is_required' => $data['is_required'] ?? true,
                'time_limit_seconds' => $data['time_limit_seconds'] ?? null,
                'sort_order' => $data['sort_order'] ?? $nextOrder,
            ]);
        } else {
            $quiz->fill([
                'title' => $data['title'] ?? $quiz->title,
                'pass_score' => $data['pass_score'] ?? $quiz->pass_score,
                'is_required' => array_key_exists('is_required', $data) ? $data['is_required'] : $quiz->is_required,
                'time_limit_seconds' => array_key_exists('time_limit_seconds', $data)
                    ? $data['time_limit_seconds']
                    : $quiz->time_limit_seconds,
                'sort_order' => $data['sort_order'] ?? $quiz->sort_order,
            ])->save();
        }

        if (array_key_exists('questions', $data)) {
            $quiz->questions()->delete();
            foreach ($data['questions'] as $question) {
                QuizQuestion::query()->create([
                    'quiz_id' => $quiz->id,
                    'type' => $question['type'] ?? QuizQuestion::TYPE_MCQ,
                    'prompt' => $question['prompt'],
                    'options' => $question['options'] ?? null,
                    'correct_index' => $question['correct_index'] ?? null,
                ]);
            }
        }

        return $quiz->fresh(['questions']) ?? $quiz;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function enrollmentRows(Request $request): array
    {
        return $this->enrollmentQuery($request)
            ->get()
            ->map(fn (Enrollment $enrollment) => $this->serializeEnrollment($enrollment))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private const UPLOAD_MIMETYPES = [
        'video/mp4',
        'video/webm',
        'video/quicktime',
        'video/x-matroska',
        'audio/mpeg',
        'audio/wav',
        'audio/x-wav',
        'audio/mp4',
        'audio/ogg',
        'application/pdf',
        'text/plain',
        'text/markdown',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    /** @var array<string, list<string>> */
    private const UPLOAD_MIMES_BY_TYPE = [
        'video' => [
            'video/mp4',
            'video/webm',
            'video/quicktime',
            'video/x-matroska',
        ],
        'audio' => [
            'audio/mpeg',
            'audio/wav',
            'audio/x-wav',
            'audio/mp4',
            'audio/ogg',
        ],
        'document' => [
            'application/pdf',
            'text/plain',
            'text/markdown',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ],
    ];

    private function validatedLesson(Request $request, bool $creating): array
    {
        $data = $request->validate([
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'content_type' => [$creating ? 'required' : 'sometimes', 'in:text,video,audio,document,pdf'],
            'body' => ['nullable', 'string'],
            'media_url' => ['nullable', 'string', 'max:2048'],
            'media_disk_path' => ['nullable', 'string', 'max:512'],
            'media_mime' => ['nullable', 'string', 'max:120'],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'sort_order' => ['sometimes', 'integer', 'min:1'],
        ]);

        if (($data['content_type'] ?? null) === 'pdf') {
            $data['content_type'] = 'document';
        }

        if (array_key_exists('media_disk_path', $data) && filled($data['media_disk_path'])) {
            $data['media_disk_path'] = AssertTenantStoragePath::handle(
                (string) $data['media_disk_path'],
                'training',
                $this->trainingDisk(),
                mustExist: true,
                attribute: 'media_disk_path',
            );
        }

        // Size is measured on the disk. Any media_size sent by the client is ignored.
        if (array_key_exists('media_disk_path', $data)) {
            $data['media_size'] = $this->serverMediaSize($data['media_disk_path']);
        }

        $type = $data['content_type'] ?? 'text';
        if ($type === 'text' && $creating && blank($data['body'] ?? null)) {
            $data['body'] = '';
        }

        return $data;
    }

    private function assertUploadMimeMatchesContentType(string $contentType, string $mime): void
    {
        $allowed = self::UPLOAD_MIMES_BY_TYPE[$contentType] ?? [];
        if ($mime === '' || ! in_array($mime, $allowed, true)) {
            throw ValidationException::withMessages([
                'file' => ['The uploaded file type does not match the selected content type.'],
            ]);
        }
    }

    private function trainingDisk(): string
    {
        return (string) config('filesystems.training_disk', 'local');
    }

    private function serverMediaSize(?string $path): ?int
    {
        return filled($path) ? (int) Storage::disk($this->trainingDisk())->size($path) : null;
    }

    private function recordLessonMedia(StorageLedger $ledger, Lesson $lesson): void
    {
        if (! filled($lesson->media_disk_path)) {
            return;
        }

        $ledger->record(
            (string) tenant('id'),
            $this->trainingDisk(),
            (string) $lesson->media_disk_path,
            StorageSource::TrainingMedia,
            $lesson,
            null,
            $lesson->media_mime,
        );
    }

    /**
     * Deletes lesson media from the disk and the ledger, unless another lesson still points at the same file.
     */
    private function releaseLessonMedia(StorageLedger $ledger, string $path, ?int $exceptLessonId = null): void
    {
        $stillReferenced = Lesson::query()
            ->where('media_disk_path', $path)
            ->when($exceptLessonId !== null, fn ($query) => $query->whereKeyNot($exceptLessonId))
            ->exists();

        if ($stillReferenced) {
            return;
        }

        Storage::disk($this->trainingDisk())->delete($path);
        $ledger->forget((string) tenant('id'), $this->trainingDisk(), $path);
    }

    private function streamTrainingFile(Lesson $model): BinaryFileResponse|StreamedResponse
    {
        $path = AssertTenantStoragePath::handle(
            (string) $model->media_disk_path,
            'training',
            $this->trainingDisk(),
            mustExist: true,
            attribute: 'media_disk_path',
        );
        $filename = basename($path);
        $headers = [
            'Content-Type' => $model->media_mime ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Accept-Ranges' => 'bytes',
        ];

        $disk = Storage::disk($this->trainingDisk());

        try {
            $fullPath = $disk->path($path);
            if (is_file($fullPath)) {
                return response()->file($fullPath, $headers);
            }
        } catch (\Throwable) {
            // Remote disks may not expose a local path; fall back below.
        }

        return $disk->response($path, $filename, $headers);
    }
}
