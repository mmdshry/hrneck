<?php

namespace App\Domains\Campaigns\Actions;

use App\Domains\Campaigns\Models\Campaign;
use App\Domains\UsersGroups\Models\OrgUser;
use Illuminate\Validation\ValidationException;

class ScheduleTrainingLaunch
{
    public function __construct(private CreateTrainingAssignments $assignments) {}

    /**
     * Holds a training campaign until its start time. The audience is stored on the campaign so the
     * scheduler can launch it later, and each learner gets their enrollment now so the training shows
     * as locked until it starts.
     *
     * @param  list<int>  $orgUserIds
     * @param  list<int>  $groupIds
     */
    public function handle(Campaign $campaign, array $orgUserIds, array $groupIds): Campaign
    {
        $groupIds = array_map(intval(...), $groupIds);

        $courses = $campaign->courses()->get();
        if ($courses->isEmpty()) {
            throw ValidationException::withMessages([
                'course_ids' => ['Add at least one course to this campaign before scheduling it.'],
            ]);
        }

        $campaign->forceFill([
            'status' => 'scheduled',
            'launch_audience' => [
                'org_user_ids' => array_map(intval(...), $orgUserIds),
                'group_ids' => $groupIds,
            ],
        ])->save();

        $orgUsers = OrgUser::query()->with('groups')->whereIn('id', $orgUserIds)->get();
        foreach ($orgUsers as $orgUser) {
            $this->assignments->handle($campaign, $courses, $orgUser, $groupIds);
        }

        return $campaign;
    }
}
