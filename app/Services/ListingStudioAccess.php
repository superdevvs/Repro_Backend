<?php

namespace App\Services;

use App\Models\ListingStudioRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** Listing Studio enrollment is separate from access to the production media Studio. */
class ListingStudioAccess
{
    public function role(User $user): string
    {
        $roles = array_map(
            static fn ($role) => strtolower(str_replace(['_', '-', ' '], '', (string) $role)),
            array_merge([$user->role], $user->secondary_roles ?? []),
        );
        if (array_intersect(['rep', 'representative'], $roles)) {
            $roles[] = 'salesrep';
        }

        // The new manager workspace requires a primary role. Existing rep and admin aliases still apply.
        foreach (['superadmin', 'admin', 'editingmanager', 'salesrep', 'client'] as $role) {
            if ($role === 'editingmanager' && $roles[0] !== $role) {
                continue;
            }
            if (in_array($role, $roles, true)) {
                return $role;
            }
        }

        return '';
    }

    public function isAdmin(User $user): bool
    {
        return in_array($this->role($user), ['admin', 'superadmin'], true);
    }

    public function canViewAll(User $user): bool
    {
        return in_array($this->role($user), ['admin', 'superadmin', 'editingmanager'], true);
    }

    public function clients(User $viewer): Builder
    {
        $query = User::query()->where('role', 'client');

        if ($this->canViewAll($viewer)) {
            return $query;
        }

        if ($this->role($viewer) === 'client') {
            return $query->whereKey($viewer->id);
        }

        if ($this->role($viewer) !== 'salesrep') {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $scope) use ($viewer) {
            $scope->where('created_by_id', $viewer->id)
                ->orWhereHas('shoots', fn (Builder $shoots) => $shoots->where('rep_id', $viewer->id));
            foreach (['accountRepId', 'account_rep_id', 'repId', 'rep_id'] as $key) {
                $scope->orWhere('metadata->'.$key, (string) $viewer->id)
                    ->orWhere('metadata->'.$key, (int) $viewer->id);
            }
        });
    }

    public function requests(User $viewer): Builder
    {
        $query = ListingStudioRequest::query();
        if ($this->canViewAll($viewer)) {
            return $query;
        }

        if ($this->role($viewer) === 'client') {
            return $query->where('client_id', $viewer->id);
        }

        if ($this->role($viewer) === 'salesrep') {
            return $query->where(function (Builder $scope) use ($viewer) {
                $scope->whereIn('client_id', $this->clients($viewer)->select('users.id'))
                    ->orWhere(function (Builder $custom) use ($viewer) {
                        $custom->whereNull('client_id')->where('submitted_by_id', $viewer->id);
                    });
            });
        }

        return $query->whereRaw('1 = 0');
    }

    public function notifications(User $viewer, int $limit = 20): \Illuminate\Support\Collection
    {
        $query = $this->requests($viewer);
        // Managers can inspect the queue. Send review outcomes only for requests they submitted.
        if ($this->role($viewer) === 'editingmanager') {
            $query->where('submitted_by_id', $viewer->id);
        }
        $this->isAdmin($viewer)
            ? $query->where('status', 'pending')
            : $query->whereNotNull('reviewed_at');

        $primary = strtolower(str_replace(['_', '-', ' '], '', (string) $viewer->role));
        $path = match ($primary) {
            'admin', 'superadmin', 'editingmanager', 'client' => '/marketing-studio/listing',
            'salesrep', 'rep', 'representative' => '/marketing-studio/listing/manage',
            default => '/dashboard',
        };

        return $query->latest('updated_at')->limit($limit)->get()->map(function (ListingStudioRequest $item) use ($path) {
            $label = match ($item->type) {
                'signup' => 'signup', 'change' => 'change request', default => 'call request',
            };

            return [
                'id' => 'listing-studio-'.$item->id.'-'.$item->status,
                'message' => 'Listing Studio '.$label.' for '.($item->contact['name'] ?? 'a client').': '.($item->status === 'pending' ? 'awaiting review' : $item->status).'.',
                'action' => 'listing_studio_request', 'type' => 'system',
                'timestamp' => ($item->reviewed_at ?? $item->created_at)?->toIso8601String(),
                'actionUrl' => $path.'?listingStudio=1&listingStudioTab=requests', 'actionLabel' => 'View in Marketing Studio',
                'shootId' => null,
            ];
        });
    }
}
