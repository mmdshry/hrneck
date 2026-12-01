<?php

namespace App\Http\Controllers\Api\V1\Org;

use App\Domains\Audit\Actions\LogOrgActivity;
use App\Domains\Checklists\Actions\AssignAutoChecklistPacks;
use App\Domains\IdentityAccess\Actions\AttachAccountRolesToOrgUsers;
use App\Domains\IdentityAccess\Actions\ManageOrgRole;
use App\Domains\IdentityAccess\Actions\OrgRoleChangeGuard;
use App\Domains\IdentityAccess\Actions\ProvisionOrgUserPair;
use App\Domains\IdentityAccess\Actions\SyncOrgUserRoles;
use App\Domains\IdentityAccess\Support\OrgPermissionCatalog;
use App\Domains\Realtime\Support\LiveTopics;
use App\Domains\Realtime\Support\PublishLive;
use App\Domains\Subscriptions\Support\TenantEntitlements;
use App\Domains\UsersGroups\Actions\RecalculateOrgUserRisk;
use App\Domains\UsersGroups\Models\Department;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Domains\UsersGroups\Support\OrgUserProfileFields;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\Role;
use App\Models\User;
use App\Support\ApiPagination;
use App\Support\AppLocale;
use App\Support\ListQuery;
use App\Support\MajorCities;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class OrgUserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = OrgUser::query()->with(['groups', 'manager:id,email,first_name,last_name']);

        if (! $request->boolean('include_inactive') && ! $request->filled('status')) {
            $query->where('status', 'active');
        }

        ListQuery::applySearch($query, $request, [
            'email',
            'first_name',
            'last_name',
            'department',
            'job_title',
            'org_user_number',
            'location',
            'phone',
        ]);
        ListQuery::applyLikeFilters($query, $request, [
            'email' => 'email',
            'name' => 'first_name',
            'first_name' => 'first_name',
            'last_name' => 'last_name',
            'department' => 'department',
            'job_title' => 'job_title',
            'org_user_number' => 'org_user_number',
            'location' => 'location',
            'phone' => 'phone',
        ]);
        ListQuery::applyExactFilters($query, $request, [
            'status' => 'status',
            'risk_score' => 'risk_score',
            'risk_tier' => 'risk_tier',
            'department_id' => 'department_id',
            'employment_type' => 'employment_type',
            'manager_org_user_id' => 'manager_org_user_id',
        ]);
        ListQuery::applySort($query, $request, [
            'email' => 'email',
            'department' => 'department',
            'status' => 'status',
            'risk_score' => 'risk_score',
            'risk_tier' => 'risk_tier',
            'job_title' => 'job_title',
            'hire_date' => 'hire_date',
            'org_user_number' => 'org_user_number',
        ], 'id', 'desc');

        $rows = $query->paginate(ApiPagination::perPage($request, max: 500));
        $this->attachAccountRoles(collect($rows->items()));

        return response()->json([
            'data' => collect($rows->items())->values(),
            'meta' => ApiPagination::meta($rows),
        ]);
    }

    public function show(int $orgUser): JsonResponse
    {
        $model = OrgUser::query()
            ->with(['groups', 'manager:id,email,first_name,last_name'])
            ->findOrFail($orgUser);
        $this->attachAccountRoles(collect([$model]));

        return response()->json(['data' => $model]);
    }

    public function store(
        Request $request,
        LogOrgActivity $audit,
        AssignAutoChecklistPacks $autoAssign,
        ProvisionOrgUserPair $provision,
        RecalculateOrgUserRisk $recalculateRisk,
        TenantEntitlements $entitlements,
        OrgRoleChangeGuard $guard,
        SyncOrgUserRoles $syncRoles,
    ): JsonResponse {
        $data = $request->validate(array_merge($this->writeRules(), [
            'password' => ['nullable', 'string', Password::defaults()],
            'roles' => ['sometimes', 'array', 'min:1'],
            'roles.*' => ['string', 'max:80'],
        ]));
        $roles = $data['roles'] ?? null;
        unset($data['roles']);
        $data = $this->normalizeWritableProfile($data);

        $departmentFields = $this->resolveDepartmentFields(
            array_key_exists('department_id', $data) ? $data['department_id'] : null,
            array_key_exists('department', $data) ? $data['department'] : null,
            array_key_exists('department_id', $data),
            array_key_exists('department', $data),
        );

        $tenantId = (string) tenant('id');
        $email = $provision->normalizeEmail($data['email']);
        $password = isset($data['password']) ? (string) $data['password'] : null;
        unset($data['password']);

        // Checked before the user is created so a rejected request leaves no orphan user row.
        if ($password !== null && $provision->findOrgUserByEmail($email, $tenantId) !== null) {
            throw ValidationException::withMessages([
                'email' => ['A login already exists for this org_user in this organization. Create the org_user without a password, then set it from the org_user list.'],
            ]);
        }

        if ($roles !== null) {
            $this->assertCanAssignAccountRoles($request->user(), $tenantId, $email, $roles, $provision, $guard);
        }

        $profile = $this->extractProfileAttributes($data);
        $this->assertManagerNotSelf(null, $profile['manager_org_user_id'] ?? null);
        $entitlements->assertCanAddUsers((string) tenant('id'));

        $orgUser = OrgUser::query()->create(array_merge([
            'email' => $email,
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'department_id' => $departmentFields['department_id'],
            'department' => $departmentFields['department'],
            'status' => 'active',
            'joined_via' => 'manual',
        ], $profile));

        $orgUser = $recalculateRisk->handle($orgUser, force: true);

        $pair = $provision->ensureUserForOrgUser($orgUser, $tenantId, queueInvite: true, password: $password);

        if ($roles !== null) {
            $syncRoles->handle($pair['user'], $tenantId, $roles);
        }

        $autoAssigned = $autoAssign->handle($orgUser, $request->user()?->id);

        $audit->handle('org_users', 'created', 'User created', $orgUser, [
            'email' => $orgUser->email,
            'auto_assigned_instance_count' => $autoAssigned,
            'login_invited' => $pair['invited'],
            'login_password_set' => $password !== null,
        ]);

        $orgUser->load(['groups', 'manager:id,email,first_name,last_name']);
        // The new record is linked to its sign-in account above, so its roles are read after that link.
        $this->attachAccountRoles(collect([$orgUser->refresh()]));
        $this->publishOrgUserLive();

        return response()->json([
            'data' => $orgUser,
            'meta' => [
                'auto_assigned_instance_count' => $autoAssigned,
                'login_invited' => $pair['invited'],
            ],
        ], 201);
    }

    public function update(
        Request $request,
        int $orgUser,
        LogOrgActivity $audit,
        ProvisionOrgUserPair $provision,
        OrgRoleChangeGuard $guard,
    ): JsonResponse {
        $orgUser = OrgUser::query()->findOrFail($orgUser);
        $tenantId = (string) tenant('id');
        $this->assertCanManageLinkedAccount($request, $orgUser, $guard, $tenantId);

        $data = $request->validate($this->writeRules(forUpdate: true, orgUserId: $orgUser->id, currentLocation: $orgUser->location));
        $data = $this->normalizeWritableProfile($data);

        $before = $orgUser->only([
            'email',
            'first_name',
            'last_name',
            'department',
            'department_id',
            'status',
            'job_title',
            'manager_org_user_id',
            'hire_date',
            'org_user_number',
            'phone',
            'location',
            'employment_type',
            'risk_score',
            'risk_tier',
            'external_id',
        ]);

        if (array_key_exists('department_id', $data) || array_key_exists('department', $data)) {
            $departmentFields = $this->resolveDepartmentFields(
                array_key_exists('department_id', $data) ? $data['department_id'] : null,
                array_key_exists('department', $data) ? $data['department'] : null,
                array_key_exists('department_id', $data),
                array_key_exists('department', $data),
            );
            $data['department_id'] = $departmentFields['department_id'];
            $data['department'] = $departmentFields['department'];
        }

        if (array_key_exists('email', $data)) {
            $data['email'] = $provision->normalizeEmail($data['email']);
            $provision->syncUserEmailFromOrgUser($tenantId, (string) $before['email'], $data['email']);
        }

        $profile = $this->extractProfileAttributes($data);
        $this->assertManagerNotSelf($orgUser->id, $profile['manager_org_user_id'] ?? ($data['manager_org_user_id'] ?? $orgUser->manager_org_user_id));

        unset(
            $data['joined_via'],
            $data['user_id'],
            $data['risk_source'],
            $data['risk_score'],
            $data['risk_tier'],
            $data['risk_updated_at'],
            $data['last_training_completed_at'],
        );

        $orgUser->fill(array_merge($data, $profile))->save();

        if (array_key_exists('department_id', $data) || array_key_exists('department', $data)) {
            $provision->syncUserDepartmentFromOrgUser($orgUser, $tenantId);
        }

        if (($data['status'] ?? null) === 'inactive' && $before['status'] !== 'inactive') {
            $provision->onOrgUserDeactivated($orgUser, $tenantId);
        }

        if (($data['status'] ?? null) === 'active' && $before['status'] !== 'active') {
            $provision->ensureUserForOrgUser($orgUser, $tenantId, queueInvite: false);
        }

        $event = ($data['status'] ?? null) === 'inactive' && $before['status'] !== 'inactive'
            ? 'archived'
            : 'updated';

        $audit->handle('org_users', $event, 'User '.$event, $orgUser, [
            'before' => $before,
            'after' => $orgUser->only(array_keys($before)),
        ]);

        $orgUser->load(['groups', 'manager:id,email,first_name,last_name']);
        $this->publishOrgUserLive();

        return response()->json([
            'data' => $orgUser,
        ]);
    }

    public function destroy(
        Request $request,
        int $orgUser,
        LogOrgActivity $audit,
        ProvisionOrgUserPair $provision,
        OrgRoleChangeGuard $guard,
    ): JsonResponse {
        $orgUser = OrgUser::query()->findOrFail($orgUser);
        $tenantId = (string) tenant('id');

        /** @var User $actor */
        $actor = $request->user();
        if ($orgUser->user_id !== null && $orgUser->user_id === $actor->id) {
            abort(422, 'You cannot delete your own account.');
        }

        $account = $this->linkedAccount($orgUser);
        if ($account !== null) {
            $guard->assertCanManageOrgUser($actor, $account, $tenantId);
            $guard->assertRolesManagementRemainsForUser($tenantId, $account, []);
        }

        $snapshot = $orgUser->only(['id', 'email', 'first_name', 'last_name', 'status', 'user_id']);
        $orgUser->groups()->detach();
        $orgUser->delete();
        $provision->onOrgUserDeleted((string) $snapshot['email'], $tenantId);

        $audit->handle('org_users', 'deleted', 'User deleted', null, [
            'org_user' => $snapshot,
        ]);

        $this->publishOrgUserLive();

        return response()->json(['message' => 'Deleted']);
    }

    public function recalculateRisk(
        int $orgUser,
        RecalculateOrgUserRisk $recalculate,
        LogOrgActivity $audit,
    ): JsonResponse {
        $orgUser = OrgUser::query()->findOrFail($orgUser);
        $updated = $recalculate->handle($orgUser, force: true);

        $audit->handle('org_users', 'risk_recalculated', 'User risk recalculated', $updated, [
            'risk_score' => $updated->risk_score,
            'risk_tier' => $updated->risk_tier,
            'risk_source' => $updated->risk_source,
        ]);

        $updated->load(['groups', 'manager:id,email,first_name,last_name']);
        $this->publishOrgUserLive();

        return response()->json(['data' => $updated]);
    }

    /**
     * Admin sets the user's login password directly (no current password needed).
     * The user must sign in with it; any "must set password" invite state is cleared.
     */
    public function setPassword(
        Request $request,
        int $orgUser,
        LogOrgActivity $audit,
        ProvisionOrgUserPair $provision,
        OrgRoleChangeGuard $guard,
    ): JsonResponse {
        $orgUser = OrgUser::query()->findOrFail($orgUser);
        $data = $request->validate([
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ]);

        $tenantId = (string) tenant('id');
        $user = $orgUser->user_id !== null ? User::query()->find($orgUser->user_id) : null;

        // Each organization has its own login. An admin only ever changes the login owned by this organization,
        // even when the user was linked to another organization's login.
        if ($user === null || $user->tenant_id !== $tenantId) {
            $user = $provision->findOrgUserByEmail((string) $orgUser->email, $tenantId);
        }

        /** @var User $actor */
        $actor = $request->user();
        if ($user !== null) {
            // Checked before provisioning: provisioning a login resets the permission team context.
            $guard->assertCanManageOrgUser($actor, $user, $tenantId);
        }

        $user ??= $provision->ensureUserForOrgUser($orgUser, $tenantId, queueInvite: false)['user'];

        $user->forceFill([
            'password' => $data['password'],
            'remember_token' => Str::random(60),
            'must_set_password' => false,
        ])->save();

        $audit->handle('org_users', 'password_set', 'User password set', $orgUser, [
            'user_id' => $user->id,
            'email' => $user->email,
        ]);

        return response()->json(['message' => __('auth.password_updated')]);
    }

    /**
     * @return array<string, mixed>
     */
    private function writeRules(bool $forUpdate = false, ?int $orgUserId = null, ?string $currentLocation = null): array
    {
        $optional = $forUpdate ? ['sometimes'] : [];

        return [
            'email' => array_merge($optional, [
                $forUpdate ? 'filled' : 'required',
                'email',
                Rule::unique('org_users', 'email')->ignore($orgUserId),
            ]),
            'first_name' => array_merge($optional, ['nullable', 'string', 'max:120']),
            'last_name' => array_merge($optional, ['nullable', 'string', 'max:120']),
            'department_id' => array_merge($optional, [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    if (! Department::query()->whereKey((int) $value)->exists()) {
                        $fail('The selected department is invalid.');
                    }
                },
            ]),
            'department' => array_merge($optional, ['nullable', 'string', 'max:120']),
            'status' => array_merge($optional, ['string', Rule::in(['active', 'inactive'])]),
            'job_title' => array_merge($optional, ['nullable', 'string', 'max:120']),
            'manager_org_user_id' => array_merge($optional, [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    if (! OrgUser::query()->whereKey((int) $value)->exists()) {
                        $fail('The selected manager is invalid.');
                    }
                },
            ]),
            'hire_date' => array_merge($optional, ['nullable', 'date']),
            'org_user_number' => array_merge($optional, [
                'nullable',
                'string',
                'max:120',
                Rule::unique('org_users', 'org_user_number')->ignore($orgUserId),
            ]),
            'phone' => array_merge($optional, ['nullable', 'string', 'max:40']),
            'location' => array_merge($optional, [
                'nullable',
                'string',
                'max:120',
                function (string $attribute, mixed $value, \Closure $fail) use ($currentLocation): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    if (! is_string($value)) {
                        $fail('The selected location is invalid.');

                        return;
                    }
                    if (MajorCities::isValid($value)) {
                        return;
                    }
                    if ($currentLocation !== null && $value === $currentLocation) {
                        return;
                    }
                    $fail('The selected location is invalid. Use Country/City (e.g. United Kingdom/London).');
                },
            ]),
            'employment_type' => array_merge($optional, [
                'nullable',
                'string',
                Rule::in(OrgUserProfileFields::EMPLOYMENT_TYPES),
            ]),
            'preferred_language' => array_merge($optional, ['nullable', 'string', 'max:16']),
            'external_id' => array_merge($optional, ['nullable', 'string', 'max:120']),
            'notification_opt_out' => array_merge($optional, ['boolean']),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeWritableProfile(array $data): array
    {
        if (array_key_exists('preferred_language', $data)) {
            $raw = $data['preferred_language'];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $data['preferred_language'] = null;
            } else {
                $data['preferred_language'] = AppLocale::normalize(is_string($raw) ? $raw : null);
            }
        }

        unset($data['risk_score'], $data['risk_tier'], $data['risk_source'], $data['risk_updated_at']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function extractProfileAttributes(array $data): array
    {
        $out = [];
        foreach (OrgUserProfileFields::profileAttributeKeys() as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key];
            }
        }

        return $out;
    }

    private function assertManagerNotSelf(?int $orgUserId, mixed $managerOrgUserId): void
    {
        if ($managerOrgUserId === null || $managerOrgUserId === '') {
            return;
        }

        if ($orgUserId !== null && (int) $managerOrgUserId === (int) $orgUserId) {
            throw ValidationException::withMessages([
                'manager_org_user_id' => ['A user cannot be their own manager.'],
            ]);
        }
    }

    /**
     * @return array{department_id: int|null, department: string|null}
     */
    private function resolveDepartmentFields(
        mixed $departmentId,
        mixed $departmentName,
        bool $hasDepartmentId,
        bool $hasDepartmentName,
    ): array {
        if ($hasDepartmentId) {
            if ($departmentId === null || $departmentId === '') {
                return ['department_id' => null, 'department' => null];
            }

            $department = Department::query()->find((int) $departmentId);
            if ($department === null) {
                return ['department_id' => null, 'department' => null];
            }

            return [
                'department_id' => $department->id,
                'department' => $department->name,
            ];
        }

        if (! $hasDepartmentName) {
            return ['department_id' => null, 'department' => null];
        }

        $trimmed = trim((string) ($departmentName ?? ''));
        if ($trimmed === '') {
            return ['department_id' => null, 'department' => null];
        }

        $department = Department::query()->firstOrCreate(
            ['name' => mb_substr($trimmed, 0, 120)],
            ['is_active' => true],
        );

        return [
            'department_id' => $department->id,
            'department' => $department->name,
        ];
    }

    /**
     * Roles are assigned to the login behind a user, so the actor must manage users and must not
     * grant permissions it does not hold.
     *
     * @param  list<string>  $roles
     */
    private function assertCanAssignAccountRoles(
        ?User $actor,
        string $tenantId,
        string $email,
        array $roles,
        ProvisionOrgUserPair $provision,
        OrgRoleChangeGuard $guard,
    ): void {
        if ($actor === null || ! $actor->can(OrgPermissionCatalog::USERS_MANAGE)) {
            throw new AuthorizationException('You need permission to manage users to assign roles.');
        }

        $existing = $provision->findOrgUserByEmail($email, $tenantId);
        $currentRoles = $existing !== null ? $guard->currentRoleNames($existing, $tenantId) : [];

        if ($existing !== null) {
            $guard->assertCanManageOrgUser($actor, $existing, $tenantId);
        }

        $guard->assertCanGrantRoles($actor, $tenantId, $roles, $currentRoles);

        if ($existing !== null) {
            $guard->assertRolesManagementRemainsForUser($tenantId, $existing, $roles);
        }
    }

    /**
     * @param  Collection<int, OrgUser>  $orgUsers
     */
    private function attachAccountRoles(Collection $orgUsers): void
    {
        app(AttachAccountRolesToOrgUsers::class)->handle($orgUsers, (string) tenant('id'));
    }

    /**
     * Role names the signed-in member may assign. Permission sets stay on the roles admin API.
     */
    public function assignableRoles(Request $request, OrgRoleChangeGuard $guard, ManageOrgRole $roles): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        return response()->json([
            'data' => $guard->assignableRoles($actor, (string) tenant('id'), $roles)
                ->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'name' => $role->name,
                ])
                ->values(),
        ]);
    }

    /**
     * Sets the roles of the sign-in account linked to an org user. The route keeps the login user id.
     */
    public function syncRoles(
        Request $request,
        User $user,
        SyncOrgUserRoles $syncOrgUserRoles,
        OrgRoleChangeGuard $guard,
        LogOrgActivity $audit,
    ): UserResource {
        $data = $request->validate([
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'max:80'],
        ]);

        $tenantId = (string) tenant('id');

        /** @var User $actor */
        $actor = $request->user();
        $guard->assertCanManageOrgUser($actor, $user, $tenantId);
        $guard->assertCanGrantRoles(
            $actor,
            $tenantId,
            $data['roles'],
            $guard->currentRoleNames($user, $tenantId),
        );
        $guard->assertRolesManagementRemainsForUser($tenantId, $user, $data['roles']);

        $before = $user->roles->pluck('name')->all();
        $updated = $syncOrgUserRoles->handle($user, $tenantId, $data['roles']);

        $audit->handle('users', 'roles_synced', 'Org user roles updated', $updated, [
            'before' => $before,
            'after' => $data['roles'],
        ]);

        PublishLive::org([LiveTopics::USERS, LiveTopics::ORG_USERS]);

        return new UserResource($updated);
    }

    /**
     * The sign-in account behind a user record, when one exists.
     */
    private function linkedAccount(OrgUser $orgUser): ?User
    {
        return $orgUser->user_id !== null ? User::query()->find($orgUser->user_id) : null;
    }

    /**
     * Editing a user is limited to actors who hold every permission that the linked account already has,
     * so an HR manager cannot change an org admin.
     */
    private function assertCanManageLinkedAccount(Request $request, OrgUser $orgUser, OrgRoleChangeGuard $guard, string $tenantId): void
    {
        $account = $this->linkedAccount($orgUser);
        if ($account === null) {
            return;
        }

        /** @var User $actor */
        $actor = $request->user();
        $guard->assertCanManageOrgUser($actor, $account, $tenantId);
    }

    private function publishOrgUserLive(): void
    {
        PublishLive::metricsBundle();
        PublishLive::org([
            LiveTopics::USERS,
            LiveTopics::ORG_USERS,
            LiveTopics::DEPARTMENTS,
            LiveTopics::CHECKLIST_INSTANCES,
        ]);
    }
}
