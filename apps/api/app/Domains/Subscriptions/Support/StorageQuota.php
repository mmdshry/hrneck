<?php

namespace App\Domains\Subscriptions\Support;

use App\Domains\Subscriptions\Exceptions\StorageQuotaReached;
use App\Domains\Subscriptions\Models\SubscriptionPlan;
use App\Domains\Subscriptions\Models\TenantStorageFile;
use App\Domains\Subscriptions\Models\TenantSubscription;
use App\Support\Tenancy\RunsInTenant;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Validation\ValidationException;

final class StorageQuota
{
    use RunsInTenant;

    private const BYTES_PER_MEGABYTE = 1024 * 1024;

    private const LOCK_TTL_SECONDS = 30;

    private const LOCK_WAIT_SECONDS = 10;

    /**
     * Effective limit in bytes: the organization override, else the plan limit, else null (unlimited).
     */
    public function limitBytes(string $tenantId): ?int
    {
        ['plan' => $plan, 'subscription' => $subscription] = $this->stateFor($tenantId);

        $subscriptionMb = $subscription === null ? null : $subscription->storage_limit_mb;
        $megabytes = $subscriptionMb ?? $plan?->storage_limit_mb;

        return $megabytes === null ? null : $megabytes * self::BYTES_PER_MEGABYTE;
    }

    /**
     * Bytes currently counted against the organization, read from the tenant's ledger.
     */
    public function usedBytes(string $tenantId): int
    {
        return $this->inTenant($tenantId, fn (): int => (int) TenantStorageFile::query()->sum('size_bytes'));
    }

    /**
     * @return array{used_bytes: int, limit_bytes: int|null, over_limit: bool}
     */
    public function summary(string $tenantId): array
    {
        $limit = $this->limitBytes($tenantId);
        $used = $this->usedBytes($tenantId);

        return [
            'used_bytes' => $used,
            'limit_bytes' => $limit,
            'over_limit' => $limit !== null && $used > $limit,
        ];
    }

    /**
     * Rejects a write that would push the organization past its quota or while its subscription is read-only.
     *
     * @throws StorageQuotaReached
     */
    public function assertCanStore(string $tenantId, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        ['subscription' => $subscription] = $this->stateFor($tenantId);

        if ($subscription?->isReadOnly(now()) === true) {
            throw new StorageQuotaReached(null, 0, $bytes, subscriptionInactive: true);
        }

        $limit = $this->limitBytes($tenantId);

        if ($limit === null) {
            return;
        }

        $used = $this->usedBytes($tenantId);

        if ($used + $bytes > $limit) {
            throw new StorageQuotaReached($limit, $used, $bytes);
        }
    }

    /**
     * Runs a file write and its ledger record while holding the organization's quota lock, so concurrent
     * uploads cannot both pass the check. The callback runs in the caller's disk context, so files land
     * where the caller expects them; the ledger switches to the organization's database on its own.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws StorageQuotaReached
     */
    public function writeWithinQuota(string $tenantId, int $bytes, Closure $write): mixed
    {
        try {
            return cache()->lock('storage-quota:'.$tenantId, self::LOCK_TTL_SECONDS)->block(
                self::LOCK_WAIT_SECONDS,
                function () use ($tenantId, $bytes, $write): mixed {
                    $this->assertCanStore($tenantId, $bytes);

                    return $write();
                },
            );
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'file' => ['Another upload is in progress for this organization. Try again in a moment.'],
            ]);
        }
    }

    /**
     * @return array{plan: SubscriptionPlan|null, subscription: TenantSubscription|null}
     */
    private function stateFor(string $tenantId): array
    {
        $subscription = TenantSubscription::query()
            ->with('plan')
            ->where('tenant_id', $tenantId)
            ->first();

        if ($subscription === null) {
            return [
                'plan' => SubscriptionPlan::query()->where('is_default', true)->where('is_active', true)->first(),
                'subscription' => null,
            ];
        }

        return ['plan' => $subscription->plan, 'subscription' => $subscription];
    }
}
