<?php

namespace App\Domains\IdentityAccess\Jobs;

use App\Domains\IdentityAccess\Notifications\UserInviteNotification;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Password;
use Stancl\Tenancy\Facades\Tenancy;

class SendUserInviteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $userId) {}

    public function handle(): void
    {
        $previousTenantId = is_string(tenant('id')) ? (string) tenant('id') : null;
        if ($previousTenantId !== null) {
            Tenancy::end();
        }

        try {
            $user = User::query()->find($this->userId);
            if ($user === null || $user->disabled_at !== null) {
                return;
            }

            if (! $user->must_set_password) {
                return;
            }

            if ($this->isReservedExampleDomain((string) $user->email)) {
                return;
            }

            try {
                $broker = Password::broker(UserInviteNotification::PASSWORD_BROKER);
                if (! $broker instanceof PasswordBroker) {
                    throw new \RuntimeException('Invite password broker cannot issue tokens.');
                }

                $token = $broker->createToken($user);
                $user->notify(new UserInviteNotification($token));
            } catch (\Throwable $e) {
                report($e);
            }
        } finally {
            if ($previousTenantId !== null) {
                $tenant = Tenant::query()->find($previousTenantId);
                if ($tenant) {
                    Tenancy::initialize($tenant);
                }
            }
        }
    }

    /**
     * RFC 2606 example domains have no mailboxes. Notifying them only produces an SMTP 550.
     */
    private function isReservedExampleDomain(string $email): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }

        $domain = strtolower(substr($email, $at + 1));

        return in_array($domain, ['example.com', 'example.net', 'example.org', 'example.test'], true);
    }
}
