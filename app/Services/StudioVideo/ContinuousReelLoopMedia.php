<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/** Join a 25s take to its 5s return. All paths are inside one private work directory. */
final class ContinuousReelLoopMedia
{
    private const SCAN = "scale=162:288:flags=area,freezedetect=n=0.001:d=2.5,select='gte(scene,0)',signalstats,metadata=mode=print:file=-";

    /** Inspect the first take before authorizing the return shot. */
    public static function frames(string $dir): array
    {
        $count = self::probe($dir.'/source.mp4', 25);
        self::edges($dir, $count, false, true);

        return [File::get($dir.'/first.jpg'), File::get($dir.'/last.jpg')];
    }

    public static function finish(string $dir): void
    {
        $main = self::probe($dir.'/source.mp4', 25);
        $ending = self::probe($dir.'/ending.mp4', 5);
        self::edges($dir, $main, false);
        self::edges($dir, $ending, true);
        self::match($dir.'/last.jpg', $dir.'/join.jpg');
        self::match($dir.'/return.jpg', $dir.'/first.jpg');

        // Frame 599 already shows the first pose of the return. Its last pose is
        // replaced by the actual opening frame from the decoded source, not a JPEG.
        $body = self::clock($main, 600);
        $arc = self::clock($ending, 121);
        $graph = "[0:v:0]{$body},split[main][head];".
            '[head]trim=end_frame=1,setpts=PTS-STARTPTS[first];'.
            "[1:v:0]{$arc},trim=start_frame=1:end_frame=120,setpts=PTS-STARTPTS[back];".
            '[main][back][first]concat=n=3:v=1:a=0,settb=1/24,setpts=N[v];'.
            // Only the primary take provides sound. Extend its own ambience across
            // the silent return, then ease back through zero at the repeat point.
            '[0:a:0]aresample=48000,asetpts=PTS-STARTPTS,apad,atrim=end=25,asplit[bed][tail];'.
            '[tail]atrim=start=19.5,asetpts=PTS-STARTPTS[extra];'.
            '[bed][extra]acrossfade=d=0.5,highpass=f=28,loudnorm=I=-19:LRA=9:TP=-2,'.
            'aresample=48000,apad,atrim=end=30,afade=t=in:d=0.08,afade=t=out:st=29.82:d=0.18[a]';
        $master = $dir.'/master.mp4';
        $encode = Process::timeout(240)->run([
            ...self::ffmpeg(), ...self::input($dir.'/source.mp4'), ...self::input($dir.'/ending.mp4'),
            '-filter_complex_threads', '1', '-filter_complex', $graph, '-map', '[v]', '-map', '[a]',
            '-map_metadata', '-1', '-map_chapters', '-1', '-r', '24', '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
            '-threads', '2', '-preset', 'veryfast', '-crf', '16', '-g', '48',
            '-c:a', 'aac', '-ac', '2', '-ar', '48000', '-b:a', '160k', '-movflags', '+faststart', $master,
        ]);
        if (! $encode->successful() || ! is_file($master)) {
            throw new StudioProviderException('The Reel loop could not be assembled. The take was held for review.');
        }

        $scan = Process::timeout(180)->run([
            ...self::ffmpeg(), ...self::input($master), '-map', '0:v:0', '-map', '0:a:0',
            '-vf', self::SCAN, '-f', 'null', '-',
        ]);
        if (! $scan->successful() || substr_count($scan->output(), 'lavfi.scene_score=') !== 720) {
            throw new StudioProviderException('The full 30-second loop could not be checked. The take was held for review.');
        }
        ContinuousReelMotion::check($scan->output());
        if (! File::copy($dir.'/first.jpg', $dir.'/poster.jpg')) {
            throw new RuntimeException('The Reel poster could not be saved yet.');
        }
    }

    private static function input(string $path): array
    {
        return ['-protocol_whitelist', 'file,pipe', '-format_whitelist', 'mov', '-threads', '2', '-i', $path];
    }

    private static function ffmpeg(): array
    {
        return [config('studio.ffmpeg_path'), '-v', 'error', '-nostdin', '-xerror', '-filter_threads', '1'];
    }

