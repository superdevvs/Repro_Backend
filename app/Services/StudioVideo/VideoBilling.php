<?php

namespace App\Services\StudioVideo;

use App\Exceptions\PublicApiException;
use App\Jobs\ProcessStudioVideo;
use App\Models\ListingStudioOrder;
use App\Models\ListingStudioOrderItem;
use App\Models\ListingStudioQuote;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\ListingStudio\ListingStudioCatalogService;
use App\Services\ListingStudio\ListingStudioClientAccess;
use App\Services\ListingStudio\ListingStudioCreditReservationService;
use App\Services\ListingStudio\ListingStudioCreditService;
use App\Services\ListingStudio\ListingStudioOrderService;
use App\Services\ListingStudio\StudioCheckoutService;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Charges clients for Create video through Listing Studio: each Create video (one workspace
 * operation) is one Listing Studio order of kind "video", paid with editing credit or by card.
 * Credit is reserved up front and captured only when every video has rendered; a failure or
 * cancel releases it (or refunds the card). Staff renders are not charged, as with photo edits.
 */
class VideoBilling
{
    public const LIVE = ['awaiting_funding', 'queued', 'processing', 'needs_attention'];

    public function __construct(
        private VideoPricing $pricing,
        private ListingStudioCatalogService $catalog,
        private ListingStudioCreditReservationService $reservations,
        private ListingStudioCreditService $credits,
    ) {}

    /** The account that pays, or null when the work is free (staff and admins). */
    public function payer(User $user): ?User
    {
        return ($user->role === 'client' || MarketingStudioAccess::rep($user)) ? $user : null;
    }

    /** Price and payment choices for the editor's Create video panel. */
    public function summary(StudioWorkspace $workspace, User $user): array
    {
        $client = $this->payer($user);
        if (! $client) {
            return ['required' => false];
        }
        $selection = $this->reservations->selection($client);
        $subscription = $selection['creditSubscription'];
        $pricing = $this->pricing->quote($workspace, $subscription?->plan_code);
        $available = $subscription ? $this->credits->summary($subscription)['available_cents'] : 0;
        $cost = $pricing['creditCostCents'];
        $reason = $selection['billingAttention'] ? 'billing_attention'
            : (! $subscription ? 'no_active_subscription' : ($available < $cost ? 'insufficient_credits' : null));
        $card = ! $selection['billingAttention'] && $this->catalog->checkoutAvailable();

        return ['required' => true, 'available' => $this->catalog->videoAvailable(isset($workspace->config['timeline']['continuousReel'])), 'pricing' => $pricing,
            'credits' => ['available' => $reason === null, 'availableCents' => $available,
                'shortfallCents' => max(0, $cost - $available), 'reason' => $reason],
            'card' => ['available' => $card, 'reason' => $card ? null : ($selection['billingAttention'] ? 'billing_attention' : 'checkout_unavailable')]];
    }

