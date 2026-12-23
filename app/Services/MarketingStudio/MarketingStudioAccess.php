<?php

namespace App\Services\MarketingStudio;

use App\Models\User;

/** HTTP requests and scheduled social work share the same primary-role checks. */
final class MarketingStudioAccess
{
    public static function staff(User $user): bool
    {
        $role = strtolower(str_replace(['_', '-', ' '], '', (string) $user->role));

        return in_array($role, ['admin', 'superadmin', 'editingmanager'], true);
    }

    public static function eligible(?User $user): bool
    {
        return $user && $user->isAccountEligibleForAuthentication()
            && ($user->role === 'client' || self::staff($user));
    }
}
