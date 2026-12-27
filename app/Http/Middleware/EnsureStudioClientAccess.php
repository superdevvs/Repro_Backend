<?php

namespace App\Http\Middleware;

use App\Http\Controllers\API\StudioProviderSettingsController;
use App\Http\Controllers\API\StudioVideoCatalogController;
use App\Http\Controllers\API\StudioWorkspaceController;
use App\Http\Controllers\API\StudioWorkspaceSourceController;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\Studio\StudioClientAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStudioClientAccess
{
    private const REP_VIDEO_ACTIONS = [
        StudioProviderSettingsController::class => ['capabilities'],
        StudioVideoCatalogController::class => ['index', 'previewMusic', 'previewReel', 'floorplans', 'floorplanDiagram', 'validateTimeline'],
        StudioWorkspaceSourceController::class => ['searchShoots', 'shootMedia', 'filePreview', 'upload', 'uploadPreview', 'resolve'],
        StudioWorkspaceController::class => [
            'index', 'store', 'show', 'update', 'download', 'cancel', 'generate',
            'videoPrice', 'videoCheckout', 'videoScenes', 'videoNotification', 'uploadAudio', 'audioLibrary', 'previewAudio', 'deleteAudio',
        ],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        StudioClientAccess::authorize($user);
        // The impersonation middleware replaces both guards with the target. Check
        // the initiating account before granting any target-side video action.
        if ($request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id')) {
            $original = $request->attributes->get('original_admin_user');
            abort_unless(in_array($original?->role, ['admin', 'superadmin'], true), 403);
        }
        if (! in_array($user?->role, ['admin', 'superadmin', 'editing_manager', 'editor', 'client'], true)) {
            // A secondary rep role never grants access, and new staff actions default to denied.
            $route = $request->route();
            abort_unless($user && MarketingStudioAccess::rep($user)
                && ! $request->attributes->get('is_impersonating') && ! $request->hasHeader('X-Impersonate-User-Id')
                && in_array($route->getActionMethod(), self::REP_VIDEO_ACTIONS[$route->getControllerClass()] ?? [], true), 403);
        }

        return $next($request);
    }
}