    /**
     * Open (or reuse) the order for this operation. Runs inside the workspace start transaction, so
     * a refused payment rolls the start back. Returns the order; card orders still await payment.
     */
    public function open(StudioWorkspace $workspace, User $client, mixed $billing, string $operationId): ListingStudioOrder
    {
        $funding = is_array($billing) ? ($billing['funding'] ?? null) : null;
        $expected = is_array($billing) ? ($billing['expectedCents'] ?? null) : null;
        if (! in_array($funding, ['credits', 'card'], true) || ! is_int($expected)) {
            throw new PublicApiException('Choose how to pay for this video.', 'validation_failed', 422);
        }
        $this->assertTransaction();
        if (MarketingStudioAccess::rep($client)) {
            abort_unless((int) $workspace->created_by === (int) $client->id && $workspace->preset_id === 'video-editor', 403);
        } else {
            ListingStudioClientAccess::assert($client);
        }
        if (! $this->catalog->videoAvailable(isset($workspace->config['timeline']['continuousReel']))) {
            throw new PublicApiException('This video service is temporarily unavailable.', 'service_unavailable', 503);
        }
        $live = $this->liveItem($workspace->id, $operationId);
        if ($live) {
            abort_unless((int) $live->client_id === (int) $client->id, 403);
            return $live->order()->firstOrFail();
        }
        $this->closeOthers($workspace->id, $operationId);
        $selection = $this->reservations->selection($client);
        if ($selection['billingAttention']) {
            throw new PublicApiException('Your subscriptions need review before starting another purchase. Open billing management or contact the team.', 'billing_attention', 409);
        }
        $subscription = $selection['creditSubscription'];
        $pricing = $this->pricing->quote($workspace, $subscription?->plan_code);
        if ($expected !== $pricing['totalPriceCents']) {
            throw new PublicApiException('The price of this video changed to '.self::money($pricing['totalPriceCents']).'. Check it and create the video again.',
                'quote_stale', 409, ['pricing' => $pricing]);
        }
        if ($funding === 'card' && ! $this->catalog->checkoutAvailable()) {
            throw new PublicApiException('Card checkout is temporarily unavailable.', 'checkout_unavailable', 503);
        }
        if ($funding === 'credits' && ! $subscription) {
            throw new PublicApiException('No editing credit is available for this account.', 'insufficient_credits', 409,
                ['shortfallCents' => $pricing['creditCostCents'], 'availableCreditCents' => 0]);
        }
        $snapshot = ['kind' => 'video_workspace', 'id' => $workspace->id, 'clientId' => $client->id, 'operationId' => $operationId,
            'timelineSha256' => hash('sha256', json_encode($workspace->config['timeline'] ?? null, JSON_THROW_ON_ERROR))];
        $options = ['operationId' => $operationId];
        if (isset($workspace->config['timeline']['continuousReel'])) {
            $options['continuousReel'] = true;
        }
        $quote = ListingStudioQuote::create(['client_id' => $client->id, 'actor_id' => $client->id, 'kind' => 'video', 'service' => 'video',
            'source_kind' => 'video_workspace', 'source_id' => $workspace->id, 'source_snapshot' => $snapshot, 'options' => $options,
            'instructions' => null, 'pricing_snapshot' => $pricing, 'subscription_id' => $subscription?->id,
            'catalog_version' => $pricing['catalogVersion'], 'request_hash' => hash('sha256', json_encode([$snapshot, $pricing], JSON_THROW_ON_ERROR)),
            'expires_at' => now()->addMinutes(15), 'consumed_at' => now()]);
        $order = ListingStudioOrder::create(['client_id' => $client->id, 'actor_id' => $client->id, 'quote_id' => $quote->id,
            'kind' => 'video', 'service' => 'video', 'funding_method' => $funding,
            'funding_status' => $funding === 'credits' ? 'reserved' : 'pending', 'currency' => 'usd',
            'total_cents' => $pricing['totalPriceCents'], 'pricing_snapshot' => $pricing,
            'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', json_encode([$quote->id, $funding], JSON_THROW_ON_ERROR))]);
        ListingStudioOrderItem::create(['order_id' => $order->id, 'client_id' => $client->id, 'kind' => 'video', 'service' => 'video',
            'status' => $funding === 'credits' ? 'processing' : 'awaiting_funding', 'source_kind' => 'video_workspace',
            'source_id' => $workspace->id, 'source_snapshot' => $snapshot, 'options' => $options,
            'processing_attempt_id' => (string) Str::uuid(), 'started_at' => $funding === 'credits' ? now() : null]);
        if ($funding === 'credits') {
            $this->reservations->reserve($order, $subscription, $pricing['creditCostCents']);
        }

