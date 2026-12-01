<?php

namespace App\Domains\IdentityAccess\Actions;

use App\Domains\IdentityAccess\Support\AvatarStorage;
use App\Domains\Subscriptions\Support\StorageQuota;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Images\ConvertUploadedImageToWebp;
use App\Support\Storage\StorageLedger;
use App\Support\Storage\StorageSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Facades\Tenancy;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManageAvatar
{
    public function __construct(
        private readonly ConvertUploadedImageToWebp $toWebp,
        private readonly StorageQuota $quota,
        private readonly StorageLedger $ledger,
    ) {}

    /**
     * @return array{path: string, user: User|null, org_user: OrgUser|null}
     */
    public function uploadForUser(User $user, UploadedFile $file): array
    {
        $this->assertRasterImage($file);
        $tenantId = $user->resolvedActiveTenantId() ?? $user->tenant_id;
        $path = $this->storeConverted($file, $tenantId, $user);

        $previous = $user->avatar_path;
        $user->forceFill(['avatar_path' => $path])->save();

        $orgUserPrevious = null;
        $orgUser = $this->inLinkedOrgUserTenant($user, function () use ($user, $path, &$orgUserPrevious): ?OrgUser {
            $orgUser = $this->findLinkedOrgUser($user);
            if ($orgUser === null) {
                return null;
            }
            $orgUserPrevious = $orgUser->avatar_path;
            $orgUser->forceFill(['avatar_path' => $path])->save();

            return $orgUser->fresh();
        });
        if ($orgUser !== null && $orgUserPrevious !== $previous) {
            AvatarStorage::deleteIfUnreferenced($orgUserPrevious, $path, $tenantId);
        }

        AvatarStorage::deleteIfUnreferenced($previous, $path, $tenantId);

        return ['path' => $path, 'user' => $user->fresh(), 'org_user' => $orgUser];
    }

    /**
     * @return array{path: string, user: User|null, org_user: OrgUser|null}
     */
    public function uploadForOrgUser(OrgUser $orgUser, UploadedFile $file, ?string $tenantId = null): array
    {
        $this->assertRasterImage($file);
        $tenantId = $tenantId ?? (is_string(tenant('id')) ? (string) tenant('id') : null);
        $path = $this->storeConverted($file, $tenantId, $orgUser);

        $previous = $orgUser->avatar_path;
        $orgUser->forceFill(['avatar_path' => $path])->save();

        $user = $this->linkedUserForOrgUser($orgUser);
        if ($user !== null) {
            $userPrevious = $user->avatar_path;
            $user->forceFill(['avatar_path' => $path])->save();
            if ($userPrevious !== $previous) {
                AvatarStorage::deleteIfUnreferenced($userPrevious, $path, $tenantId);
            }
        }

        AvatarStorage::deleteIfUnreferenced($previous, $path, $tenantId);

        return ['path' => $path, 'user' => $user?->fresh(), 'org_user' => $orgUser->fresh()];
    }

    /**
     * @return array{user: User|null, org_user: OrgUser|null}
     */
    public function clearForUser(User $user): array
    {
        $previous = $user->avatar_path;
        $user->forceFill(['avatar_path' => null])->save();

        $orgUser = $this->inLinkedOrgUserTenant($user, function () use ($user, $previous): ?OrgUser {
            $orgUser = $this->findLinkedOrgUser($user);
            if ($orgUser !== null && $orgUser->avatar_path === $previous) {
                $orgUser->forceFill(['avatar_path' => null])->save();
            }

            return $orgUser?->fresh();
        });

        AvatarStorage::deleteIfUnreferenced($previous, null, $user->resolvedActiveTenantId() ?? $user->tenant_id);

        return ['user' => $user->fresh(), 'org_user' => $orgUser];
    }

    /**
     * @return array{user: User|null, org_user: OrgUser|null}
     */
    public function clearForOrgUser(OrgUser $orgUser): array
    {
        $previous = $orgUser->avatar_path;
        $orgUser->forceFill(['avatar_path' => null])->save();

        $user = $this->linkedUserForOrgUser($orgUser);
        if ($user !== null && $user->avatar_path === $previous) {
            $user->forceFill(['avatar_path' => null])->save();
        }

        $tenantId = is_string(tenant('id')) && tenant('id') !== '' ? (string) tenant('id') : null;
        AvatarStorage::deleteIfUnreferenced($previous, null, $tenantId);

        return ['user' => $user?->fresh(), 'org_user' => $orgUser->fresh()];
    }

    public function stream(?string $path): StreamedResponse
    {
        abort_unless(AvatarStorage::exists($path), 404);

        /** @var string $path */
        return Storage::disk(AvatarStorage::disk())->response(
            $path,
            basename($path),
            [
                'Content-Type' => AvatarStorage::mimeForPath($path),
                'Content-Disposition' => 'inline; filename="'.basename($path).'"',
                'Cache-Control' => 'private, max-age=300',
            ],
        );
    }

    /**
     * The linked org user is read through the tenant that owns it. Callers must keep
     * any reads or saves on the returned model inside this scope.
     */
    private function inLinkedOrgUserTenant(User $user, callable $callback): mixed
    {
        $tenantId = is_string(tenant('id')) && tenant('id') !== ''
            ? (string) tenant('id')
            : ($user->resolvedActiveTenantId() ?? (is_string($user->tenant_id) ? (string) $user->tenant_id : null));

        if ($tenantId === null || ! $user->belongsToTenant($tenantId)) {
            return null;
        }

        if (tenancy()->initialized && (string) tenant('id') === $tenantId) {
            return $callback();
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            return null;
        }

        $previous = tenancy()->initialized ? tenancy()->tenant : null;
        Tenancy::initialize($tenant);
        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                Tenancy::initialize($previous);
            } else {
                Tenancy::end();
            }
        }
    }

    private function findLinkedOrgUser(User $user): ?OrgUser
    {
        $byId = OrgUser::query()->where('user_id', $user->id)->first();
        if ($byId !== null) {
            return $byId;
        }

        $email = strtolower(trim((string) $user->email));
        if ($email === '') {
            return null;
        }

        return OrgUser::query()->whereRaw('LOWER(email) = ?', [$email])->first();
    }

    public function linkedUserForOrgUser(OrgUser $orgUser): ?User
    {
        if ($orgUser->user_id !== null) {
            $user = User::query()->find($orgUser->user_id);
            if ($user !== null) {
                return $user;
            }
        }

        $email = strtolower(trim((string) $orgUser->email));
        if ($email === '') {
            return null;
        }

        $tenantId = is_string(tenant('id')) ? (string) tenant('id') : null;

        return User::query()
            ->when($tenantId !== null, fn ($q) => $q->inTenant($tenantId))
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();
    }

    /**
     * Counted against the owning organization when a tenant is known. Uploads without a tenant are not counted.
     */
    private function storeConverted(UploadedFile $file, ?string $tenantId, Model $owner): string
    {
        $converted = $this->toWebp->handle($file);
        if (
            $converted['mime'] === 'image/svg+xml'
            || $converted['extension'] === 'svg'
            || ! in_array($converted['mime'], ['image/webp', 'image/jpeg', 'image/png'], true)
        ) {
            throw ValidationException::withMessages([
                'file' => ['Avatar must be a JPEG, PNG, or WebP image.'],
            ]);
        }

        $tenant = $tenantId !== null && $tenantId !== '' ? $tenantId : 'central';
        $path = sprintf('tenants/%s/avatars/%s.webp', $tenant, Str::uuid()->toString());
        $write = function () use ($path, $converted, $tenantId, $owner): void {
            Storage::disk(AvatarStorage::disk())->put($path, $converted['contents']);

            if ($tenantId !== null && $tenantId !== '') {
                $this->ledger->record($tenantId, AvatarStorage::disk(), $path, StorageSource::Avatar, $owner, null, $converted['mime']);
            }
        };

        if ($tenantId === null || $tenantId === '') {
            $write();
        } else {
            $this->quota->writeWithinQuota($tenantId, strlen($converted['contents']), $write);
        }

        return $path;
    }

    private function assertRasterImage(UploadedFile $file): void
    {
        $mime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: ''));
        $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/jpg'];
        if (! in_array($mime, $allowed, true)) {
            throw ValidationException::withMessages([
                'file' => ['Avatar must be a JPEG, PNG, or WebP image.'],
            ]);
        }
    }
}
