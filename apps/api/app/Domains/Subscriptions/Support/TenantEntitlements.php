<?php

namespace App\Domains\Subscriptions\Support;

use App\Domains\Subscriptions\Exceptions\PlanLimitReached;
use App\Domains\Subscriptions\Models\SubscriptionPlan;
use App\Domains\Subscriptions\Models\TenantSubscription;
use App\Domains\UsersGroups\Models\OrgUser;
use App\Models\TenantMembership;
use App\Support\Tenancy\RunsInTenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class TenantEntitlements
{
    use RunsInTenant;

    private const LINKED_USER_CHUNK_SIZE = 1000;

    public function __construct(private readonly StorageQuota $storage) {}

    /**
     * Features come from the plan only. Features are unrestricted when no plan is configured at all, so
     * existing installs keep working. Read-only status does not hide features: reads keep working and
     * writes are blocked by EnsureSubscriptionWritable.
     */
    public function hasFeature(string $tenantId, PlanFeature $feature): bool
    {
        $plan = $this->stateFor($tenantId)['plan'];

        if ($plan === null) {
            return true;
        }

        return $plan->includesFeature($feature);
    }

    /**
     * The status to report when org writes are blocked, or null when the tenant can still write.
     */
    public function readOnlyStatus(string $tenantId): ?SubscriptionStatus
    {
        $subscription = $this->stateFor($tenantId)['subscription'];
        $now = now();

        if ($subscription === null || ! $subscription->isReadOnly($now)) {
            return null;
        }

        return $subscription->effectiveStatus($now);
    }

    /**
     * Plan, status and usage against limits. Used by /auth/me and the org app.
     *
     * @return array{
     *     plan_name: string|null,
     *     status: string|null,
     *     effective_status: string|null,
     *     read_only: bool,
     *     ends_at: string|null,
     *     over_limit: bool,
     *     usage: array{
     *         users: array{used: int, limit: int|null, over_limit: bool}
     *     },
     *     storage: array{used_bytes: int, limit_bytes: int|null, over_limit: bool},
     *     features: array{learner_portal: bool, knowledge_base: bool}
     * }
     */
    public function summary(string $tenantId): array
    {
        $state = $this->stateFor($tenantId);
        $subscription = $state['subscription'];
        $plan = $state['plan'];
        $now = now();
        $counts = $this->usage($tenantId);

        $users = $this->usageItem($counts['users'], $plan?->limitFor(PlanLimit::Users));

        return [
            'plan_name' => $plan?->name,
            'status' => $subscription?->status->value,
            'effective_status' => $subscription?->effectiveStatus($now)->value,
            'read_only' => $subscription?->isReadOnly($now) ?? false,
            'ends_at' => $this->relevantEnd($subscription)?->toIso8601String(),
            'over_limit' => $users['over_limit'],
            'usage' => ['users' => $users],
            'storage' => $this->storage->summary($tenantId),
            'features' => [
                'learner_portal' => $this->hasFeature($tenantId, PlanFeature::LearnerPortal),
                'knowledge_base' => $this->hasFeature($tenantId, PlanFeature::KnowledgeBase),
            ],
        ];
    }

    /**
     * @return array{users: int}
     */
    public function usage(string $tenantId): array
    {
        return ['users' => $this->countSeats($tenantId)];
    }

    public function assignDefaultPlan(string $tenantId): void
    {
        $plan = $this->defaultPlan();

        if ($plan === null || TenantSubscription::query()->where('tenant_id', $tenantId)->exists()) {
            return;
        }

        TenantSubscription::query()->create([
            'tenant_id' => $tenantId,
            'subscription_plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Active,
            'starts_at' => now(),
        ]);
    }

    /**
     * Only emails that do not already exist as Users consume a user seat.
     *
     * @param  list<string>  $emails
     */
    public function assertCanAddUsersForEmails(string $tenantId, array $emails): void
    {
        $normalized = array_values(array_unique(array_map(
            fn (string $email): string => strtolower(trim($email)),
            $emails,
        )));

        if ($normalized === []) {
            return;
        }

        $newCount = $this->inTenant($tenantId, function () use ($normalized): int {
            $existing = OrgUser::query()
                ->whereIn('email', $normalized)
                ->pluck('email')
                ->map(fn (string $email): string => strtolower(trim($email)))
                ->all();

            return count(array_diff($normalized, $existing));
        });

        $this->assertCanAddUsers($tenantId, $newCount);
    }

    public function assertCanAddUsers(string $tenantId, int $count = 1): void
    {
        $this->assertWithinLimit($tenantId, PlanLimit::Users, $count);
    }

    /**
     * An account consumes a user seat only when it creates a new user record.
     */
    public function assertCanAddUserForAccount(string $tenantId, string $email, ?int $userId): void
    {
        $hasOrgUser = $this->inTenant($tenantId, function () use ($email, $userId): bool {
            $query = OrgUser::query()->whereRaw('LOWER(email) = ?', [strtolower(trim($email))]);

            if ($userId !== null) {
                $query->orWhere('user_id', $userId);
            }

            return $query->exists();
        });

        if (! $hasOrgUser) {
            $this->assertCanAddUsers($tenantId, 1);
        }
    }

    private function assertWithinLimit(string $tenantId, PlanLimit $limit, int $count): void
    {
        if ($count <= 0) {
            return;
        }

        $state = $this->stateFor($tenantId);

        if ($state['plan'] === null) {
            return;
        }

        if ($state['subscription']?->isReadOnly(now()) === true) {
            throw new PlanLimitReached($limit, 0, 0, subscriptionInactive: true);
        }

        $maximum = $state['plan']->limitFor($limit);

        if ($maximum === null) {
            return;
        }

        $usage = $this->usageFor($tenantId, $limit);

        if ($usage + $count > $maximum) {
            throw new PlanLimitReached($limit, $maximum, $usage);
        }
    }

    private function usageFor(string $tenantId, PlanLimit $limit): int
    {
        return match ($limit) {
            PlanLimit::Users => $this->countSeats($tenantId),
        };
    }

    /**
     * Seats are every active person in the Users list: active org user records, plus active
     * sign-in accounts that have no org user record (admins and other operators).
     */
    private function countSeats(string $tenantId): int
    {
        return $this->countOrgUsers($tenantId) + $this->countAccountsWithoutOrgUser($tenantId);
    }

    /**
     * Active org user records in the tenant database.
     */
    private function countOrgUsers(string $tenantId): int
    {
        return $this->inTenant($tenantId, fn (): int => OrgUser::query()->where('status', 'active')->count());
    }

    /**
     * Active memberships that are not linked to an org user record.
     */
    private function countAccountsWithoutOrgUser(string $tenantId): int
    {
        $linkedUserIds = $this->inTenant($tenantId, fn (): array => OrgUser::query()
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());

        $memberships = TenantMembership::query()->forTenant($tenantId)->active();
        $total = (clone $memberships)->count();

        $linked = collect($linkedUserIds)
            ->chunk(self::LINKED_USER_CHUNK_SIZE)
            ->sum(fn (Collection $chunk): int => (clone $memberships)->whereIn('user_id', $chunk->all())->count());

        return max(0, $total - $linked);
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
            return ['plan' => $this->defaultPlan(), 'subscription' => null];
        }

        return [
            'plan' => $subscription->plan,
            'subscription' => $subscription,
        ];
    }

    /**
     * @return array{used: int, limit: int|null, over_limit: bool}
     */
    private function usageItem(int $used, ?int $limit): array
    {
        return [
            'used' => $used,
            'limit' => $limit,
            'over_limit' => $limit !== null && $used > $limit,
        ];
    }

    /**
     * The date that matters for the current state: the trial end while trialing, the term end while active.
     */
    private function relevantEnd(?TenantSubscription $subscription): ?CarbonInterface
    {
        return match ($subscription?->status) {
            SubscriptionStatus::Trial => $subscription->trial_ends_at,
            SubscriptionStatus::Active => $subscription->ends_at,
            default => null,
        };
    }

    private function defaultPlan(): ?SubscriptionPlan
    {
        return SubscriptionPlan::query()
            ->where('is_default', true)
            ->where('is_active', true)
            ->first();
    }
}
