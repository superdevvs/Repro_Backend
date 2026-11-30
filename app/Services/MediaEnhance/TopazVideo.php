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
    private const MAX_SECONDS = 300;
    private const FREE_MAX_SECONDS = 15;
    private const PRO_MAX_SECONDS = 120;

    public function __construct(private FalService $fal, private EnhancementSource $source, private MediaStorage $media,
        private HiggsfieldVideo $higgsfield) {}

    public static function selectedProvider(): string
    {
        return (string) config('services.topaz.provider', 'fal');
    }

    public static function maxDurationSeconds(?bool $pro, ?string $provider = null): int
    {
        $limit = match ($pro) {
            true => self::PRO_MAX_SECONDS,
            false => self::FREE_MAX_SECONDS,
            null => self::MAX_SECONDS, // Internal calls without a customer reservation.
        };
        if (($provider ?? self::selectedProvider()) === 'higgsfield') {
            return min($limit, max(0, (int) config('services.topaz.higgsfield_max_seconds')));
        }
        return $limit;
    }

    private static function binary(string $name): string
    {
        return config('services.topaz.'.$name.'_path') ?: config('studio.'.$name.'_path', $name);
    }

    public static function enabled(): bool
    {
        return config('services.topaz.enabled') && self::available(self::selectedProvider());
    }

    private static function available(string $provider): bool
    {
        $configured = match ($provider) {
            'fal' => filled(config('services.fal.key')) && config('services.fal.key') !== 'PASTE_YOUR_FAL_KEY_HERE',
            'higgsfield' => \Illuminate\Support\Str::isUuid((string) config('services.topaz.higgsfield_workspace'))
                && (int) config('services.topaz.higgsfield_max_seconds') > 0
                && (int) config('services.topaz.higgsfield_concurrency') > 0 && app(HiggsfieldConnection::class)->connected(),
            default => false,
        };
        if (! $configured) return false;
        foreach (['ffmpeg', 'ffprobe'] as $binary) {
            $path = self::binary($binary);
            if (! (is_file($path) && is_executable($path)) && ! (new ExecutableFinder)->find($path)) return false;
        }
        return true;
    }

    public function submit(ShootFile $file, callable $beforeSubmission, string $provider = 'fal', string $workspace = '', ?bool $pro = null): array
    {
        if ($provider !== self::selectedProvider() || ! self::enabled()
            || ($provider === 'higgsfield' && $workspace !== config('services.topaz.higgsfield_workspace'))) {
            throw new EnhancementInputException('Video enhancement is awaiting provider setup.');
        }
        return $this->source->read($file, false, function (string $path, string $key) use ($file, $beforeSubmission, $provider, $workspace, $pro) {
            try { $probe = $this->inspect($path); }
            catch (\Throwable) { throw new EnhancementInputException('The video could not be read. Check the source file before retrying.'); }
            if ($provider === 'higgsfield') return $this->higgsfield->submit($path, $file->filename, $probe, $workspace, $beforeSubmission, $pro);
            $limit = self::maxDurationSeconds($pro, $provider);
            if ($probe['duration'] > $limit) throw new EnhancementInputException("Video enhancement supports clips up to {$limit} seconds.");
            $url = $this->media->signedAppUrl($key, 3600);
            $beforeSubmission();
            $id = $this->fal->submitModel(self::MODEL, [
                'video_url' => $url,
                'model' => 'Proteus', 'upscale_factor' => 1, 'H264_output' => true,
            ]);
            return ['id' => $id, 'original' => true];
        });
    }

    public function status(string $id, string $provider = 'fal', string $workspace = ''): string
    {
        if ($provider === 'higgsfield') {
            $result = $this->higgsfield->result($id, $workspace);
            if (($result['status'] ?? null) === 'lookup_failed' && ($result['retryable'] ?? true) === false) {
                // The submission was acknowledged but its billing outcome is unknown.
                return 'unresolved';
            }
            return match ($result['status'] ?? '') {
                'completed' => 'completed',
                'failed', 'canceled', 'nsfw', 'ip_detected' => 'failed',
                default => 'processing',
            };
        }
        if ($provider !== 'fal') throw new RuntimeException('Unknown video enhancement provider.');
        return match ($this->fal->modelStatus(self::MODEL, $id)) {
            'COMPLETED' => 'completed',
            'FAILED', 'CANCELLED', 'CANCELED', 'ERROR' => 'failed',
            default => 'processing',
        };
    }

    /** Return a verified MP4 with the source audio, owned by the caller. */
    public function download(string $id, ShootFile $file, string $provider = 'fal', string $workspace = ''): string
    {
        $url = match ($provider) {
            'fal' => $this->fal->modelVideoResult(self::MODEL, $id),
            'higgsfield' => $this->higgsfield->result($id, $workspace)['result_url'] ?? '',
            default => throw new RuntimeException('Unknown video enhancement provider.'),
        };
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])
            || ($provider === 'fal' ? ! ($host === 'fal.media' || str_ends_with($host, '.fal.media'))
                : ! $this->higgsfield->isTrustedUrl($url, 'result'))) {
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
            $this->source->read($file, false, function (string $original) use ($download, $result, $provider) {
                $source = $this->inspect($original);
                $enhanced = $this->inspect($download);
                $higgsfield = $provider === 'higgsfield';
                if (! in_array($enhanced['codec'], $higgsfield ? ['h264', 'hevc'] : ['h264'], true)
                    || ! $this->matchingVideo($source, $enhanced)) {
                    throw new RuntimeException('The enhanced video does not match the source layout or timing.');
                }
                // Map the original soundtrack explicitly. The provider may return a silent video.
                $videoEncoding = $higgsfield
                    ? ['-c:v', 'libx264', '-preset', 'veryfast', '-crf', '18', '-pix_fmt', 'yuv420p', '-tag:v', 'avc1', '-threads', '2']
                    : ['-c:v', 'copy'];
                $audioEncoding = $source['all_aac'] ? ['-c:a', 'copy'] : ['-c:a', 'aac', '-b:a', '256k'];
                $command = new Process([self::binary('ffmpeg'), '-nostdin', '-v', 'error', '-y',
                    '-protocol_whitelist', 'file,pipe', '-i', $download, '-protocol_whitelist', 'file,pipe', '-i', $original,
                    '-map', '0:v:0', '-map', '1:a?', ...$videoEncoding, ...$audioEncoding, '-movflags', '+faststart', '-f', 'mp4', $result]);
                // Higgsfield outputs require H.264 encoding. Leave at least six minutes of the ten-minute job for I/O and verification.
                $timeout = $higgsfield ? min(240, max(120, (int) ceil($source['duration'] * 2))) : 120;
                $command->setTimeout($timeout)->mustRun();
                $final = $this->inspect($result);
                if (filesize($result) > self::MAX_BYTES || $final['codec'] !== 'h264' || $final['audio'] !== $source['audio']
                    || ! $this->matchingVideo($source, $final)) {
                    throw new RuntimeException('Could not preserve the source video and soundtrack in the output.');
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
        $probe = new Process([self::binary('ffprobe'), '-v', 'error', '-protocol_whitelist', 'file,pipe',
            '-show_entries', 'format=duration:stream=codec_type,codec_name,width,height,avg_frame_rate,nb_frames', '-of', 'json', $path]);
        $probe->setTimeout(60)->mustRun();
        $data = json_decode($probe->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        $streams = collect($data['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        $duration = (float) ($data['format']['duration'] ?? 0);
        [$frames, $seconds] = array_pad(explode('/', (string) ($video['avg_frame_rate'] ?? '0/1')), 2, 1);
        if (! $video || ! is_finite($duration) || $duration <= 0 || ! (float) $seconds || ! (float) $frames) {
            throw new RuntimeException('The source must contain a readable, timed video stream.');
        }
        $audio = $streams->where('codec_type', 'audio');
        return ['duration' => $duration, 'codec' => $video['codec_name'], 'width' => $video['width'], 'height' => $video['height'],
            'frames' => (int) ($video['nb_frames'] ?? 0), 'fps' => $frames / $seconds,
            'audio' => $audio->count(), 'all_aac' => $audio->every(fn ($stream) => ($stream['codec_name'] ?? '') === 'aac')];
    }

    private function matchingVideo(array $source, array $enhanced): bool
    {
        return $source['width'] === $enhanced['width'] && $source['height'] === $enhanced['height']
            && abs($source['fps'] - $enhanced['fps']) <= 0.1 && abs($source['duration'] - $enhanced['duration']) <= 0.5
            && (! $source['frames'] || ! $enhanced['frames'] || $source['frames'] === $enhanced['frames']);
    }
}

