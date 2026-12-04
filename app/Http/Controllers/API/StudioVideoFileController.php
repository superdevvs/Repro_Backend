<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\StudioVideoRender;
use App\Models\StudioWorkspace;
use App\Services\Media\LocalMediaDelivery;
use App\Services\StudioVideo\ClipPlanner;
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

        return $this->serve($delivery, $path, $name, $kind === 'poster' ? 'image/jpeg' : 'video/mp4', $request->boolean('download'));
    }

    public function clip(string $workspace, string $fingerprint, LocalMediaDelivery $delivery): Response
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/', $fingerprint) === 1, 404);
        $record = StudioWorkspace::query()->findOrFail($workspace);

        return $this->serve($delivery, ClipPlanner::clipPath($record, $fingerprint), 'clip.mp4', 'video/mp4', false);
    }

    /** Signed links for a workspace's renders and generated clips, for the workspace response. */
    public static function links(StudioWorkspace $workspace, ClipPlanner $planner): array
    {
        $expires = now()->addHours(self::LINK_HOURS);
        $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
        $clips = [];
        foreach ($planner->clipFingerprints($workspace) as $clipId => $fingerprint) {
            if ($disk->exists(ClipPlanner::clipPath($workspace, $fingerprint))) {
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

    private function serve(LocalMediaDelivery $delivery, ?string $path, string $name, string $type, bool $download): Response
    {
        $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
        abort_unless($path && $disk->exists($path), 404);
        $headers = ['Content-Type' => $type, 'Cache-Control' => 'private, max-age=3600'];
        if (! $download) {
            $headers['Content-Disposition'] = 'inline; filename="'.$name.'"';
        }

        return $delivery->forPath($disk->path($path), $name, $headers, null);
    }
}
