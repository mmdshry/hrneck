<?php

namespace App\Domains\Checklists\Actions;

use App\Domains\Campaigns\Actions\ResolveCampaignAudience;
use App\Domains\Checklists\Models\ChecklistInstance;
use App\Domains\Checklists\Models\ChecklistTemplate;
use App\Domains\Checklists\Support\ResolveChecklistStaffRecipients;
use App\Domains\Notifications\Actions\CreateUserNotification;
use App\Domains\Notifications\Models\UserNotification;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\User;
use App\Support\AppLocale;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateChecklistInstances
{
    public function __construct(
        private ResolveCampaignAudience $audience,
        private LogChecklistActivity $audit,
    ) {}

    /**
     * @param  list<int|string>  $orgUserIds
     * @param  list<int|string>  $groupIds
     * @return list<ChecklistInstance>
     */
    public function handle(
        ChecklistTemplate $template,
        array $orgUserIds = [],
        array $groupIds = [],
        ?int $actorId = null,
        bool $requireCreated = true,
    ): array {
        if ($template->is_system) {
            throw ValidationException::withMessages([
                'template_id' => ['Copy a system template before assigning it to users.'],
            ]);
        }

        if ($template->current_version < 1) {
            throw ValidationException::withMessages([
                'template_id' => ['Template has no published schema version.'],
            ]);
        }

        $version = $template->latestVersion();
        if ($version === null) {
            throw ValidationException::withMessages([
                'template_id' => ['Template version missing.'],
            ]);
        }

        $resolved = array_values(array_unique(array_map('intval', $this->audience->handle($orgUserIds, $groupIds))));
        $created = [];

        DB::transaction(function () use ($template, $version, $resolved, $actorId, &$created) {
            if ($resolved === []) {
                return;
            }

            $openOrgUserIds = ChecklistInstance::query()
                ->where('template_id', $template->id)
                ->whereIn('org_user_id', $resolved)
                ->whereIn('status', [
                    ChecklistInstance::STATUS_NOT_STARTED,
                    ChecklistInstance::STATUS_IN_PROGRESS,
                ])
                ->pluck('org_user_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $openSet = array_fill_keys($openOrgUserIds, true);

            $orgUsers = OrgUser::query()
                ->whereIn('id', $resolved)
                ->get()
                ->keyBy(fn (OrgUser $orgUser): int => (int) $orgUser->id);
            $prefill = app(PrefillChecklistInstanceFromOrgUser::class);

            foreach ($resolved as $orgUserId) {
                if (isset($openSet[$orgUserId])) {
                    continue;
                }

                $orgUser = $orgUsers->get($orgUserId);
                if ($orgUser === null) {
                    continue;
                }

                $instance = ChecklistInstance::query()->create([
                    'template_id' => $template->id,
                    'template_version_id' => $version->id,
                    'org_user_id' => $orgUserId,
                    'title' => $template->name,
                    'status' => ChecklistInstance::STATUS_NOT_STARTED,
                    'schema_snapshot' => $version->schema_json,
                    'progress_pct' => 0,
                    'assigned_by' => $actorId,
                ]);

                $this->audit->handle(
                    'instance_created',
                    'Checklist instance created for user',
                    $instance,
                    [
                        'template_id' => $template->id,
                        'org_user_id' => $orgUserId,
                        'version' => $version->version,
                    ],
                    $actorId,
                );

                $instance = $prefill->handle($instance, $orgUser);
                $created[] = $instance;
            }
        });

        if ($created === []) {
            if ($requireCreated) {
                throw ValidationException::withMessages([
                    'org_user_ids' => ['No new instances created. Users may already have an open checklist for this template.'],
                ]);
            }

            return [];
        }

        $recipientIds = app(ResolveChecklistStaffRecipients::class)->handle($actorId);
        $notify = app(CreateUserNotification::class);
        $usersById = User::query()
            ->whereIn('id', $recipientIds)
            ->get(['id', 'locale'])
            ->keyBy('id');
        foreach ($recipientIds as $recipientId) {
            $matched = $usersById->get($recipientId);
            $locale = AppLocale::normalize(is_string($matched?->locale) ? $matched->locale : null);
            $notify->handle(
                $recipientId,
                UserNotification::TYPE_CHECKLIST_ASSIGNED,
                __('notifications.checklist_assigned_title', [], $locale),
                $template->name,
                [
                    'link' => '/org/checklists/instances',
                    'entity_id' => $template->id,
                    'template_id' => $template->id,
                ],
            );
        }

        PublishLive::org([
            LiveTopics::CHECKLIST_INSTANCES,
            LiveTopics::REPORTS_DETAILED,
        ]);

        return $created;
    }
}
