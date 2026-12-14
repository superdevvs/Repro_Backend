<?php

namespace Tests\Feature;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class StudioVideoRendererCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/renderer-check-'.uniqid());
        File::ensureDirectoryExists($this->dir.'/bundle');
        File::put($this->dir.'/render.mjs', '// test');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_it_explains_missing_configuration(): void
    {
        config(['studio_videos.render.script' => null, 'studio_videos.render.bundle' => null]);
        Process::fake();

        $this->artisan('studio-videos:check-renderer')
            ->expectsOutputToContain('STUDIO_VIDEOS_RENDER_SCRIPT')
            ->assertFailed();
        Process::assertNothingRan();
    }

    public function test_it_renders_a_test_video_like_a_render_job(): void
    {
        config([
            'studio_videos.render.node' => '/opt/node',
            'studio_videos.render.script' => $this->dir.'/render.mjs',
            'studio_videos.render.bundle' => $this->dir.'/bundle',
            'studio_videos.render.concurrency' => 2,
        ]);
        $seen = null;
        Process::fake(function (PendingProcess $process) use (&$seen) {
            $seen = $process;
            $command = $process->command;
            $at = fn (string $flag) => $command[array_search($flag, $command, true) + 1];
            $props = json_decode(File::get($at('--props')), true);
            if (! File::exists($at('--assets').'/photo.png') || count($props['variant']['clips']) !== 2) {
                return Process::result('', 'bad job', 1);
            }
            File::put($at('--out'), str_repeat('x', 2048));
            File::put($at('--poster-out'), 'jpg');

            return Process::result("progress 100%\n".json_encode(['ok' => true, 'frames' => 180, 'width' => 1280, 'height' => 720]));
        });

        $this->artisan('studio-videos:check-renderer', ['--seconds' => 6, '--resolution' => '720p'])
            ->expectsOutputToContain('Rendering a 6 s 720p test video')
            ->assertSuccessful();

        $this->assertSame('/opt/node', $seen->command[0]);
        $this->assertContains('--concurrency', $seen->command);
        $this->assertSame('0.6666666666666666', $seen->command[array_search('--scale', $seen->command, true) + 1]);
        $this->assertSame([], glob(storage_path('app/studio-video-work/check-*')) ?: [], 'the work folder is removed');
    }

    public function test_it_reports_a_failed_render(): void
    {
        config(['studio_videos.render.script' => $this->dir.'/render.mjs', 'studio_videos.render.bundle' => $this->dir.'/bundle']);
        Process::fake(fn () => Process::result('', 'Failed to launch the browser process: libnss3.so missing', 1));

        $this->artisan('studio-videos:check-renderer')
            ->expectsOutputToContain('libnss3.so')
            ->assertFailed();
    }
}
