<?php

namespace App\Domains\Notifications\Support;

use App\Domains\UsersGroups\Models\OrgUser;

final class NotificationEmailGate
{
    /**
     * Allow email unless a matching User has notification_opt_out.
     * Org users with no User always pass.
     */
    public function allows(string $email): bool
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return false;
        }

        $optedOut = OrgUser::query()
            ->whereRaw('lower(email) = ?', [$normalized])
            ->value('notification_opt_out');

        if ($optedOut === null) {
            return true;
        }

        return ! (bool) $optedOut;
    }
}
