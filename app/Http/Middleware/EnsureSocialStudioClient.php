<?php

namespace App\Http\Middleware;

use App\Exceptions\PublicApiException;
use Closure;
use Illuminate\Http\Request;

final class EnsureSocialStudioClient
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user || $user->role !== 'client' || ! $user->isAccountEligibleForAuthentication()
            || $request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id')) {
            throw new PublicApiException('Use your own active client account to access Social Media Studio.', 'account_ineligible', 403);
        }

        return $next($request);
    }
}
