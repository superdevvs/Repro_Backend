<?php

namespace Tests\Feature;

use App\Exceptions\EnhancementInputException;
use App\Jobs\ProcessMediaEnhancement;
use App\Models\{MediaEnhancement, Shoot, ShootFile, User};
use App\Services\Media\MediaStorage;
use App\Services\MediaEnhance\{HiggsfieldConnection, HiggsfieldVideo, TopazVideo};
use App\Services\Shoots\{MediaEnhancementAccess, MediaEnhancementRequests};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{Http, Storage};
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class HiggsfieldVideoTest extends TestCase
{
    use RefreshDatabase;

    private const WORKSPACE = '22222222-2222-4222-8222-222222222222';
    private const MEDIA = '33333333-3333-4333-8333-333333333333';
    private const JOB = '44444444-4444-4444-8444-444444444444';
    private array $tools = [];
    private string $enhanced = '';
    private string $plan = 'ultra';
    private string $selected = self::WORKSPACE;
    private bool $requireReceipt = false;
    private bool $intent = false;
    private bool $hasModel = true;
    private string $jobStatus = 'completed';
    private ?int $workerRowId = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.topaz.provider' => 'higgsfield', 'services.topaz.enabled' => true,
            'services.topaz.higgsfield_workspace' => self::WORKSPACE, 'services.topaz.higgsfield_max_seconds' => 10,
            'media.local_disk' => 'local', 'media.tiered_storage_enabled' => false, 'media.dual_write' => false, 'media.r2_only' => false]);
        Storage::fake('local');
        $this->mock(HiggsfieldConnection::class, function ($connection) {
            $connection->shouldReceive('connected')->andReturn(true);
            $connection->shouldReceive('accessToken')->andReturn('fixture_grant');
        });
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://upload.higgsfield.ai/test') {
                $this->assertFalse($request->hasHeader('Authorization'));
                $this->assertSame('PUT', $request->method());
                $this->assertGreaterThan(400, strlen($request->body()));
                return Http::response('', 200);
            }
            if ($request->url() === 'https://d8j0ntlcm91z4.cloudfront.net/test') {
                $this->assertFalse($request->hasHeader('Authorization'));
                return Http::response($this->enhanced, 200, ['Content-Type' => 'video/mp4']);
            }
            $this->assertSame('https://mcp.higgsfield.ai/mcp', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.($this->requireReceipt ? 'fixture_grant' : 'candidate')));
            if ($request['method'] === 'notifications/initialized') return Http::response('', 202);
            if ($request['method'] === 'initialize') {
                return Http::response(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => ['protocolVersion' => '2025-06-18']],
                    200, ['Mcp-Session-Id' => 'test-session']);
            }
            $this->assertTrue($request->hasHeader('Mcp-Session-Id', 'test-session'));
            $params = json_decode($request->body(), true)['params'];
            if ($request['method'] === 'tools/list') {
                $names = ['list_workspaces', 'media_upload', 'media_confirm', 'generate_video', 'jobs_wait', 'models_explore'];
                $result = ['tools' => array_map(fn ($name) => ['name' => $name], $names)];
            } else {
                $name = $params['name'];
                $args = $params['arguments'];
                $this->tools[] = $name;
                $data = match ($name) {
                    'list_workspaces' => ['workspaces' => [['id' => $this->selected, 'is_selected' => false, 'plan_type' => $this->plan,
                        'credits' => 100, 'type' => 'private', 'user_role' => 'owner']]],
                    'models_explore' => ['items' => [['id' => $this->hasModel ? 'topaz_video' : 'other', 'output_type' => 'video',
                        'medias' => [['roles' => ['video_references']]], 'parameters' => [['name' => 'resolution', 'options' => ['1080p']]]]]],
                    'media_upload' => ['uploads' => [['method' => 'PUT', 'media_id' => self::MEDIA, 'upload_url' => 'https://upload.higgsfield.ai/test']]],
                    'media_confirm' => ['results' => [['media_id' => self::MEDIA, 'status' => 'confirmed']]],
                    'generate_video' => $this->generate($args),
                    'jobs_wait' => ['jobs' => [['job_id' => self::JOB, 'status' => $this->jobStatus, 'result_url' => 'https://d8j0ntlcm91z4.cloudfront.net/test']]],
                };
                $result = ['content' => [['type' => 'text', 'text' => json_encode($data)]]];
            }
            $payload = json_encode(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result]);
            return Http::response("event: message\ndata: {$payload}\n\n", 200, ['Content-Type' => 'text/event-stream']);
        });
    }

    private function generate(array $args): array
    {
        if ($this->workerRowId) {
            $this->assertNotNull(MediaEnhancement::findOrFail($this->workerRowId)->provider_state['preview']['started_at']);
        } else {
            $this->assertTrue($this->intent);
        }
        $this->assertSame('1080p', $args['params']['resolution']);
        $this->assertSame(['model' => 'prob-4'], $args['params']['enhancement']);
        $this->assertSame([['role' => 'video', 'value' => self::MEDIA]], $args['params']['medias']);
        $this->assertArrayNotHasKey('frame_interpolation', $args['params']);
        return ['results' => [['id' => self::JOB, 'model' => 'topaz_video', 'type' => 'video']]];
    }

    public function test_consent_uses_candidate_grant_and_read_only_workspace_and_model_discovery(): void
    {
        $video = app(HiggsfieldVideo::class);
        $this->assertSame(['plan' => 'ultra', 'workspace_id' => self::WORKSPACE], $video->verifyConnection(self::WORKSPACE, 'candidate'));
        $this->assertSame(['list_workspaces', 'models_explore'], $this->tools);
        $this->hasModel = false;
        $this->expectExceptionMessage('compatible Topaz');
        $video->verifyConnection(self::WORKSPACE, 'candidate');
    }

    public function test_other_workspace_and_stale_grant_cannot_enable_rollout(): void
    {
        $this->selected = self::JOB;
        $this->expectExceptionMessage('differs from the authorized workspace');
        app(HiggsfieldVideo::class)->verifyConnection(self::WORKSPACE, 'candidate');
    }

    public function test_input_limits_run_before_higgsfield_is_contacted(): void
    {
        try {
            app(HiggsfieldVideo::class)->submit('', 'file.mp4', ['duration' => 11], self::WORKSPACE, fn () => null);
            $this->fail('Expected duration check');
        } catch (EnhancementInputException $e) {
            $this->assertStringContainsString('10 seconds', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->expectExceptionMessage('1080p');
        app(HiggsfieldVideo::class)->submit('', 'file.mp4', ['duration' => 2, 'width' => 640, 'height' => 360], self::WORKSPACE, fn () => null);
    }

    public static function durationCases(): array
    {
        return [
            'free inclusive' => [true, 15, 120, true],
            'free half second over' => [true, 15.5, 120, false],
            'Pro inclusive' => [false, 120, 120, true],
            'Pro half second over' => [false, 120.5, 120, false],
            'lowered operator ceiling' => [false, 10.5, 10, false],
        ];
    }

    #[DataProvider('durationCases')]
    public function test_worker_enforces_reserved_tier_before_upload_or_charge(bool $free, float $duration, int $ceiling, bool $accepted): void
    {
        config(['services.topaz.higgsfield_max_seconds' => $ceiling]);
        if (! TopazVideo::enabled()) $this->markTestSkipped('Requires ffmpeg and ffprobe.');
        $user = User::factory()->create(['role' => 'admin']);
        $shoot = Shoot::factory()->create();
        $this->mock(MediaEnhancementAccess::class)->shouldReceive('canUse')->andReturnTrue();
        $source = tempnam(sys_get_temp_dir(), 'hf-duration-');
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=blue:s=1920x1080:r=2',
                '-t', (string) $duration, '-c:v', 'libx264', '-preset', 'ultrafast', '-threads', '2', '-f', 'mp4', $source]))->mustRun();
            app(MediaStorage::class)->put('fixture/tour.mp4', file_get_contents($source));
        } finally {
            @unlink($source);
        }
        $file = ShootFile::create(['shoot_id' => $shoot->id, 'filename' => 'tour.mp4', 'stored_filename' => 'tour.mp4',
            'path' => 'fixture/tour.mp4', 'file_type' => 'video/mp4', 'file_size' => 1000, 'uploaded_by' => $user->id])->fresh();
        $row = MediaEnhancement::create(['user_id' => $user->id, 'shoot_id' => $shoot->id, 'shoot_file_id' => $file->id,
            'source_version' => $file->content_version, 'kind' => 'video', 'status' => 'pending', 'uses_free_allowance' => $free,
            'provider_state' => ['provider' => 'higgsfield', 'workspace' => self::WORKSPACE]]);
        $this->requireReceipt = true;
        $this->jobStatus = 'processing';
        $this->workerRowId = $row->id;
        $job = new ProcessMediaEnhancement($row->id);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $row->refresh();
        if ($accepted) {
            $this->assertSame('processing', $row->status);
            $this->assertSame(self::JOB, $row->provider_state['preview']['id']);
            $this->assertSame(1, array_count_values($this->tools)['generate_video']);
        } else {
            $this->assertSame('failed', $row->status);
            $this->assertStringContainsString(TopazVideo::maxDurationSeconds(! $free).' seconds', $row->error);
            $this->assertArrayNotHasKey('preview', $row->provider_state);
            $this->assertSame(1, app(MediaEnhancementRequests::class)->remaining($user, 'video'));
            Http::assertNothingSent();
        }
    }

    public function test_real_hevc_result_is_delivered_as_browser_h264_with_source_audio_and_frame_count(): void
    {
        if (! TopazVideo::enabled()) $this->markTestSkipped('Requires ffmpeg and ffprobe.');
        $this->requireReceipt = true;
        $original = tempnam(sys_get_temp_dir(), 'hf-source-');
        $hevc = tempnam(sys_get_temp_dir(), 'hf-hevc-');
        $output = null;
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=blue:s=1920x1080:r=24',
                '-f', 'lavfi', '-i', 'sine=frequency=880', '-t', '0.5', '-c:v', 'libx264', '-threads', '2', '-c:a', 'aac', '-f', 'mp4', $original]))->mustRun();
            (new Process(['ffmpeg', '-v', 'error', '-y', '-i', $original, '-an', '-c:v', 'libx265', '-preset', 'ultrafast',
                '-x265-params', 'pools=1:frame-threads=1:log-level=error', '-f', 'mp4', $hevc]))->mustRun();
            $this->enhanced = file_get_contents($hevc);
            app(MediaStorage::class)->put('fixture/tour.mp4', file_get_contents($original));
            $file = new ShootFile(['filename' => 'tour.mp4', 'path' => 'fixture/tour.mp4']);
            $videos = app(TopazVideo::class);
            $receipt = $videos->submit($file, function () { $this->intent = true; }, 'higgsfield', self::WORKSPACE);
            $this->assertSame(self::JOB, $receipt['id']);
            config(['services.topaz.provider' => 'fal', 'services.topaz.enabled' => false]);
            $this->assertSame('completed', $videos->status(self::JOB, 'higgsfield', $receipt['workspace']));
            $output = $videos->download(self::JOB, $file, 'higgsfield', $receipt['workspace']);
            $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_name,width,height,avg_frame_rate,nb_frames,pix_fmt', '-of', 'json', $output]);
            $streams = json_decode($probe->mustRun()->getOutput(), true)['streams'];
            $this->assertSame(['h264', 'aac'], array_column($streams, 'codec_name'));
            $packets = fn ($path) => (new Process(['ffmpeg', '-v', 'error', '-i', $path, '-map', '0:a:0', '-c:a', 'copy',
                '-f', 'hash', '-hash', 'sha256', '-']))->mustRun()->getOutput();
            $this->assertSame($packets($original), $packets($output));
            $this->assertEquals([1920, 1080, '24/1', 12, 'yuv420p'],
                [$streams[0]['width'], $streams[0]['height'], $streams[0]['avg_frame_rate'], $streams[0]['nb_frames'], $streams[0]['pix_fmt']]);
            $this->assertSame(1, array_count_values($this->tools)['generate_video']);
        } finally {
            @unlink($original);
            @unlink($hevc);
            if ($output) @unlink($output);
        }
    }
}

