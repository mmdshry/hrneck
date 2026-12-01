<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Domains\Audit\Actions\LogOrgActivity;
use App\Domains\IdentityAccess\Actions\ManageAvatar;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrgUserAvatarController extends Controller
{
    public function show(int $orgUser, ManageAvatar $avatars): StreamedResponse
    {
        $model = OrgUser::query()->findOrFail($orgUser);

        return $avatars->stream($model->avatar_path);
    }

    public function store(Request $request, int $orgUser, ManageAvatar $avatars, LogOrgActivity $audit): JsonResponse
    {
        $model = OrgUser::query()->findOrFail($orgUser);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:2048', 'mimetypes:image/png,image/jpeg,image/webp,image/jpg'],
        ]);

        $result = $avatars->uploadForOrgUser($model, $data['file']);
        $fresh = $result['org_user'] ?? $model->fresh();

        $audit->handle('org_users', 'avatar_uploaded', 'User avatar uploaded', $fresh, [
            'avatar_path' => $result['path'],
        ]);

        PublishLive::org([LiveTopics::ORG_USERS, LiveTopics::USERS, LiveTopics::REPORTS_DETAILED]);

        return response()->json([
            'data' => $this->payload($fresh),
        ]);
    }

    public function destroy(int $orgUser, ManageAvatar $avatars, LogOrgActivity $audit): JsonResponse
    {
        $model = OrgUser::query()->findOrFail($orgUser);
        $result = $avatars->clearForOrgUser($model);
        $fresh = $result['org_user'] ?? $model->fresh();

        $audit->handle('org_users', 'avatar_removed', 'User avatar removed', $fresh, []);

        PublishLive::org([LiveTopics::ORG_USERS, LiveTopics::USERS, LiveTopics::REPORTS_DETAILED]);

        return response()->json([
            'data' => $this->payload($fresh),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(?OrgUser $orgUser): array
    {
        abort_unless($orgUser !== null, 404);
        $data = $orgUser->toArray();
        $data['avatar_url'] = filled($orgUser->avatar_path)
            ? '/api/v1/org/users/'.$orgUser->id.'/avatar'
            : null;

        return $data;
    }
}
