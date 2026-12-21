<?php

namespace App\Http\Middleware;

use App\Exceptions\PublicApiException;
use App\Models\User;
use App\Services\ListingStudio\ListingStudioClientAccess;
use Closure;
use Illuminate\Http\Request;

class EnsureListingStudioClient
{
    private const PREVIEW_ROUTES = [
        'listing-studio.client.catalog',
        'listing-studio.client.account',
        'listing-studio.client.transactions',
        'listing-studio.client.orders.index',
        'listing-studio.client.orders.show',
        'listing-studio.client.orders.preview',
    ];

    public function handle(Request $request, Closure $next)
    {
        $client = $request->user();
        $impersonating = $request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id');
        if (! $client instanceof User || ($impersonating && ! $this->canPreview($request, $client))) {
            throw new PublicApiException('Use your own client account to access Listing Studio.', 'account_ineligible', 403);
        }
        ListingStudioClientAccess::assert($client);

        return $next($request);
    }

    private function canPreview(Request $request, User $client): bool
    {
        // Only ImpersonationMiddleware establishes the original actor and swaps both guards.
        $actor = $request->attributes->get('original_admin_user');

        return $request->attributes->get('is_impersonating') === true
            && $actor instanceof User && $actor->role === 'superadmin' && $actor->isAccountEligibleForAuthentication()
            && $request->header('X-Impersonate-User-Id') === (string) $client->getKey()
            && $request->getRealMethod() === 'GET' && $request->isMethod('GET')
            && $request->routeIs(...self::PREVIEW_ROUTES);
    }
}
