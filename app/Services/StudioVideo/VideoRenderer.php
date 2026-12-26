<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;
use App\Models\BrandState;
use App\Models\StudioMusicTrack;
use App\Models\StudioVideoRender;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\Studio\WorkspaceMediaService;
use App\Services\Studio\WorkspaceVideoAudio;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Renders one finished video (one variant, branded or not) with the same Remotion compositions the
 * editor previews. Photos, generated clips and music are copied into a per-job assets folder and
 * referenced as `static:` files, so the renderer never needs the app's auth or network.
 */
class VideoRenderer
{
    // Remotion multiplies the scale by the frame dimensions and requires exact integers.
    private const SCALE_ARGUMENTS = ['720p' => '0.6666666666666666', '1080p' => '1', '4K' => '2'];

    public function __construct(private WorkspaceMediaService $media, private ClipPlanner $planner, private WorkspaceVideoAudio $audio) {}

    public static function scaleArgument(?string $resolution): ?string
    {
        return self::SCALE_ARGUMENTS[$resolution] ?? null;
    }

    public static function configured(): bool
    {
        $script = config('studio_videos.render.script');
        $bundle = config('studio_videos.render.bundle');

        return filled($script) && filled($bundle) && is_file($script) && is_dir($bundle);
    }

    /** @return array{outputPath: string, posterPath: string, width: int, height: int, durationSeconds: float} */
    public function render(StudioWorkspace $workspace, StudioVideoRender $render): array
    {
        if (isset($workspace->config['timeline']['continuousReel'])) {
            return ContinuousReelMedia::render($workspace);
        }
        if (! self::configured()) {
            throw new StudioProviderException('Video rendering is not set up on this server yet. Your draft and generated clips are saved.');
        }
        $timeline = $workspace->config['timeline'] ?? [];
        $variant = $timeline['variants'][$render->variant] ?? null;
        if (! $variant || empty($variant['clips'])) {
            throw new StudioProviderException('This video has no photos on its timeline.');
        }
        $work = storage_path('app/studio-video-work/'.$render->id);
        File::deleteDirectory($work);
        File::ensureDirectoryExists($work.'/assets');
        try {
            $props = $this->props($workspace, $render, $variant, $timeline['format'] ?? 'landscape', $work.'/assets');
            File::put($work.'/props.json', json_encode($props, JSON_UNESCAPED_SLASHES));

            $command = [
                (string) config('studio_videos.render.node', 'node'), (string) config('studio_videos.render.script'),
                '--bundle', (string) config('studio_videos.render.bundle'), '--assets', $work.'/assets', '--work', $work,
                '--props', $work.'/props.json', '--out', $work.'/video.mp4', '--poster-out', $work.'/poster.jpg',
                '--scale', self::scaleArgument($render->resolution) ?? '1',
            ];
            if ($concurrency = config('studio_videos.render.concurrency')) {
                array_push($command, '--concurrency', (string) $concurrency);
            }
            $result = Process::path($work)->timeout((int) config('studio_videos.render.timeout', 1500))
                ->env(['NODE_ENV' => 'production'])->run($command);
            $lines = array_values(array_filter(explode("\n", trim($result->output()))));
            $summary = json_decode((string) end($lines), true);
            if (! $result->successful() || ! is_array($summary) || empty($summary['ok']) || ! is_file($work.'/video.mp4')) {
                report(new \RuntimeException('Studio video render failed: '.mb_substr($result->errorOutput(), -800)));
                throw new \RuntimeException('The video could not be rendered this time. Retry to try again; generated clips are kept.');
            }

            $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
            $base = "renders/{$workspace->id}/{$render->id}";
            $disk->put($base.'.mp4', fopen($work.'/video.mp4', 'rb'));
            if (is_file($work.'/poster.jpg')) {
                $disk->put($base.'.jpg', File::get($work.'/poster.jpg'));
            }

            return [
                'outputPath' => $base.'.mp4', 'posterPath' => $base.'.jpg',
                'width' => (int) $summary['width'], 'height' => (int) $summary['height'],
                'durationSeconds' => round(((int) $summary['frames']) / 30, 2),
            ];
        } finally {
            File::deleteDirectory($work);
        }
    }

