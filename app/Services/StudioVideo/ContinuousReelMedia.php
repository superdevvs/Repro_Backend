<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;
use App\Models\StudioWorkspace;
use App\Services\Studio\WorkspaceProviderState;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/** Receive a whole take privately. Neither pending nor rejected outputs are playable or reusable. */
final class ContinuousReelMedia
{
    private const MAX_BYTES = 256 * 1024 * 1024;

    public function receive(StudioWorkspace $workspace, WorkspaceProviderState $state, string $fingerprint, string $url): void
    {
        $this->withSources($url, null, function (string $dir) use ($workspace, $state, $fingerprint): void {
            $this->finish($dir);
            $this->publish($dir, $workspace, $state, $fingerprint);
        });
    }

    /** @return array{0:string,1:string} Original first and last frames as JPEG bytes. */
    public function loopFrames(string $url): array
    {
        return $this->withSources($url, null, fn (string $dir) => ContinuousReelLoopMedia::frames($dir));
    }

    public function receiveLoop(StudioWorkspace $workspace, WorkspaceProviderState $state, string $fingerprint, string $url, string $endingUrl): void
    {
        $this->withSources($url, $endingUrl, function (string $dir) use ($workspace, $state, $fingerprint): void {
            ContinuousReelLoopMedia::finish($dir);
            $this->publish($dir, $workspace, $state, $fingerprint);
        });
    }

    private function withSources(string $url, ?string $endingUrl, Closure $process): mixed
    {
        $sources = ['source.mp4' => $url];
        if ($endingUrl !== null) {
            $sources['ending.mp4'] = $endingUrl;
        }
        foreach ($sources as $address) {
            if (! preg_match('~^https://(?:[a-z0-9-]+\.)*fal\.media/~iD', $address)) {
                throw new StudioProviderException('The video service returned an unexpected delivery address.');
            }
        }
        $dir = storage_path('app/private/studio/reel-work/'.Str::uuid());
        File::ensureDirectoryExists($dir, 0700);
        try {
            foreach ($sources as $file => $address) {
                $this->download($address, $dir.'/'.$file);
            }

            return $process($dir);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function publish(string $dir, StudioWorkspace $workspace, WorkspaceProviderState $state, string $fingerprint): void
    {
        $state->assertActive();
        $disk = ContinuousReelFiles::disk();
        $path = ClipPlanner::clipPath($workspace, $fingerprint);
        $poster = ClipPlanner::framePath($workspace, $fingerprint);
        $staging = $path.'.'.Str::uuid().'.tmp';
        try {
            // The clip is also the render. Publish its cache key only after every check passes.
            if (! $disk->put($poster, File::get($dir.'/poster.jpg'), 'private')
                || ! $disk->put($staging, fopen($dir.'/master.mp4', 'rb'), 'private')
                || ! $disk->move($staging, $path)) {
                throw new RuntimeException('Could not save the finished Reel.');
            }
        } finally {
            $disk->delete($staging);
        }
    }

    private function download(string $url, string $path): void
    {
        try {
            $response = Http::withoutRedirecting()->connectTimeout(15)->timeout(240)
                ->withOptions(['progress' => static function ($size, $received): void {
                    if (max($size, $received) > self::MAX_BYTES) {
                        throw new StudioProviderException('The Reel exceeds the supported video size.');
                    }
                }])->sink($path)->get($url);
        } catch (ConnectionException) {
            // No signed delivery URLs or customer input in logs.
            throw new RuntimeException('The finished Reel could not be downloaded yet.');
        }
        if (! $response->successful() || ! is_file($path) || ! filesize($path)) {
            throw new RuntimeException('The finished Reel could not be downloaded yet.');
        }
        if (filesize($path) > self::MAX_BYTES) {
            throw new StudioProviderException('The Reel exceeds the supported video size.');
        }
    }

    /** Preserve the original H.264 frames. Only the ambient track is remixed. */
    public function finish(string $dir): void
    {
        $input = ['-protocol_whitelist', 'file,pipe', '-format_whitelist', 'mov', '-i', $dir.'/source.mp4'];
        $probe = Process::timeout(30)->run([
            config('studio.ffprobe_path'), '-v', 'error', '-show_entries',
            'stream=codec_type,codec_name,width,height,duration', '-of', 'json', ...$input,
        ]);
        $streams = collect(json_decode($probe->output(), true)['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        $audio = $streams->firstWhere('codec_type', 'audio');
        if (! $probe->successful() || ($video['codec_name'] ?? '') !== 'h264' || $video['width'] !== 720 || $video['height'] !== 1280
            || abs((float) ($video['duration'] ?? 0) - ContinuousReel::SECONDS) > 0.1) {
            throw new StudioProviderException('The returned Reel did not pass the 30-second vertical video check.');
        }
        if (! $audio || (float) ($audio['duration'] ?? 0) < 29.75) {
            throw new StudioProviderException('The Reel is missing its ambient audio. The take was held for review.');
        }

        $ffmpeg = [config('studio.ffmpeg_path'), '-v', 'error', '-nostdin', '-xerror', '-threads', '2', '-filter_threads', '1'];
        $scan = Process::timeout(180)->run([
            ...$ffmpeg, ...$input, '-map_metadata', '-1', '-map', '0:v:0', '-map', '0:a:0', '-c:v', 'copy',
            '-af', 'highpass=f=28,loudnorm=I=-19:LRA=9:TP=-2:print_format=none,aresample=48000,apad,atrim=end=30,afade=t=in:d=0.05,afade=t=out:st=29.6:d=0.4',
            '-c:a', 'aac', '-ac', '2', '-b:a', '160k', '-movflags', '+faststart', $dir.'/master.mp4',
            '-map', '0:v:0', '-an', '-vf',
            "scale=162:288:flags=area,freezedetect=n=0.001:d=2.5,select='gte(scene,0)',signalstats,metadata=mode=print:file=-",
            '-f', 'null', '-',
        ]);
        if (! $scan->successful() || ! is_file($dir.'/master.mp4')) {
            throw new StudioProviderException('The full Reel could not be decoded. The take was held for review.');
        }
        ContinuousReelMotion::check($scan->output());
        $poster = Process::timeout(30)->run([
            ...$ffmpeg, '-ss', '1.5', ...$input, '-frames:v', '1', '-q:v', '2', $dir.'/poster.jpg',
        ]);
        if (! $poster->successful() || ! is_file($dir.'/poster.jpg')) {
            throw new RuntimeException('The Reel poster could not be saved yet.');
        }
    }

    public static function render(StudioWorkspace $workspace): array
    {
        $fingerprint = array_key_first(ContinuousReel::plan($workspace));
        $clip = ClipPlanner::clipPath($workspace, $fingerprint);
        $poster = ClipPlanner::framePath($workspace, $fingerprint);
        $disk = ContinuousReelFiles::disk();
        if (! $disk->exists($clip) || ! $disk->exists($poster)) {
            throw new StudioProviderException('The master Reel is unavailable. Retry to resume the existing order.');
        }

        return ['outputPath' => $clip, 'posterPath' => $poster, 'width' => 720, 'height' => 1280, 'durationSeconds' => ContinuousReel::SECONDS];
    }
}
