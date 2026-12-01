<?php

namespace App\Domains\Subscriptions\Support;

/**
 * Seat limits. Every person in the Users list (an org user record, or an account without one)
 * consumes one seat of the single `users` limit.
 */
enum PlanLimit: string
{
    case Users = 'users';

    public function label(): string
    {
        return match ($this) {
            self::Users => 'users',
        };
    }
}
