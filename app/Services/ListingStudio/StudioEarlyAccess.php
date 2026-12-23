<?php

namespace App\Services\ListingStudio;

use App\Models\ListingStudioCheckoutAttempt as Attempt;
use App\Models\ListingStudioSubscription;
use App\Models\User;
use App\Support\LockedWrite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class StudioEarlyAccess
{
    public const CAMPAIGN = 'listing-studio-early-2026';

    private const MAX_DISMISSALS = 3;

    public function __construct(private readonly ListingStudioCatalogService $catalog) {}

    public static function deadline(): CarbonImmutable
    {
        return CarbonImmutable::parse('2027-01-01 00:00:00', 'America/New_York');
    }

    public static function expiryWindow(): bool
    {
        $cutoff = self::deadline();

        return now()->gte($cutoff) && now()->lt($cutoff->addMinutes(35));
    }

    public function sessionExpiry(): int
    {
        // Stripe requires 30 minutes after creation. Allow 30 seconds for network and clock skew.
        $started = now()->timestamp;

        return max($started + 1830, min($started + 3600, self::deadline()->timestamp));
    }

    private function identity(User $client): array
    {
        return ['client_id' => $client->id, 'campaign' => self::CAMPAIGN];
    }

    private function available(User $client): bool
    {
        return self::deadline()->isFuture()
            && filled(config('listing-studio.early_access_coupon'))
            && config('listing-studio.plans.starter.price_cents') === 4900
            && config('listing-studio.plans.starter.monthly_credit_cents') === 6000
            && str_starts_with((string) config('listing-studio.plans.starter.'.(config('listing-studio.stripe_mode') === 'live' ? 'live_price' : 'test_price')), 'price_')
            && $this->catalog->checkoutAvailable()
            && ! ListingStudioSubscription::where('client_id', $client->id)
                ->where('stripe_account_id', config('listing-studio.stripe_account_id'))
                ->where('livemode', config('listing-studio.stripe_mode') === 'live')
                ->where('status', '!=', 'incomplete_expired')->exists()
            && ! Attempt::where(['client_id' => $client->id, 'kind' => 'subscription', 'status' => 'paid'])->exists();
    }

    public function offer(User $client): ?array
    {
        if (! $this->available($client)) {
            return null;
        }
        $row = DB::table('listing_studio_offer_dismissals')->where($this->identity($client))->first();
        if ($row && ($row->dismissals >= self::MAX_DISMISSALS || $row->last_dismissed_at > now()->subDay()->toDateTimeString())) {
            return null;
        }
        $pending = Attempt::where(['client_id' => $client->id, 'kind' => 'subscription'])
            ->whereNotIn('status', ['expired', 'failed'])->first();
        if ($pending && (data_get($pending->parameters, 'metadata.studio_offer') !== self::CAMPAIGN
            || $pending->status !== 'open' || ! $pending->expires_at?->isFuture())) {
            return null;
        }
        $starter = collect($this->catalog->plans())->firstWhere('code', 'starter');
        $services = collect(config('listing-studio.services'))->filter(fn ($service, $code) =>
            config('listing-studio.paid_services.'.$code) && ($code !== 'holiday' || $this->catalog->holidayAvailable()))->pluck('name')->all();

        return $starter && $services ? ['plan' => $starter + ['firstMonthCents' => $this->discounted($starter['monthlyPriceCents'])], 'services' => $services,
            'humanRevisions' => (bool) config('listing-studio.human_revisions_enabled'),
            'dismissals' => (int) ($row->dismissals ?? 0), 'resume' => (bool) $pending,
            'expiresAt' => self::deadline()->toIso8601String()] : null;
    }

    // Compare-and-set the displayed count. A replay or concurrent tab can consume only one dismissal.
    public function dismiss(User $client, int $expected): array
    {
        if ($expected < 0 || $expected >= self::MAX_DISMISSALS || ! $this->available($client)) {
            return ['recorded' => false];
        }
        $identity = $this->identity($client);
        $changes = ['dismissals' => $expected + 1, 'last_dismissed_at' => now()];
        $written = LockedWrite::run(fn () => $expected === 0
            ? DB::table('listing_studio_offer_dismissals')->insertOrIgnore($identity + $changes)
            : DB::table('listing_studio_offer_dismissals')->where($identity)->where('dismissals', $expected)
                ->where('last_dismissed_at', '<=', now()->subDay())->update($changes), 'studio-offer-dismissal');

        return ['recorded' => (bool) $written];
    }

    public function discounted(int $price): int
    {
        return $price - intdiv($price * 90 + 50, 100);
    }

    public function assertEligible(User $client): void
    {
        if (! $this->available($client)) {
            throw new StudioPaymentException('offer_unavailable', 'Early access is no longer available for this account.');
        }
    }

    public function verify(User $client, array $quote, int $regular, StudioStripeGateway $gateway): array
    {
        $this->assertEligible($client);
        if ($quote['planCode'] !== 'starter' || (int) $quote['firstMonthCents'] !== $this->discounted($regular) || (int) $quote['monthlyPriceCents'] !== $regular) {
            throw new StudioPaymentException('offer_changed', 'The plan price has changed. Refresh before continuing.');
        }
        $id = trim((string) config('listing-studio.early_access_coupon'));
        $coupon = $gateway->coupon($id);
        if (($coupon['id'] ?? null) !== $id || ($coupon['valid'] ?? false) !== true
            || ($coupon['livemode'] ?? null) !== (config('listing-studio.stripe_mode') === 'live')
            || ($coupon['duration'] ?? null) !== 'once' || (float) ($coupon['percent_off'] ?? 0) !== 90.0) {
            throw new StudioPaymentException('offer_unavailable', 'The discount could not be verified. Try again later.', 503);
        }

        return $coupon;
    }
}
