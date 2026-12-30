<?php

namespace Tests\Feature;

use App\Exceptions\StudioProviderException;
use App\Models\StudioWorkspace;
use App\Services\Studio\WorkspaceProviderState;
use App\Services\StudioVideo\ClipPlanner;
use App\Services\StudioVideo\ContinuousReelLoopMedia;
use App\Services\StudioVideo\ContinuousReelMedia;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class ContinuousReelLoopMediaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->dir = storage_path('framework/testing/loop-media-'.Str::uuid());
        File::ensureDirectoryExists($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_rejects_either_untrusted_source_before_downloading_the_other(): void
    {
        Http::fake();
        $media = new ContinuousReelMedia;
        $state = $this->createMock(WorkspaceProviderState::class);
        $state->expects($this->never())->method('assertActive');
        foreach ([['https://fal.media.example.org/clip', 'https://fal.media/end'],
            ['https://v3.fal.media/start', 'https://example.org/end']] as [$source, $ending]) {
            try {
                $media->receiveLoop(new StudioWorkspace, $state, 'key', $source, $ending);
                $this->fail('Unexpected host accepted.');
            } catch (StudioProviderException $e) {
                $this->assertStringContainsString('unexpected delivery address', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_uses_both_endpoints_and_delivers_exactly_720_frames_and_ambient_audio(): void
    {
        $this->tools();
        $this->clip('source.mp4', 600, 24, true);
        $this->clip('ending.mp4', 122, 24, false, true);
        $disk = Storage::fake('studio_reels');
        config(['filesystems.disks.studio_reels.root' => $disk->path('')]);
        $workspace = new StudioWorkspace(['id' => (string) Str::uuid(), 'config' => ['timeline' => ['continuousReel' => ['loop' => true]]]]);
        $state = $this->createMock(WorkspaceProviderState::class);
        $state->expects($this->exactly(2))->method('assertActive');
        $key = hash('sha256', 'loop');
        $start = 'https://v3.fal.media/source.mp4';
        $end = 'https://fal.media/ending.mp4';
        Http::fake([
            $start => fn () => Http::response(File::get($this->dir.'/source.mp4')),
            $end => Http::response(File::get($this->dir.'/ending.mp4')),
        ]);
        $media = new ContinuousReelMedia;
        [$first, $last] = $media->loopFrames($start);
        $this->assertSame('image/jpeg', getimagesizefromstring($first)['mime']);
        $this->assertNotSame($first, $last);
        $media->receiveLoop($workspace, $state, $key, $start, $end);
        $poster = ClipPlanner::framePath($workspace, $key);
        $master = ClipPlanner::clipPath($workspace, $key);
        $this->assertSame($first, $disk->get($poster));
        $this->assertEqualsCanonicalizing([$poster, $master], $disk->allFiles());
        $this->assertLoop($disk->path($master));
        $digest = hash_file('sha256', $disk->path($master));
        $disk->delete($poster);
        $media->reuse($workspace, $state, $key);
        $this->assertSame($digest, hash_file('sha256', $disk->path($master)));
        $this->assertSame([720, 1280, IMAGETYPE_JPEG], array_slice(getimagesize($disk->path($poster)), 0, 3));
        $this->assertEqualsCanonicalizing([$poster, $master], $disk->allFiles());
    }

    public function test_resamples_a_different_native_rate_and_rejects_reversed_endpoints(): void
    {
        $this->tools();
        $this->clip('source.mp4', 625, 25, true);
        $this->clip('ending.mp4', 150, 30, false, true);
        ContinuousReelLoopMedia::finish($this->dir);
        $this->assertLoop($this->dir.'/master.mp4');
        File::delete([...File::glob($this->dir.'/*.jpg'), $this->dir.'/master.mp4']);
        $this->clip('ending.mp4', 120, 24);
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('does not match');
        ContinuousReelLoopMedia::finish($this->dir);
    }

    #[TestWith([25, false, '720x1280', 'ambient audio'])]
    #[TestWith([25, true, '1280x720', 'vertical video'])]
    #[TestWith([24, true, '720x1280', 'vertical video'])]
    #[TestWith([25, true, '720x1280', 'frozen section'])]
    public function test_invalid_primary_does_not_become_another_provider_input(int $seconds, bool $audio, string $size, string $expected): void
    {
        $this->tools();
        $this->encode("color=c=blue:r=24:d={$seconds}:s={$size}", 'source.mp4', $audio);
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage($expected);
        ContinuousReelLoopMedia::frames($this->dir);
    }

    private function tools(): void
    {
        $finder = new ExecutableFinder;
        $ffmpeg = $finder->find('ffmpeg');
        $ffprobe = $finder->find('ffprobe');
        if (! $ffmpeg || ! $ffprobe || ! extension_loaded('gd')) {
            $this->markTestSkipped('Requires local FFmpeg, FFprobe and GD.');
        }
        config(['studio.ffmpeg_path' => $ffmpeg, 'studio.ffprobe_path' => $ffprobe]);
    }

    /** Pan across the same fixed blue and green walls in opposite directions. */
    private function clip(string $name, int $frames, int $rate, bool $audio = false, bool $back = false): void
    {
        $x = '1200*n/'.($frames - 1);
        $move = $back ? '1200-'.$x : $x;
        $this->encode("color=c=0x257c98:s=1920x1280:r={$rate}:d=0.01,drawbox=x=960:y=0:w=960:h=1280:c=0x11ae46:t=fill,".
            "drawgrid=w=180:h=1280:t=24:c=white@0.35,loop=loop=-1:size=1:start=0,setpts=N/({$rate}*TB),".
            "crop=720:1280:{$move}:0,trim=end_frame={$frames}", $name, $audio);
    }

    private function encode(string $video, string $name, bool $audio): void
    {
        $sound = $audio ? ['-f', 'lavfi', '-i', 'sine=frequency=248:duration=25', '-c:a', 'aac'] : [];
        $run = Process::timeout(90)->run([
            config('studio.ffmpeg_path'), '-v', 'error', '-nostdin', '-y', '-f', 'lavfi', '-i', $video, ...$sound,
            '-c:v', 'libx264', '-threads', '2', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', $this->dir.'/'.$name,
        ]);
        $this->assertTrue($run->successful(), $run->errorOutput());
    }

    private function assertLoop(string $master): void
    {
        $probe = Process::timeout(30)->run([
            config('studio.ffprobe_path'), '-v', 'error', '-show_entries',
            'stream=codec_name,width,height,r_frame_rate,nb_frames,channels,duration,sample_rate', '-of', 'json', $master,
        ]);
        $this->assertTrue($probe->successful(), $probe->errorOutput());
        [$v, $a] = json_decode($probe->output(), true, 8, JSON_THROW_ON_ERROR)['streams'];
        $this->assertSame(['h264', 720, 1280, '24/1', '720', 30.0], [
            $v['codec_name'], $v['width'], $v['height'], $v['r_frame_rate'], $v['nb_frames'], (float) $v['duration'],
        ]);
        $this->assertSame(['aac', 2, '48000', 30.0], [$a['codec_name'], $a['channels'], $a['sample_rate'], (float) $a['duration']]);
        $samples = Process::timeout(60)->run([
            config('studio.ffmpeg_path'), '-v', 'error', '-threads', '2', '-i', $master,
            '-an', '-vf', 'select=eq(n\,0)+eq(n\,599)+eq(n\,600)+eq(n\,719),scale=54:96:flags=area,format=gray',
            '-vsync', '0', '-f', 'rawvideo', '-',
        ]);
        $this->assertTrue($samples->successful(), $samples->errorOutput());
        [$first, $last, $next, $finish] = str_split($samples->output(), 54 * 96);
        $this->assertNotSame($first, $last);
        $this->assertNotSame($last, $next);
        $error = 0;
        for ($i = 0; $i < strlen($first); $i++) {
            $error += abs(ord($first[$i]) - ord($finish[$i]));
        }
        $this->assertLessThan(2, $error / strlen($first));
    }
}
