<?php

namespace App\Services\Shoots;

use App\Models\PaymentServiceAllocation;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\ShootMediaAlbum;
use App\Models\ShootService;
use App\Models\ShootUploadAttempt;
use App\Models\User;
use App\Services\Invoices\InvoiceAdjustmentService;
use App\Exceptions\PublicApiResponseException;

class ShootServiceChangeGuard
{
    private const ZERO_SERVICE_ROLES = ['admin', 'superadmin', 'super_admin'];

    private const PRE_DELIVERY_STATUSES = [
        Shoot::STATUS_REQUESTED,
        Shoot::STATUS_SCHEDULED,
        Shoot::STATUS_ON_HOLD,
        Shoot::STATUS_UPLOADED,
        Shoot::STATUS_EDITING,
        Shoot::STATUS_REVIEW,
        Shoot::STATUS_READY,
    ];

    public function __construct(
        protected ShootMutationSupportService $support,
        protected InvoiceAdjustmentService $invoiceAdjustments
    ) {}

    public function removesAllocatedLine(Shoot $shoot, array $target): bool
    {
        $kept = collect($target)->flatMap(fn ($row) => [
            $row['shoot_service_id'] ?? null, $row['replaces_shoot_service_id'] ?? null,
        ])->filter()->all();

        return $shoot->serviceItems()->whereNotIn('id', $kept)->whereHas('paymentAllocations')->exists();
    }

    public function canRemoveAllServices(Shoot $shoot, ?User $actor): bool
    {
        $access = app(ShootManagementAccess::class);
        if (! $actor || (! in_array($this->normalizeRole($actor->role), self::ZERO_SERVICE_ROLES, true)
            && ! ($access->isSalesRep($actor) && $access->canEdit($shoot, $actor)))) return false;
        if (! $access->isDeliveredForSalesEdits($shoot)) {
            return in_array($this->normalizeStatus($shoot), self::PRE_DELIVERY_STATUSES, true);
        }
        if ($shoot->calculateCanonicalTotalPaid() >= 0.005) return false;
        // Presenter also exposes a serviceItems array attribute; use the actual relation.
        $items = $shoot->relationLoaded('serviceItems') ? $shoot->getRelation('serviceItems') : $shoot->serviceItems()->get();
        return count(app(ShootServiceItemSupport::class)->unpaidItemIds($shoot, $items)) === $items->count();
    }

