<?php

namespace App\Services\LightboxAi;

use App\Exceptions\PublicApiException;
use App\Models\{ListingStudioSubscription, User};

class GenerationBilling
{
    public static function offer(User $actor, bool $freeAllowance): ?array
    {
        if (! $freeAllowance || $actor->role !== 'client' || ! $actor->isAccountEligibleForAuthentication()
            || request()->attributes->get('is_impersonating') || filled(request()->header('X-Impersonate-User-Id'))) {
            return null;
        }

        // Starter shares the free lightbox limit. Existing subscribers (including accounts
        // awaiting payment) manage their plan in Studio instead of starting another purchase.
        $subscribed = ListingStudioSubscription::where('client_id', $actor->id)->where('livemode', true)
            ->whereNotIn('status', ['canceled', 'incomplete_expired'])->exists();

        return $subscribed ? null : ['plan' => 'free'];
    }

    public static function exhausted(User $actor, bool $freeAllowance, string $tool, string $message, int $status): PublicApiException
    {
        return new PublicApiException($message, 'generation_limit_reached', $status,
            ['tool' => $tool, 'billing' => self::offer($actor, $freeAllowance)]);
    }
}
