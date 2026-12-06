<?php

namespace App\Services\Scheduling;

use App\Models\PhotographerAvailability;
use App\Models\Shoot;
use App\Models\ShootService;
use App\Models\User;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\Shoots\ShootDurationResolver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ScheduleVisitRepository
{
    private const VISIT_EXCLUDED_STATUSES = [
        Shoot::STATUS_CANCELLED, Shoot::STATUS_DECLINED, Shoot::STATUS_ON_HOLD, 'hold_on',
        Shoot::STATUS_REQUESTED, Shoot::STATUS_IMPORT_DRAFT,
    ];

    private function shoots(array $photographerIds): Builder
    {
        return Shoot::query()->where(function ($query) use ($photographerIds) {
            $query->whereIn('photographer_id', $photographerIds)->orWhereHas('serviceItems',
                fn ($items) => $items->whereIn('photographer_id', $photographerIds));
        });
    }

    public function visits(array $photographerIds, array $excludedShootIds = []): array
    {
        if ($photographerIds === []) {
            return [];
        }
        $shoots = $this->shoots($photographerIds)->with(['services', 'serviceItems.service', 'serviceItems.unit'])
            ->whereNotIn('id', $excludedShootIds)
            ->whereNotIn('status', self::VISIT_EXCLUDED_STATUSES)
            ->get();
        $photographerNames = User::whereIn('id', $photographerIds)->pluck('name', 'id');
        $visits = [];
        foreach ($shoots as $shoot) {
            foreach ($photographerIds as $photographerId) {
                foreach (app(ShootDurationResolver::class)->windowsForShoot($shoot, $photographerId) as $window) {
                    $visit = $this->visit($shoot, $window, (string) ($photographerNames[$photographerId] ?? ''));
                    if ($visit !== null) $visits[] = $visit;
                }
            }
        }

        return $visits;
    }

    /** Build this day's visits and the full concurrency version from the same read. */
    public function daySnapshot(int $photographerId, Carbon $start, Carbon $end, ?int $excludedShootId): array
    {
        $ids = [$photographerId];
        $shoots = $this->scheduleShoots($ids);
        $resolver = app(ShootDurationResolver::class);
        $windows = $shoots->mapWithKeys(fn (Shoot $shoot) => [$shoot->id => $resolver->windowsForShoot($shoot)]);
        $visits = [];
        foreach ($shoots as $shoot) {
            if ((int) $shoot->id === $excludedShootId || $shoot->status === null
                || in_array($shoot->status, self::VISIT_EXCLUDED_STATUSES, true)) continue;

            foreach ($windows->get($shoot->id) as $window) {
                $from = $window['start'];
                // Inherited/local appointments and visits across midnight use
                // the same resolved range as the existing date and edit checks.
                if ($window['photographer_id'] !== $photographerId || ! $from || $from->gte($end)
                    || $from->copy()->utc()->addMinutes($window['minutes'])->lte($start)) continue;
                $visit = $this->visit($shoot, $window);
                if ($visit !== null) $visits[] = $visit + ['_window' => $window];
            }
        }

        return ['visits' => $visits, 'schedule_version' => $this->fingerprintFor($ids, $shoots, $windows)];
    }

    private function visit(Shoot $shoot, array $window, string $photographerName = ''): ?array
    {
        if (! $window['start'] || $window['minutes'] <= 0) return null;

        $rows = $shoot->serviceItems->whereIn('id', $window['row_indexes']);
        if (! in_array($shoot->status, ['scheduled', 'in_progress', 'editing'], true)
            && ! $rows->contains(fn ($item) => in_array($item->workflow_status, [ShootService::WORKFLOW_SCHEDULED, ShootService::WORKFLOW_IN_PROGRESS, ShootService::WORKFLOW_READY], true))) {
            return null;
        }

        $start = $window['start']->copy()->utc();
        $photographerId = (int) $window['photographer_id'];

        return ['id' => 'booked:'.$shoot->id.':'.$photographerId.':'.$start->getTimestamp(),
            'photographer_id' => $photographerId, 'start' => $start->toIso8601String(),
            'end' => $start->copy()->addMinutes($window['minutes'])->toIso8601String(),
            'duration_minutes' => $window['minutes'], 'timezone' => $shoot->timezone ?: $window['start']->timezoneName,
            'proposed' => false, '_shoot' => $shoot,
            '_photographer' => ['id' => $photographerId, 'name' => $photographerName],
            '_services' => $rows->map(fn ($item) => $item->service)
                ->filter()->unique('id')->map(fn ($service) => ['id' => (int) $service->id,
                    'name' => (string) $service->name])->values()->all()];
    }

    /** Only office/sales staff with access to this exact booking receive context. */
    public function neighborContext(array $visit, ?User $actor): ?array
    {
        $shoot = $visit['_shoot'] ?? null;
        $access = app(ShootAuthorizationSupport::class);
        if (! $shoot instanceof Shoot || ! $access->hasRole($actor, ['admin', 'superadmin', 'salesRep'])
            || ! $access->canViewShootDetails($shoot, $actor)) {
            return null;
        }

        return ['shoot_id' => (int) $shoot->id, 'scheduled_at' => $visit['start'], 'end_at' => $visit['end'],
            'timezone' => $visit['timezone'], 'services' => $visit['_services'] ?? [],
            'photographer' => $visit['_photographer'] ?? null, 'can_view_details' => true];
    }

    /** Read-only fingerprint includes empty-day insertions, line assignments and hours. */
    public function fingerprint(array $photographerIds): string
    {
        $ids = array_values(array_unique(array_map('intval', $photographerIds)));
        sort($ids);
        return $this->fingerprintFor($ids, $this->scheduleShoots($ids));
    }

    private function scheduleShoots(array $ids): Collection
    {
        if ($ids === []) return collect();

        $shoots = $this->shoots($ids)->with([
            'photographer:id,timezone', 'serviceItems.photographer:id,timezone', 'serviceItems.unit',
            'serviceItems.service.category', 'serviceItems.service.sqftRanges', 'services.category', 'services.sqftRanges',
        ])->orderBy('id')->get();
        foreach ($shoots as $shoot) {
            foreach ($shoot->serviceItems as $item) $item->setRelation('shoot', $shoot);
        }

        return $shoots;
    }

    private function fingerprintFor(array $ids, Collection $shoots, ?Collection $windows = null): string
    {
        $resolver = app(ShootDurationResolver::class);
        $state = $shoots->map(fn ($shoot) => ['shoot' => $shoot->getAttributes(),
            'items' => $shoot->serviceItems->sortBy('id')->map(fn ($item) => [$item->getAttributes(),
                $item->service?->getAttributes(), $item->unit?->getAttributes()])->values()->all(),
            'windows' => $windows?->get($shoot->id) ?? $resolver->windowsForShoot($shoot),
        ])->all();
        $hours = $ids ? PhotographerAvailability::whereIn('photographer_id', $ids)->orderBy('id')->get()->toArray() : [];

        $profiles = $ids ? User::whereIn('id', $ids)->orderBy('id')
            ->get(['id', 'role', 'metadata', 'address', 'city', 'state', 'zip', 'timezone', 'account_status', 'locked_at'])->toArray() : [];

        return hash('sha256', json_encode([$ids, $state, $hours, $profiles], JSON_THROW_ON_ERROR));
    }
}