    /**
     * Validate a target service set and require a state-bound acknowledgement
     * before any existing service item is deleted.
     */
    public function assertChangeAllowed(
        Shoot $shoot,
        array $targetServices,
        User $actor,
        bool $confirmed = false,
        ?string $confirmationToken = null,
        ?float $adjustedTotal = null,
        ?string $pricingState = null,
        ?string $taxRegion = null,
        array $pendingDiscount = []
    ): ?array {
        $shoot->loadMissing(['client', 'serviceItems.service']);
        $targetServiceIds = collect($targetServices)
            ->map(fn (array $service) => (int) ($service['id'] ?? $service['service_id'] ?? 0))
            ->filter()
            ->unique()
            ->values();

        if ($targetServiceIds->isEmpty() && ! $this->canRemoveAllServices($shoot, $actor)) {
            throw new PublicApiResponseException(response()->json([
                'message' => 'Removing every service requires booking permission and a pre-delivery or fully unpaid delivered shoot.',
                'errors' => ['services' => ['At least one service must be selected.']],
            ], 422));
        }

        $byLineIdentity = $shoot->units()->exists();
        $targetLineIds = collect($targetServices)->pluck('shoot_service_id')->filter()->map(fn ($id) => (int) $id);
        $replacementIds = collect($targetServices)->pluck('replaces_shoot_service_id')->filter()->map(fn ($id) => (int) $id);
        $removedItems = $shoot->serviceItems
            ->filter(fn (ShootService $item) => ! $replacementIds->contains((int) $item->id) && ($byLineIdentity
                ? ! $targetLineIds->contains((int) $item->id) : ! $targetServiceIds->contains((int) $item->service_id)))
            ->values();

        if ($removedItems->isEmpty()) {
            return null;
        }

        $status = $this->normalizeStatus($shoot);
        $isPreDelivery = in_array($status, self::PRE_DELIVERY_STATUSES, true);
        $isDelivered = $status === Shoot::STATUS_DELIVERED;
        $actorIsPrivilegedAdmin = in_array(
            $this->normalizeRole($actor->role),
            self::ZERO_SERVICE_ROLES,
            true
        );

        // Delivered shoots still need billing corrections (flight restrictions,
        // client-requested cancellations of a line, etc.). Admin/SuperAdmin may
        // detach with the normal confirmation token. Cancelled/declined remain sealed.
        $deliveredSalesCorrection = app(ShootManagementAccess::class)->canCorrectDeliveredServices($shoot, $actor);
        if (! $isPreDelivery && ! ($isDelivered && $actorIsPrivilegedAdmin) && ! $deliveredSalesCorrection) {
            throw new PublicApiResponseException(response()->json([
                'message' => 'Services cannot be removed after delivery or from a cancelled or declined shoot.',
                'errors' => ['services' => ['Service removal is only available before delivery.']],
            ], 422));
        }

        // Unpaid removals preserve editor payout snapshots before detaching the
        // booking row. Compensation/provider identities require their own workflow.
        $unpaidIds = app(ShootServiceItemSupport::class)->unpaidItemIds($shoot, $shoot->serviceItems);
        foreach ($removedItems as $item) {
            $accountingHistory = $item->compensations()->exists() || $item->sourceForCompReshootItems()->exists()
                || (! in_array((int) $item->id, $unpaidIds, true)
                    && \Illuminate\Support\Facades\DB::table('editor_payouts')->where('shoot_service_id', $item->id)->exists());
            $providerHistory = \App\Models\StudioWorkspace::where('shoot_id', $shoot->id)->get()
                ->contains(fn ($workspace) => \App\Services\Studio\WorkspaceServiceScope::contains($workspace, (int) $item->id));
            $providerHistory = $providerHistory || \Illuminate\Support\Facades\DB::table('iguide_offline_upload_sessions')->where('shoot_service_id', $item->id)->exists();
            if ($accountingHistory || $providerHistory) {
                throw new PublicApiResponseException(response()->json([
                    'message' => 'This service has protected editor payouts, reshoot compensation or provider work. Use its accounting or cancellation workflow to preserve that history.',
                    'errors' => ['services' => ['This service has protected accounting or provider history.']],
                ], 422));
            }
        }

        $impact = $this->buildImpact(
            $shoot,
            $targetServices,
            $removedItems,
            $adjustedTotal,
            $pricingState,
            $taxRegion,
            $pendingDiscount
        );
        $expectedToken = $this->confirmationToken($shoot, $actor, $targetServices, $impact);

        if (! $confirmed || ! is_string($confirmationToken) || ! hash_equals($expectedToken, $confirmationToken)) {
            throw new PublicApiResponseException(response()->json([
                'message' => 'Confirm service removal before saving this shoot.',
                'code' => 'service_detach_confirmation_required',
                'confirmation_token' => $expectedToken,
                'confirmationToken' => $expectedToken,
                'impact' => $impact,
            ], 409));
        }

        return $impact;
    }

