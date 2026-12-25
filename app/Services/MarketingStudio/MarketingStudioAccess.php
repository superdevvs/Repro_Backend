<?php

namespace App\Services\MarketingStudio;

use App\Models\User;
use App\Services\Users\ImpersonationAccess;
use Illuminate\Database\Eloquent\Builder;

/** HTTP requests and scheduled social work share the same primary-role checks. */
final class MarketingStudioAccess
{
    public static function rep(User $user): bool
    {
        $role = strtolower(str_replace(['_', '-', ' '], '', trim((string) $user->role)));

        return in_array($role, ['rep', 'representative', 'salesrep'], true)
            && $user->isAccountEligibleForAuthentication();
    }

    /** A rep's previous bookings and old shoot.rep_id are not current assignments. */
    public static function repClientIds(User $user): array
    {
        if (! self::rep($user)) {
            return [];
        }

        $assignments = app(ImpersonationAccess::class);
        $clients = User::query()->where('role', 'client')
            ->where(function (Builder $query) use ($user) {
                $query->where('created_by_id', $user->id);
                foreach (ImpersonationAccess::REP_ID_KEYS as $key) {
                    $query->orWhereIn('metadata->'.$key, [(int) $user->id, (string) $user->id]);
                }
            })->get(['id', 'role', 'secondary_roles', 'metadata', 'created_by_id', 'account_status', 'locked_at', 'deleted_at'])
            ->filter(fn (User $client) => $client->isAccountEligibleForAuthentication()
                && $assignments->assignedClient($user, $client));

        return [(int) $user->id, ...$clients->modelKeys()];
    }

    public static function staff(User $user): bool
    {
        $role = strtolower(str_replace(['_', '-', ' '], '', (string) $user->role));

        return in_array($role, ['admin', 'superadmin', 'editingmanager'], true);
    }

    public static function eligible(?User $user): bool
    {
        return $user && $user->isAccountEligibleForAuthentication()
            && ($user->role === 'client' || self::staff($user) || self::rep($user));
    }
}
