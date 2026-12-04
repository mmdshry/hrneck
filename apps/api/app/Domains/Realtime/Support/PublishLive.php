<?php

namespace App\Domains\Realtime\Support;

use App\Domains\Realtime\Actions\LiveBroadcaster;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PublishLive
{
    public static function msp(): void
    {
        try {
            app(LiveBroadcaster::class)->updatedMsp();
        } catch (Throwable $e) {
            self::reportFailure($e);
        }
    }

    /**
     * @param  list<string>  $topics
     */
    public static function org(array $topics, ?string $tenantId = null, bool $throttled = false): void
    {
        $id = $tenantId ?? (is_string(tenant('id')) ? (string) tenant('id') : null);
        if ($id === null || $id === '') {
            return;
        }

        try {
            $broadcaster = app(LiveBroadcaster::class);
            if ($throttled) {
                $broadcaster->updatedOrgTopicsThrottled($id, $topics);

                return;
            }

            $broadcaster->updatedOrgTopics($id, $topics);
        } catch (Throwable $e) {
            self::reportFailure($e);
        }
    }

    public static function metricsBundle(?string $tenantId = null, bool $throttled = false): void
    {
        self::org([
            LiveTopics::METRICS,
            LiveTopics::REPORTS,
            LiveTopics::REPORTS_DETAILED,
            LiveTopics::TRAINING_CAMPAIGNS,
            LiveTopics::TRAINING,
            LiveTopics::CAMPAIGNS,
        ], $tenantId, $throttled);
    }

    public static function learnUser(int $userId, ?string $tenantId = null): void
    {
        $id = $tenantId ?? (is_string(tenant('id')) ? (string) tenant('id') : null);
        if ($id === null || $id === '') {
            return;
        }

        try {
            app(LiveBroadcaster::class)->updatedLearnUser($id, $userId);
        } catch (Throwable $e) {
            self::reportFailure($e);
        }
    }

    public static function portalUser(int $userId, ?string $tenantId = null): void
    {
        $id = $tenantId ?? (is_string(tenant('id')) ? (string) tenant('id') : null);
        if ($id === null || $id === '') {
            return;
        }

        try {
            app(LiveBroadcaster::class)->updatedPortalUser($id, $userId);
        } catch (Throwable $e) {
            self::reportFailure($e);
        }
    }

    public static function notificationsUser(int $userId, ?string $tenantId = null): void
    {
        $id = $tenantId ?? (is_string(tenant('id')) ? (string) tenant('id') : null);
        if ($id === null || $id === '') {
            return;
        }

        try {
            app(LiveBroadcaster::class)->updatedNotificationsUser($id, $userId);
        } catch (Throwable $e) {
            self::reportFailure($e);
        }
    }

    /**
     * Fan out learn updates for all org users matching a user email (or all learners when null).
     */
    public static function learnForOrgUserEmail(?string $email, ?string $tenantId = null): void
    {
        $id = $tenantId ?? (is_string(tenant('id')) ? (string) tenant('id') : null);
        if ($id === null || $id === '' || $email === null || $email === '') {
            return;
        }

        $userIds = User::query()
            ->where('tenant_id', $id)
            ->where('email', $email)
            ->pluck('id');

        foreach ($userIds as $userId) {
            self::learnUser((int) $userId, $id);
        }
    }

    /**
     * A stopped local Reverb process is a workstation condition, not an application failure.
     * Production connection failures are still reported.
     */
    private static function reportFailure(Throwable $e): void
    {
        if (self::isLocalUnreachableBroadcast($e)) {
            Log::warning('Live broadcast skipped because the broadcast server is unreachable.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return;
        }

        report($e);
    }

    private static function isLocalUnreachableBroadcast(Throwable $e): bool
    {
        if (! app()->environment('local')) {
            return false;
        }

        if (! $e instanceof BroadcastException) {
            return false;
        }

        $message = $e->getMessage();

        return str_contains($message, 'cURL error 7')
            || str_contains($message, 'Could not connect to server');
    }
}
