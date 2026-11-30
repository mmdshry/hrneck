<?php

namespace App\Domains\Tenancy\Actions;

use App\Domains\IdentityAccess\Actions\ProvisionEmployeePair;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Support\ActiveOrgTenant;
use App\Support\FilamentTenant;
use App\Support\StaffTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Facades\Tenancy;

class DeleteTenant
{
    /**
     * Permanently remove an organization: its database, exclusive logins, central rows, and files.
     * Users who still belong to another organization keep that account.
     */
    public function handle(Tenant $tenant): void
    {
        $previousTeam = getPermissionsTeamId();

        try {
            $this->delete($tenant);
        } finally {
            setPermissionsTeamId($previousTeam);
        }
    }

    private function delete(Tenant $tenant): void
    {
        $tenantId = (string) $tenant->getTenantKey();

        if (tenancy()->initialized) {
            Tenancy::end();
        }

        $this->clearMatchingSessions($tenantId);

        $users = $this->relatedUsers($tenantId)
            ->reject(fn (User $user): bool => $user->isPlatformStaff());
        $exclusive = $users->reject(fn (User $user): bool => $this->keepsAnotherOrganization($user, $tenantId))->values();
        $shared = $users->filter(fn (User $user): bool => $this->keepsAnotherOrganization($user, $tenantId))->values();

        $this->writeAudit($tenant, $exclusive->count(), $shared->count());

        $memberships = app(ProvisionEmployeePair::class);
        foreach ($shared as $user) {
            $memberships->removeMembershipKeepingOthers($user, $tenantId);
        }

        $this->deleteAssistantConversations($tenantId);
        $this->deleteExclusiveUsers($exclusive);
        $this->deleteTeamAccess($tenantId);
        $this->deletePrefixedTokens($tenantId);
        $this->deleteFiles($tenantId);
        $this->dropDatabase($tenant);

        // Stancl's TenantDeleted listener drops the database without IF EXISTS.
        // The database is already gone, so the row delete stays on the central connection
        // and still runs the foreign-key cascades.
        Tenant::withoutEvents(function () use ($tenant): void {
            $tenant->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function clearMatchingSessions(string $tenantId): void
    {
        if (! app()->bound('session')) {
            return;
        }

        $session = session();

        foreach ([FilamentTenant::SESSION_KEY, StaffTenant::SESSION_KEY, ActiveOrgTenant::SESSION_KEY] as $key) {
            if ($session->get($key) === $tenantId) {
                $session->forget($key);
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function relatedUsers(string $tenantId): Collection
    {
        $memberIds = TenantMembership::query()
            ->where('tenant_id', $tenantId)
            ->pluck('user_id');

        return User::query()
            ->where(function ($query) use ($tenantId, $memberIds): void {
                $query->where('tenant_id', $tenantId);

                if ($memberIds->isNotEmpty()) {
                    $query->orWhereIn('id', $memberIds);
                }
            })
            ->get();
    }

    private function keepsAnotherOrganization(User $user, string $tenantId): bool
    {
        return $user->memberships()->active()->where('tenant_id', '!=', $tenantId)->exists();
    }

    private function writeAudit(Tenant $tenant, int $deletedUsers, int $reassignedUsers): void
    {
        $actor = auth()->user();
        $properties = [
            'source' => 'platform_staff',
            'tenant_id' => $tenant->id,
            'name' => $tenant->name,
            'deleted_users' => $deletedUsers,
            'reassigned_users' => $reassignedUsers,
        ];

        if ($actor instanceof User) {
            $properties['causer_email'] = $actor->email;
            $properties['causer_name'] = $actor->name;
        }

        $activity = new Activity;
        $activity->setConnection($this->centralConnection());
        $activity->forceFill([
            'log_name' => 'tenancy',
            'description' => 'Organization deleted',
            'event' => 'tenant_deleted',
            'causer_type' => $actor instanceof User ? $actor->getMorphClass() : null,
            'causer_id' => $actor instanceof User ? $actor->getKey() : null,
            'properties' => $properties,
        ])->save();
    }

    private function deleteAssistantConversations(string $tenantId): void
    {
        DB::connection($this->centralConnection())
            ->table('assistant_conversations')
            ->where('tenant_id', $tenantId)
            ->delete();
    }

    /**
     * @param  Collection<int, User>  $users
     */
    private function deleteExclusiveUsers(Collection $users): void
    {
        if ($users->isEmpty()) {
            return;
        }

        $ids = $users->map(fn (User $user): int => (int) $user->getKey())->all();
        $central = DB::connection($this->centralConnection());
        $modelType = (new User)->getMorphClass();

        $central->table('sessions')->whereIn('user_id', $ids)->delete();
        $central->table('personal_access_tokens')
            ->where('tokenable_type', $modelType)
            ->whereIn('tokenable_id', $ids)
            ->delete();

        foreach (['model_has_roles', 'model_has_permissions'] as $table) {
            $central->table((string) config('permission.table_names.'.$table))
                ->where('model_type', $modelType)
                ->whereIn('model_id', $ids)
                ->delete();
        }

        $emails = $users->map(fn (User $user): string => $user->getEmailForPasswordReset())->all();

        $central->table('password_reset_tokens')->whereIn('email', $emails)->delete();
        $central->table('employee_invite_tokens')->whereIn('email', $emails)->delete();

        User::query()->whereIn('id', $ids)->delete();
    }

    private function deleteTeamAccess(string $tenantId): void
    {
        $central = DB::connection($this->centralConnection());
        $teamKey = (string) config('permission.column_names.team_foreign_key');
        $roles = (string) config('permission.table_names.roles');
        $roleIds = $central->table($roles)->where($teamKey, $tenantId)->pluck('id');

        $central->table((string) config('permission.table_names.model_has_permissions'))
            ->where($teamKey, $tenantId)
            ->delete();
        $central->table((string) config('permission.table_names.model_has_roles'))
            ->where($teamKey, $tenantId)
            ->delete();

        if ($roleIds->isNotEmpty()) {
            $central->table((string) config('permission.table_names.model_has_roles'))
                ->whereIn('role_id', $roleIds)
                ->delete();
            $central->table($roles)->whereIn('id', $roleIds)->delete();
        }
    }

    private function deletePrefixedTokens(string $tenantId): void
    {
        $like = addcslashes($tenantId, '%_').'|%';
        $central = DB::connection($this->centralConnection());

        $central->table('password_reset_tokens')->where('email', 'like', $like)->delete();
        $central->table('employee_invite_tokens')->where('email', 'like', $like)->delete();
    }

    private function deleteFiles(string $tenantId): void
    {
        foreach (['local', 'public'] as $disk) {
            Storage::disk($disk)->deleteDirectory('tenants/'.$tenantId);
        }

        $suffix = (string) config('tenancy.filesystem.suffix_base').$tenantId;
        $root = storage_path($suffix);
        if (is_dir($root)) {
            File::deleteDirectory($root);
        }
    }

    private function dropDatabase(Tenant $tenant): void
    {
        $name = $tenant->database()->getName();
        // Slugs are alpha-dash, so the generated name can contain hyphens. Reject anything else.
        if (! is_string($name) || preg_match('/\A[A-Za-z0-9_-]+\z/', $name) !== 1) {
            throw new \RuntimeException('Refusing to drop a tenant database with an unexpected name.');
        }

        DB::connection($this->centralConnection())->statement("DROP DATABASE IF EXISTS `{$name}`");
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection');
    }
}
