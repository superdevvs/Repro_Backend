<?php

namespace App\Http\Middleware;

use App\Exceptions\PublicApiException;
use App\Services\MarketingStudio\MarketingStudioAccess;
use Closure;
use Illuminate\Http\Request;

final class EnsureMarketingStudioAccount
{
    public function handle(Request $request, Closure $next, ?string $scope = null)
    {
        $user = $request->user();
        if (! MarketingStudioAccess::eligible($user)
            || ($scope === 'staff' && ! MarketingStudioAccess::staff($user))
            || $request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id')) {
            throw new PublicApiException('Use your own authorized account to access Marketing Studio.', 'account_ineligible', 403);
        }

        return $next($request);
    }
}
