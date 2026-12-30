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

    /** Check an existing master before authorizing payment. Do not turn damaged
     * footage into a new generation or run a full decode in an HTTP request.
     */
    public static function checkCachedMaster(StudioWorkspace $workspace): void
    {
        $reservation = ContinuousReel::reservation($workspace);
        if (! $reservation['reuse']) {
            return;
        }
        $path = ClipPlanner::clipPath($workspace, $reservation['fingerprint']);
        try {
            self::probe(ContinuousReelFiles::disk()->path($path));
        } catch (StudioProviderException) {
            abort(409, 'The saved Reel could not be read. Ask the team to restore it before placing another order.');
        }
    }

    private static function input(string $path): array
    {
        return ['-protocol_whitelist', 'file,pipe', '-format_whitelist', 'mov', '-i', $path];
    }

    private static function probe(string $path): void
    {
        $probe = Process::timeout(30)->run([
            config('studio.ffprobe_path'), '-v', 'error', '-show_entries',
            'stream=codec_type,codec_name,width,height,duration', '-of', 'json', ...self::input($path),
        ]);
        $streams = collect(json_decode($probe->output(), true)['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        $audio = $streams->firstWhere('codec_type', 'audio');
        if (! $probe->successful() || ($video['codec_name'] ?? '') !== 'h264' || ($video['width'] ?? null) !== 720 || ($video['height'] ?? null) !== 1280
            || abs((float) ($video['duration'] ?? 0) - ContinuousReel::SECONDS) > 0.1) {
            throw new StudioProviderException('The returned Reel did not pass the 30-second vertical video check.');
        }
        if (! $audio || (float) ($audio['duration'] ?? 0) < 29.75) {
            throw new StudioProviderException('The Reel is missing its ambient audio. The take was held for review.');
        }
    }

    /** The MP4 is the paid asset. Repair a lost poster locally, preserving the
     * exact first frame for loops and the normal 1.5-second opening for tours.
     */
    public function reuse(StudioWorkspace $workspace, WorkspaceProviderState $state, string $fingerprint): void
    {
        $disk = ContinuousReelFiles::disk();
        $master = $disk->path(ClipPlanner::clipPath($workspace, $fingerprint));
        $poster = ClipPlanner::framePath($workspace, $fingerprint);
        $repair = ! $disk->exists($poster) || ! self::validPoster($disk->get($poster));
        self::probe($master);
        $time = ! empty($workspace->config['timeline']['continuousReel']['loop']) ? '0' : '1.5';
        // Decode through the last frame even when the early poster frame is valid.
        $result = Process::timeout(180)->run([
            config('studio.ffmpeg_path'), '-v', 'error', '-nostdin', '-xerror', '-threads', '2', '-filter_threads', '1',
            ...self::input($master), '-map', '0:v:0', '-map', '0:a:0', '-f', 'null', '-',
            ...($repair ? ['-map', '0:v:0', '-ss', $time, '-frames:v', '1', '-c:v', 'mjpeg',
                '-threads', '1', '-q:v', '2', '-f', 'image2pipe', 'pipe:1'] : []),
        ]);
        $jpeg = rtrim($result->output(), "\r\n");
        if (! $result->successful() || ($repair && ! self::validPoster($jpeg))) {
            throw new StudioProviderException('The saved Reel could not be decoded. Ask the team to restore it.');
        }
        if (! $repair) {
            return;
        }
        $state->assertActive();
        $temporary = $poster.'.'.Str::uuid().'.tmp';
        try {
            if (! $disk->put($temporary, $jpeg, 'private') || ! $disk->move($temporary, $poster)) {
                throw new RuntimeException('The Reel poster could not be restored yet.');
            }
        } finally {
            $disk->delete($temporary);
        }
    }

    private static function validPoster(?string $bytes): bool
    {
        if (! $bytes || ! str_ends_with($bytes, "\xff\xd9")) {
            return false;
        }
        $size = @getimagesizefromstring($bytes);

        return $size && $size[0] === 720 && $size[1] === 1280 && $size[2] === IMAGETYPE_JPEG
            && @imagecreatefromstring($bytes) !== false;
    }

    /** Preserve the original H.264 frames. Only the ambient track is remixed. */
    public function finish(string $dir): void
    {
        $input = self::input($dir.'/source.mp4');
        self::probe($dir.'/source.mp4');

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