    private function buildImpact(
        Shoot $shoot,
        array $targetServices,
        $removedItems,
        ?float $adjustedTotal,
        ?string $pricingState,
        ?string $taxRegion,
        array $pendingDiscount = []
    ): array {
        $removedIds = $removedItems->pluck('id')->map(fn ($id) => (int) $id)->all();
        $files = ShootFile::query()->whereIn('shoot_service_id', $removedIds)->count();
        $albums = ShootMediaAlbum::query()->whereIn('shoot_service_id', $removedIds)->count();
        $uploadAttempts = ShootUploadAttempt::query()->whereIn('shoot_service_id', $removedIds)->count();
        $allocated = (float) PaymentServiceAllocation::query()
            ->whereIn('shoot_service_id', $removedIds)
            ->sum('amount');
        $assignmentCount = $removedItems->filter(
            fn (ShootService $item) => $item->photographer_id !== null || $item->editor_id !== null
        )->count();
        $progressCount = $removedItems->filter(function (ShootService $item) {
            return ! in_array((string) $item->workflow_status, ['pending', 'scheduled'], true)
                || ! in_array((string) $item->delivery_status, ['', 'not_started'], true);
        })->count();

        // A discount changed in the same edit is saved with it; preview that total.
        $pricingShoot = $pendingDiscount ? (clone $shoot)->forceFill($pendingDiscount) : $shoot;
        $pricing = $this->support->buildPricingCalculationForExistingShoot(
            $targetServices,
            $pricingShoot,
            $pricingState ?? $shoot->state,
            $taxRegion
        );
        $adjustments = (float) $this->invoiceAdjustments
            ->billableItemsForShoot($shoot)
            ->sum(fn ($item) => (float) $item->total_amount);
        $calculatedTotal = round((float) $pricing['total_quote'] + $adjustments, 2);
        $newTotal = $adjustedTotal !== null ? round($adjustedTotal, 2) : $calculatedTotal;
        $paid = $shoot->calculateCanonicalTotalPaid();
        $unpaidIds = app(ShootServiceItemSupport::class)->unpaidItemIds($shoot, $shoot->serviceItems);

        return [
            'removed_services' => $removedItems->map(fn (ShootService $item) => [
                'shoot_service_id' => (int) $item->id,
                'service_id' => (int) $item->service_id,
                'name' => $item->service?->name ?? 'Service',
                'price' => round((float) ($item->price ?? 0), 2),
                'quantity' => max((int) ($item->quantity ?? 1), 1),
                'subtotal' => round((float) ($item->price ?? 0) * max((int) ($item->quantity ?? 1), 1), 2),
            ])->all(),
            'removedServices' => $removedItems->map(fn (ShootService $item) => [
                'shootServiceId' => (int) $item->id,
                'serviceId' => (int) $item->service_id,
                'name' => $item->service?->name ?? 'Service',
            ])->all(),
            'files_detached' => $files,
            'albums_detached' => $albums,
            'upload_attempts_detached' => $uploadAttempts,
            'assignments_removed' => $assignmentCount,
            'progress_rows_removed' => $progressCount,
            'payment_allocations_released' => round($allocated, 2),
            'leaves_no_services' => count($targetServices) === 0,
            'current_total' => round((float) ($shoot->total_quote ?? 0), 2),
            'new_total' => $newTotal,
            'total_paid' => round($paid, 2),
            'new_balance' => round(max($newTotal - $paid, 0), 2),
            'refund_credit_due' => round(max($paid - $newTotal, 0), 2),
            'all_removed_services_unpaid' => $removedItems->every(
                fn (ShootService $item) => in_array($item->id, $unpaidIds, true)
            ),
            'unpaid_removal_updates_accounting' => true,
        ];
    }

    private function confirmationToken(Shoot $shoot, User $actor, array $targetServices, array $impact): string
    {
        $target = collect($targetServices)
            ->map(function (array $service) {
                $service['id'] = (int) ($service['id'] ?? $service['service_id'] ?? 0);
                unset($service['service_id']);

                return $this->canonicalize($service);
            })
            ->sortBy('id')
            ->values()
            ->all();
        $current = $shoot->serviceItems
            ->map(function (ShootService $item) {
                $state = $item->getAttributes();
                ksort($state);

                return $state;
            })
            ->sortBy('id')
            ->values()
            ->all();
        $shootState = $shoot->getAttributes();
        ksort($shootState);
        $payload = json_encode([
            'actor_id' => (int) $actor->id,
            'shoot_id' => (int) $shoot->id,
            'shoot_state' => $shootState,
            'current' => $current,
            'target' => $target,
            'impact' => $impact,
        ], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return hash_hmac('sha256', (string) $payload, (string) config('app.key'));
    }

    private function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalize($item);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function normalizeRole(?string $role): string
    {
        return strtolower(trim((string) $role));
    }

    private function normalizeStatus(Shoot $shoot): string
    {
        $status = strtolower(trim((string) ($shoot->workflow_status ?: $shoot->status ?: '')));

        return match ($status) {
            'booked' => Shoot::STATUS_SCHEDULED,
            'completed' => Shoot::STATUS_UPLOADED,
            'canceled' => Shoot::STATUS_CANCELLED,
            default => $status,
        };
    }
}
