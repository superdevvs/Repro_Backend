<?php

namespace App\Services\MediaEnhance;

use App\Exceptions\EnhancementInputException;
use App\Models\ShootFile;
use App\Services\FalService;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\Process;
use Symfony\Component\Process\ExecutableFinder;

class TopazVideo
{
    private const MODEL = 'topaz/upscale/video/precision';
    private const MAX_BYTES = 1073741824;

    public function __construct(private FalService $fal, private EnhancementSource $source, private MediaStorage $media) {}

    public static function enabled(): bool
    {
        if (! config('services.topaz.enabled') || ! filled(config('services.fal.key')) || config('services.fal.key') === 'PASTE_YOUR_FAL_KEY_HERE') {
            return false;
        }
        foreach (['ffmpeg', 'ffprobe'] as $binary) {
            $path = config('studio.'.$binary.'_path', $binary);
            if (! (is_file($path) && is_executable($path)) && ! (new ExecutableFinder)->find($path)) return false;
        }
        return true;
    }

    public function submit(ShootFile $file, callable $beforeSubmission): array
    {
        $this->requireSetup();
        return $this->source->read($file, false, function (string $path, string $key) use ($beforeSubmission) {
            try { $probe = $this->inspect($path); }
            catch (\Throwable) { throw new EnhancementInputException('The video could not be read. Check the source file before retrying.'); }
            if ($probe['duration'] > 300) throw new EnhancementInputException('Video enhancement supports clips up to five minutes.');
            $url = $this->media->signedAppUrl($key, 3600);
            $beforeSubmission();
            $id = $this->fal->submitModel(self::MODEL, [
                'video_url' => $url,
                'model' => 'Proteus', 'upscale_factor' => 1, 'H264_output' => true,
            ]);
            return ['id' => $id, 'original' => true];
        });
    }

    public function status(string $id): string
    {
        $this->requireSetup();
        return match ($this->fal->modelStatus(self::MODEL, $id)) {
            'COMPLETED' => 'completed',
            'FAILED', 'CANCELLED', 'CANCELED', 'ERROR' => 'failed',
            default => 'processing',
        };
    }

    /** Return a verified MP4 with the source audio, owned by the caller. */
    public function download(string $id, ShootFile $file): string
    {
        $this->requireSetup();
        $url = $this->fal->modelVideoResult(self::MODEL, $id);
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])
            || ! ($host === 'fal.media' || str_ends_with($host, '.fal.media'))) {
            throw new RuntimeException('Unexpected video result location.');
        }
        $download = tempnam(sys_get_temp_dir(), 'topaz-source-');
        $result = tempnam(sys_get_temp_dir(), 'topaz-output-');
        try {
            $response = Http::timeout(180)->withOptions([
                'allow_redirects' => false, 'sink' => $download,
                'progress' => static function ($total, $downloaded) {
                    if (max($total, $downloaded) > self::MAX_BYTES) throw new RuntimeException('Video result exceeds the output limit.');
                },
            ])->get($url);
            if (! $response->successful()) throw new RuntimeException('Could not retrieve the enhanced video.');
            $this->source->read($file, false, function (string $original) use ($download, $result) {
                $source = $this->inspect($original);
                $enhanced = $this->inspect($download);
                if ($enhanced['codec'] !== 'h264' || $source['width'] !== $enhanced['width'] || $source['height'] !== $enhanced['height']
                    || abs($source['fps'] - $enhanced['fps']) > 0.1 || abs($source['duration'] - $enhanced['duration']) > 0.5) {
                    throw new RuntimeException('The enhanced video does not match the source layout or timing.');
                }
                // Map the original soundtrack explicitly. The provider may return a silent video.
                $command = new Process([config('studio.ffmpeg_path', 'ffmpeg'), '-nostdin', '-v', 'error', '-y',
                    '-protocol_whitelist', 'file,pipe', '-i', $download, '-protocol_whitelist', 'file,pipe', '-i', $original,
                    '-map', '0:v:0', '-map', '1:a?', '-c:v', 'copy', '-c:a', 'aac', '-b:a', '256k', '-movflags', '+faststart', '-f', 'mp4', $result]);
                $command->setTimeout(120)->mustRun();
                if (filesize($result) > self::MAX_BYTES || $this->inspect($result)['audio'] !== $source['audio']) {
                    throw new RuntimeException('Could not preserve the video soundtrack in the output.');
                }
            });
            return $result;
        } catch (\Throwable $e) {
            @unlink($result);
            throw $e;
        } finally {
            @unlink($download);
        }
    }

    private function inspect(string $path): array
    {
        $probe = new Process([config('studio.ffprobe_path', 'ffprobe'), '-v', 'error', '-protocol_whitelist', 'file,pipe',
            '-show_entries', 'format=duration:stream=codec_type,codec_name,width,height,avg_frame_rate', '-of', 'json', $path]);
        $probe->setTimeout(60)->mustRun();
        $data = json_decode($probe->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        $streams = collect($data['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        $duration = (float) ($data['format']['duration'] ?? 0);
        [$frames, $seconds] = array_pad(explode('/', (string) ($video['avg_frame_rate'] ?? '0/1')), 2, 1);
        if (! $video || ! is_finite($duration) || $duration <= 0 || ! (float) $seconds || ! (float) $frames) {
            throw new RuntimeException('The source must contain a readable, timed video stream.');
        }
        return ['duration' => $duration, 'codec' => $video['codec_name'], 'width' => $video['width'], 'height' => $video['height'],
            'fps' => $frames / $seconds, 'audio' => $streams->where('codec_type', 'audio')->count()];
    }

    private function requireSetup(): void
    {
        if (! self::enabled()) throw new RuntimeException('Video enhancement is awaiting provider setup.');
    }
}