    private function props(StudioWorkspace $workspace, StudioVideoRender $render, array $variant, string $format, string $assets): array
    {
        $items = collect($workspace->media ?? [])->keyBy('id');
        $mediaIds = [];
        foreach ($variant['clips'] as $clip) {
            $mediaIds[] = $clip['mediaId'];
            array_push($mediaIds, ...($clip['effect']['referenceMediaIds'] ?? []));
        }
        $media = [];
        foreach (array_values(array_unique($mediaIds)) as $i => $mediaId) {
            $item = $items[$mediaId] ?? null;
            if (! $item) {
                throw new StudioProviderException('A photo used in the video is no longer in this project. Add it back or remove it from the timeline.');
            }
            File::put("{$assets}/photo-{$i}.jpg", $this->media->bytes($item));
            $media[$mediaId] = ['src' => "static:photo-{$i}.jpg", 'kind' => 'image'];
        }

        $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
        $fingerprints = $this->planner->clipFingerprints($workspace);
        $stills = $this->planner->stills($workspace);
        $clipMedia = [];
        foreach ($variant['clips'] as $clip) {
            $fingerprint = $fingerprints[$clip['id']] ?? null;
            if (! $fingerprint) {
                // A plain photo in a full-width reel shows its extended frame; without one it is cut to the frame as before.
                $frame = isset($stills[$clip['id']]) ? ClipPlanner::framePath($workspace, $stills[$clip['id']]['fit']['key']) : null;
                if ($frame && $disk->exists($frame)) {
                    $name = 'still-'.substr($stills[$clip['id']]['fit']['key'], 0, 16).'.jpg';
                    if (! is_file("{$assets}/{$name}")) {
                        File::put("{$assets}/{$name}", SourceFrame::cut($disk->get($frame), $format));
                    }
                    $clipMedia[$clip['id']] = ['src' => "static:{$name}", 'kind' => 'image'];
                }

                continue;
            }
            $path = ClipPlanner::clipPath($workspace, $fingerprint);
            if (! $disk->exists($path)) {
                throw new StudioProviderException('An AI clip for this video is missing. Retry to generate it again.');
            }
            $name = 'clip-'.substr($fingerprint, 0, 16).'.mp4';
            if (! is_file("{$assets}/{$name}")) {
                File::copy($disk->path($path), "{$assets}/{$name}");
            }
            $clipMedia[$clip['id']] = ['src' => "static:{$name}", 'kind' => 'video'];
        }

        return [
            'variant' => $variant, 'format' => $format, 'media' => $media, 'clipMedia' => (object) $clipMedia,
            'musicSrc' => $this->music($workspace, $variant['audio'] ?? null, $assets),
            'branded' => $render->branding === 'branded',
            'brand' => $render->branding === 'branded' ? self::brand($workspace) : null,
        ];
    }

    private function music(StudioWorkspace $workspace, ?array $audio, string $assets): ?string
    {
        $source = null;
        if (! empty($audio['trackId'])) {
            $track = StudioMusicTrack::query()->where('slug', $audio['trackId'])->where('enabled', true)->first();
            $source = $track ? $this->audio->catalogTrackPath($track) : null;
        } elseif (! empty($audio['uploadId'])) {
            $source = $this->audio->path($workspace, (string) $audio['uploadId']);
        }
        if (! $source) {
            return null;
        }
        $name = 'music.'.(pathinfo($source, PATHINFO_EXTENSION) ?: 'm4a');
        File::copy($source, "{$assets}/{$name}");

        return "static:{$name}";
    }

    /** The agent card and colours, from the team's committed brand and the project owner. */
    public static function brand(StudioWorkspace $workspace): array
    {
        $settings = BrandState::latestCommittedForTeam((int) $workspace->team_id)?->settings ?? [];
        $owner = User::find($workspace->created_by);
        $logo = (string) ($settings['logo'] ?? '');

        return [
            'name' => $owner?->company_name ?? null,
            'agentName' => $owner?->name,
            'phone' => $owner?->phone,
            'email' => $owner?->email,
            'logoUrl' => str_starts_with($logo, 'https://') && ($settings['include_logo'] ?? true) ? $logo : null,
            'primary' => $settings['primary_color'] ?? null,
            'accent' => $settings['secondary_color'] ?? null,
        ];
    }
}
