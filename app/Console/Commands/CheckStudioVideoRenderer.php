<?php

namespace App\Console\Commands;

use App\Services\StudioVideo\VideoRenderer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Renders a short test video through the configured renderer exactly as a render job does (same
 * node, script, bundle, per-job assets folder, concurrency and timeout) and reports how long it took.
 * Uses no provider calls, credits or database rows. Run it as the queue worker's user.
 */
class CheckStudioVideoRenderer extends Command
{
    protected $signature = 'studio-videos:check-renderer
        {--seconds=12 : Length of the test video}
        {--resolution=1080p : 720p, 1080p or 4K}';

    protected $description = 'Render a short test video with the Listing Studio video renderer and report timing.';

    private const SCALE = ['720p' => 2 / 3, '1080p' => 1.0, '4K' => 2.0];

    /** 16x9 slate-grey PNG; every clip uses it, so the check needs no stored media. */
    private const PHOTO = 'iVBORw0KGgoAAAANSUhEUgAAABAAAAAJCAIAAAC0SDtlAAAAE0lEQVR4nGNIyKshCTGMahgUGgDdmrmhUQ5MFgAAAABJRU5ErkJggg==';

    public function handle(): int
    {
        if (! VideoRenderer::configured()) {
            $this->error('The renderer is not configured: set STUDIO_VIDEOS_RENDER_SCRIPT and STUDIO_VIDEOS_BUNDLE to existing paths, then run php artisan config:cache.');
            $this->line('script: '.(config('studio_videos.render.script') ?: '(unset)'));
            $this->line('bundle: '.(config('studio_videos.render.bundle') ?: '(unset)'));

            return self::FAILURE;
        }
        $resolution = (string) $this->option('resolution');
        if (! isset(self::SCALE[$resolution])) {
            $this->error('Resolution must be 720p, 1080p or 4K.');

            return self::INVALID;
        }
        $seconds = max(3, min(60, (int) $this->option('seconds')));

        $work = storage_path('app/studio-video-work/check-'.Str::lower(Str::random(10)));
        File::ensureDirectoryExists($work.'/assets');
        try {
            File::put($work.'/assets/photo.png', base64_decode(self::PHOTO));
            File::put($work.'/props.json', json_encode($this->props($seconds), JSON_UNESCAPED_SLASHES));
            $command = [
                (string) config('studio_videos.render.node', 'node'), (string) config('studio_videos.render.script'),
                '--bundle', (string) config('studio_videos.render.bundle'), '--assets', $work.'/assets', '--work', $work,
                '--props', $work.'/props.json', '--out', $work.'/video.mp4', '--poster-out', $work.'/poster.jpg',
                '--scale', (string) self::SCALE[$resolution],
            ];
            if ($concurrency = config('studio_videos.render.concurrency')) {
                array_push($command, '--concurrency', (string) $concurrency);
            }
            $this->info("Rendering a {$seconds} s {$resolution} test video…");
            $started = microtime(true);
            $result = Process::path($work)->timeout((int) config('studio_videos.render.timeout', 1500))
                ->env(['NODE_ENV' => 'production'])->run($command);
            $elapsed = microtime(true) - $started;
            $lines = array_values(array_filter(explode("\n", trim($result->output()))));
            $summary = json_decode((string) end($lines), true);

            if (! $result->successful() || ! is_array($summary) || empty($summary['ok']) || ! is_file($work.'/video.mp4')) {
                $this->error('The test render failed.');
                $this->line(mb_substr(trim($result->errorOutput()), -2000));

                return self::FAILURE;
            }

            $this->table(['Check', 'Result'], [
                ['Output', "{$summary['width']}x{$summary['height']}, {$summary['frames']} frames, ".round(filesize($work.'/video.mp4') / 1048576, 1).' MB'],
                ['Poster', is_file($work.'/poster.jpg') ? 'yes' : 'missing'],
                ['Render time', round($elapsed, 1).' s ('.round($elapsed / $seconds, 1).' s per second of video)'],
                ['Estimated 30 s video', '~'.(int) ceil($elapsed / $seconds * 30).' s'],
            ]);

            return self::SUCCESS;
        } finally {
            File::deleteDirectory($work);
        }
    }

    /** A timeline shaped like a real one: a few photos, two transitions and two text styles. */
    private function props(int $seconds): array
    {
        $count = max(1, (int) round($seconds / 3));
        $clips = [];
        for ($i = 1; $i <= $count; $i++) {
            $clips[] = ['id' => "c{$i}", 'mediaId' => 'photo', 'duration' => round($seconds / $count, 2), 'crop' => null, 'effect' => null, 'linkedToNext' => false];
        }
        $transitions = [];
        foreach (array_slice($clips, 0, -1) as $i => $clip) {
            $transitions[] = ['afterClipId' => $clip['id'], 'type' => $i % 2 ? 'push' : 'dissolve', 'duration' => 0.6];
        }

        return [
            'variant' => [
                'name' => 'Renderer check', 'clips' => $clips, 'transitions' => $transitions, 'audio' => null,
                'text' => [
                    ['id' => 't1', 'content' => "Renderer check\nListing Studio", 'start' => 0.3, 'duration' => 2.4, 'style' => 'listing-intro', 'position' => 'center'],
                    ['id' => 't2', 'content' => '4 Beds | 3 Baths | 2,450 Sq Ft', 'start' => max(0.5, $seconds - 3.0), 'duration' => 2.4, 'style' => 'stat-row', 'position' => 'bottom'],
                ],
            ],
            'format' => 'landscape',
            'media' => ['photo' => ['src' => 'static:photo.png', 'kind' => 'image']],
            'clipMedia' => (object) [],
            'musicSrc' => null,
            'branded' => false,
            'brand' => null,
        ];
    }
}