    private static function probe(string $path, int $seconds): int
    {
        $probe = Process::timeout(30)->run([
            config('studio.ffprobe_path'), '-v', 'error', '-show_entries',
            'stream=codec_type,codec_name,width,height,duration,nb_frames,sample_aspect_ratio:stream_side_data=rotation',
            '-of', 'json', ...self::input($path),
        ]);
        $streams = collect(json_decode($probe->output(), true)['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        $count = (int) ($video['nb_frames'] ?? 0);
        if (! $probe->successful() || $streams->where('codec_type', 'video')->count() !== 1
            || ($video['codec_name'] ?? '') !== 'h264' || ($video['width'] ?? 0) !== 720 || ($video['height'] ?? 0) !== 1280
            || ! in_array($video['sample_aspect_ratio'] ?? '1:1', ['1:1', 'N/A'], true)
            || collect($video['side_data_list'] ?? [])->contains(fn ($item) => (int) ($item['rotation'] ?? 0) !== 0)
            || abs((float) ($video['duration'] ?? 0) - $seconds) > 0.15
            || $count < $seconds * 12 || $count > $seconds * 61) {
            throw new StudioProviderException("The {$seconds}-second loop segment did not pass the vertical video check.");
        }
        $audio = $streams->firstWhere('codec_type', 'audio');
        if ($seconds === 25 && (float) ($audio['duration'] ?? 0) < 24.75) {
            throw new StudioProviderException('The Reel is missing its ambient audio. The take was held for review.');
        }

        return $count;
    }

    /** Span the requested number of samples including both endpoints, even for a 122-frame return. */
    private static function clock(int $count, int $target): string
    {
        $last = $count - 1;
        $ticks = 1000 * ($target - 1);

        return "settb=1/24000,setpts=round(N*{$ticks}/{$last}),tpad=stop_mode=clone:stop=1,".
            "fps=24:round=up,trim=end_frame={$target},setpts=N/(24*TB),setsar=1,format=yuv420p";
    }

    private static function edges(string $dir, int $count, bool $ending, bool $inspect = false): void
    {
        $file = $ending ? 'ending' : 'source';
        $first = $dir.($ending ? '/join.jpg' : '/first.jpg');
        $last = $dir.($ending ? '/return.jpg' : '/last.jpg');
        $scan = $inspect ? ['-map', '0:v:0', '-map', '0:a:0', '-vf', self::clock($count, 600).','.self::SCAN, '-f', 'null', '-'] : [];
        $extract = Process::timeout(180)->run([
            ...self::ffmpeg(), ...self::input($dir.'/'.$file.'.mp4'), ...$scan,
            '-map', '0:v:0', '-frames:v', '1', '-q:v', '2', $first,
            '-map', '0:v:0', '-vf', 'select=eq(n\,'.($count - 1).')', '-frames:v', '1', '-q:v', '2', $last,
        ]);
        if (! $extract->successful() || ! is_file($first) || ! is_file($last) || ! filesize($first) || ! filesize($last)) {
            throw new StudioProviderException('The loop reference frames could not be decoded. The take was held for review.');
        }
        if ($inspect) {
            ContinuousReelMotion::check($extract->output());
        }
    }

    /** Compare color as well as luma. Small JPEG and video encoding changes are expected. */
    private static function match(string $a, string $b): void
    {
        $one = self::thumbnail($a);
        $two = self::thumbnail($b);
        $sum = $changed = 0;
        for ($y = 0; $y < 96; $y++) {
            for ($x = 0; $x < 54; $x++) {
                $p = imagecolorat($one, $x, $y);
                $q = imagecolorat($two, $x, $y);
                $delta = abs(($p >> 16) - ($q >> 16)) + abs((($p >> 8) & 255) - (($q >> 8) & 255)) + abs(($p & 255) - ($q & 255));
                $sum += $delta;
                $changed += (int) ($delta > 120);
            }
        }
        if ($sum > 54 * 96 * 3 * 14 || $changed > 54 * 96 * 0.12) {
            throw new StudioProviderException('The return shot does not match the Reel endpoints. The take was held for review.');
        }
    }

    private static function thumbnail(string $path): \GdImage
    {
        $frame = @imagecreatefromjpeg($path);
        if (! $frame) {
            throw new StudioProviderException('A loop reference frame could not be read.');
        }
        $small = imagecreatetruecolor(54, 96);
        imagecopyresampled($small, $frame, 0, 0, 0, 0, 54, 96, imagesx($frame), imagesy($frame));

        return $small;
    }
}
