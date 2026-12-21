<?php

namespace App\Jobs;

use App\Models\ListingStudioCheckoutAttempt as Attempt;
use App\Services\ListingStudio\StudioCheckoutService;
use App\Services\ListingStudio\StudioEarlyAccess;
use App\Services\ListingStudio\StudioPaymentSync;
use App\Services\ListingStudio\StudioStripeGateway;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class ExpireStudioEarlyCheckout implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // Each subsequent sweep starts with a fresh provider read. No blind POST retries.
    public int $tries = 1;

    public int $timeout = 100;

    public int $uniqueFor = 120;

    public function __construct(public readonly string $attemptId) {}

    public function uniqueId(): string
    {
        return $this->attemptId;
    }

    public static function candidates(): Builder
    {
        return Attempt::query()->where([
            'account_id' => config('listing-studio.stripe_account_id'),
            'livemode' => config('listing-studio.stripe_mode') === 'live',
            'kind' => 'subscription', 'plan_code' => 'starter', 'amount_cents' => 490, 'currency' => 'usd',
            'parameters->metadata->studio_offer' => StudioEarlyAccess::CAMPAIGN,
        ])->whereIn('status', ['submitting', 'awaiting_reconciliation', 'open'])
            ->where('submission_started_at', '>=', StudioEarlyAccess::deadline()->subMinutes(62)->utc())
            ->whereNotNull('customer_id')->whereNull('order_id')->whereColumn('client_id', 'actor_id');
    }

    public function handle(StudioCheckoutService $checkout, StudioStripeGateway $gateway, StudioPaymentSync $sync): void
    {
        if (! StudioEarlyAccess::expiryWindow()) {
            return;
        }
        $attempt = self::candidates()->find($this->attemptId);
        if (! $attempt || data_get($attempt->parameters, 'metadata.studio_checkout_attempt') !== $attempt->id
            || data_get($attempt->parameters, 'metadata.studio_monthly_cents') !== '4900'
            || data_get($attempt->parameters, 'customer') !== $attempt->customer_id
            || ! filled(data_get($attempt->parameters, 'discounts.0.coupon'))) {
            return;
        }

        try {
            $checkout->assertIdentity($attempt);
            $checkout->verifyAccount();
            $id = $attempt->session_id ?? $this->findCreatedSession($attempt, $gateway);
            if (! is_string($id) || ! preg_match('/^cs_[A-Za-z0-9_]+$/D', $id)) {
                return;
            }

            $session = $gateway->checkout($id);
            if (($session['id'] ?? null) !== $id || ! is_array($session['line_items'] ?? null)) {
                return;
            }
            // Verifies account/mode, customer, both attempt references, campaign, price, quantity and discount.
            $sync->reconcileCheckout($attempt, $session, readOnly: true);
            if ($session['status'] === 'open') {
                if (($session['payment_status'] ?? null) !== 'unpaid' || ! StudioEarlyAccess::expiryWindow()
                    || ! self::candidates()->whereKey($attempt->id)->where(fn ($q) => $q
                        ->whereNull('session_id')->orWhere('session_id', $id))->exists()) {
                    return;
                }
                try {
                    $gateway->expireCheckout($id, 'studio-early-expire-'.hash('sha256', $attempt->id.'|'.$id));
                } catch (Throwable) {
                    // A simultaneous payment or lost response must be resolved through a new canonical GET.
                }
                $session = $gateway->checkout($id);
                if (($session['id'] ?? null) !== $id || ! is_array($session['line_items'] ?? null)) {
                    return;
                }
                $sync->reconcileCheckout($attempt, $session, readOnly: true);
            }

            // Payment completion still requires a verified webhook for credit and activation.
            if (in_array($session['status'], ['expired', 'complete'], true)) {
                $sync->reconcileCheckout($attempt, $session);
            }
        } catch (Throwable $failure) {
            // Keep credentials, URLs and provider responses out of logs. Next minute rechecks unresolved attempts.
            logger()->error('Studio campaign expiry could not confirm a session.', ['failure' => $failure::class]);
        }
    }

    private function findCreatedSession(Attempt $attempt, StudioStripeGateway $gateway): ?string
    {
        // A missing create response is not permission to replay creation. Only read this customer's recent sessions.
        $page = $gateway->checkouts($attempt->customer_id, $attempt->submission_started_at->subMinutes(5)->timestamp);
        if (($page['has_more'] ?? null) !== false || ! is_array($page['data'] ?? null)) {
            return null;
        }
        $matches = collect($page['data'])->filter(fn ($row) => data_get($row, 'metadata.studio_checkout_attempt') === $attempt->id);

        return $matches->count() === 1 ? data_get($matches->first(), 'id') : null;
    }
}