        return $order->fresh();
    }

    /** Stripe checkout for a card order that is waiting for payment. */
    public function checkout(StudioWorkspace $workspace, User $client, string $key): array
    {
        $item = $this->liveItem($workspace->id, (string) ($workspace->operation['id'] ?? ''));
        if (! $item || $item->status !== 'awaiting_funding' || (int) $item->client_id !== (int) $client->id) {
            throw new PublicApiException('This video is not waiting for payment.', 'checkout_unavailable', 409);
        }

        return app(StudioCheckoutService::class)->order($client, $item->order_id, $key);
    }

    /** Card payment confirmed (Listing Studio outbox): start the paused job, or refund if it was cancelled. */
    public function startFunded(string $itemId): void
    {
        $item = ListingStudioOrderItem::find($itemId);
        if (! $item || $item->kind !== 'video') {
            return;
        }
        $start = LockedWrite::run(fn () => DB::transaction(function () use ($item) {
            $item = ListingStudioOrderItem::lockForUpdate()->findOrFail($item->id);
            $order = $item->order()->firstOrFail();
            $workspace = StudioWorkspace::lockForUpdate()->find($item->source_id);
            if (! in_array($item->status, ['queued', 'processing'], true) || $order->funding_status !== 'settled') {
                return null;
            }
            $operation = $workspace?->operation ?? [];
            if (! $workspace || ! $workspace->isBusy() || ($operation['id'] ?? null) !== ($item->options['operationId'] ?? null)) {
                // The project was cancelled or changed before the payment arrived.
                app(ListingStudioOrderService::class)->cancelItem($item->id, 'order_cancelled');

                return null;
            }
            if (! empty($operation['awaitingPayment'])) {
                unset($operation['awaitingPayment']);
                $workspace->update(['operation' => $operation, 'version' => $workspace->version + 1]);
            }
            $item->update(['status' => 'processing', 'started_at' => $item->started_at ?? now()]);

            return [$workspace->id, $operation['id'], $operation['attempt'] ?? 1];
        }), 'listing-studio-order');
        if ($start) {
            ProcessStudioVideo::dispatch(...$start);
        }
    }

    /** Every video rendered: capture the credit and mark the order delivered. Call inside the finish transaction. */
    public function complete(string $workspaceId, string $operationId, array $renderIds): void
    {
        $this->assertTransaction();
        $item = $this->liveItem($workspaceId, $operationId);
        if (! $item) {
            return;
        }
        $order = $item->order()->firstOrFail();
        if ($order->funding_method === 'credits' && $order->funding_status === 'reserved') {
            $this->reservations->capture($order);
            $order->update(['funding_status' => 'settled']);
        } elseif ($order->funding_status !== 'settled') {
            $item->update(['status' => 'needs_attention', 'error_code' => 'payment_review']);

            return;
        }
        $item->update(['status' => 'completed', 'progress' => 100, 'completed_at' => now(), 'error_code' => null,
            'output_descriptor' => ['kind' => 'video', 'workspaceId' => $workspaceId, 'operationId' => $operationId, 'renderIds' => array_values($renderIds)]]);
    }

    /** The videos failed or were cancelled: release the credit or refund the card. */
    public function stop(string $workspaceId, string $operationId, string $state): void
    {
        $item = $this->liveItem($workspaceId, $operationId);
        if (! $item) {
            return;
        }
        $orders = app(ListingStudioOrderService::class);
        $state === 'failed' ? $orders->failItem($item->id, 'processing_failed') : $orders->cancelItem($item->id, 'order_cancelled');
    }

    public function liveItem(string $workspaceId, string $operationId): ?ListingStudioOrderItem
    {
        return ListingStudioOrderItem::query()->where('kind', 'video')->where('source_kind', 'video_workspace')
            ->where('source_id', $workspaceId)->whereIn('status', self::LIVE)->latest()->get()
            ->first(fn (ListingStudioOrderItem $item) => ($item->options['operationId'] ?? null) === $operationId);
    }

    public static function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }

    private function closeOthers(string $workspaceId, string $operationId): void
    {
        ListingStudioOrderItem::query()->where('kind', 'video')->where('source_kind', 'video_workspace')
            ->where('source_id', $workspaceId)->whereIn('status', self::LIVE)->get()
            ->reject(fn (ListingStudioOrderItem $item) => ($item->options['operationId'] ?? null) === $operationId)
            ->each(fn (ListingStudioOrderItem $item) => app(ListingStudioOrderService::class)->cancelItem($item->id, 'order_cancelled'));
    }

    private function assertTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Video billing changes run inside the workspace transaction.');
        }
    }
}
