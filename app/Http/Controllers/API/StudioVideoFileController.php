<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\StudioVideoRender;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\Media\LocalMediaDelivery;
use App\Services\Studio\StudioClientAccess;
use App\Services\Studio\WorkspaceReadAccess;
use App\Services\StudioVideo\ClipPlanner;
use App\Services\StudioVideo\ContinuousReelFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams finished videos, posters and generated clips. Video elements cannot send the API's auth
 * header, so the workspace response carries short-lived signed links instead (signed middleware).
 */
class StudioVideoFileController extends Controller
{
    private const LINK_HOURS = 6;

    public function render(Request $request, string $workspace, string $render, string $kind, LocalMediaDelivery $delivery): Response
    {
        $record = StudioVideoRender::query()->where('workspace_id', $workspace)->whereKey($render)->where('status', 'completed')->firstOrFail();
        $path = $kind === 'poster' ? $record->poster_path : $record->output_path;
        $name = $kind === 'poster' ? 'poster.jpg' : 'listing-video-'.($record->variant + 1).($record->branding === 'branded' ? '-branded' : '').'.mp4';

        return $this->serve($delivery, $workspace, $path, $name, $kind === 'poster' ? 'image/jpeg' : 'video/mp4', $request->boolean('download'));
    }

    public function clip(string $workspace, string $fingerprint, LocalMediaDelivery $delivery): Response
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $fingerprint) === 1, 404);
        $record = StudioWorkspace::query()->findOrFail($workspace);

        return $this->serve($delivery, $workspace, ClipPlanner::clipPath($record, $fingerprint), 'clip.mp4', 'video/mp4', false);
    }

    /** Signed links for a workspace's renders and generated clips, for the workspace response. */
    public static function links(StudioWorkspace $workspace, ClipPlanner $planner): array
    {
        $expires = now()->addHours(self::LINK_HOURS);
        $clips = [];
        foreach ($planner->clipFingerprints($workspace) as $clipId => $fingerprint) {
            if (ClipPlanner::hasClip($workspace, $fingerprint) && self::canShareFile($workspace, ClipPlanner::clipPath($workspace, $fingerprint))) {
                $clips[$clipId] = URL::temporarySignedRoute('studio.videos.clip-file', $expires, ['workspace' => $workspace->id, 'fingerprint' => $fingerprint]);
            }
        }
        $renders = [];
        foreach ($workspace->outputs ?? [] as $output) {
            if (($output['kind'] ?? null) !== 'video' || empty($output['renderId'])) {
                continue;
            }
            $params = ['workspace' => $workspace->id, 'render' => $output['renderId']];
            $renders[$output['renderId']] = [
                'url' => URL::temporarySignedRoute('studio.videos.render-file', $expires, $params + ['kind' => 'video']),
                'downloadUrl' => URL::temporarySignedRoute('studio.videos.render-file', $expires, $params + ['kind' => 'video', 'download' => 1]),
                'posterUrl' => URL::temporarySignedRoute('studio.videos.render-file', $expires, $params + ['kind' => 'poster']),
            ];
        }

        return ['clips' => $clips, 'renders' => $renders];
    }

    private static function canShareFile(StudioWorkspace $workspace, string $path): bool
    {
        if (! str_starts_with($path, ContinuousReelFiles::PREFIX)) {
            return true;
        }
        // A continuous clip is the entire master. It reaches the private cache before
        // delivery and payment commit. Only completed operations enter the history.
        // Match the exact path so older delivered takes still work after a caption edit.
        $completed = array_column($workspace->history ?? [], 'id');

        return $completed && StudioVideoRender::query()->where('workspace_id', $workspace->id)
            ->whereIn('operation_id', $completed)->where('status', 'completed')
            ->where(str_ends_with($path, '.jpg') ? 'poster_path' : 'output_path', $path)->exists();
    }

    private function serve(LocalMediaDelivery $delivery, string $workspace, ?string $path, string $name, string $type, bool $download): Response
    {
        $reel = $path && str_starts_with($path, ContinuousReelFiles::PREFIX);
        if ($reel) {
            // A previously signed link must stop working when a rep loses the
            // listing or a photo/plan is withdrawn, even within its six hours.
            abort_unless(str_starts_with($path, ContinuousReelFiles::PREFIX.$workspace.'/') && ContinuousReelFiles::exists($path), 404);
            $project = StudioWorkspace::findOrFail($workspace);
            abort_unless(self::canShareFile($project, $path), 404);
            $owner = User::findOrFail($project->created_by);
            abort_unless($owner->isAccountEligibleForAuthentication() && ! StudioClientAccess::isPaused($owner)
                && (in_array($owner->role, ['admin', 'superadmin', 'editing_manager', 'editor', 'client'], true) || MarketingStudioAccess::rep($owner)), 404);
            app(WorkspaceReadAccess::class)->authorize($project, $owner);
        }
        $disk = Storage::disk($reel ? 'studio_reels' : config('studio_videos.disk', 'studio_videos'));
        abort_unless($path && $disk->exists($path), 404);
        $headers = ['Content-Type' => $type, 'Cache-Control' => $reel ? 'private, no-store' : 'private, max-age=3600'];
        if (! $download) {
            $headers['Content-Disposition'] = 'inline; filename="'.$name.'"';
        }

        return $delivery->forPath($disk->path($path), $name, $headers, null);
    }
}
