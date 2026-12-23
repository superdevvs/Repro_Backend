<?php

namespace App\Http\Middleware;

use App\Services\ListingStudioAccess;
use Closure;
use Illuminate\Http\Request;

final class EnsureListingStudioEnrollment
{
    public function __construct(private readonly ListingStudioAccess $access) {}

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        abort_unless($user && $user->isAccountEligibleForAuthentication() && $this->access->role($user) !== '', 403);
        if ($this->access->canViewAll($user)) {
            abort_if($request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id'), 403);
        }

        return $next($request);
    }
}
