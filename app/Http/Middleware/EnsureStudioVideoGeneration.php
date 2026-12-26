<?php

namespace App\Http\Middleware;

use App\Services\StudioVideo\VideoGenerationAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureStudioVideoGeneration
{
    public function handle(Request $request, Closure $next): Response
    {
        VideoGenerationAccess::authorize($request->user());

        return $next($request);
    }
}
