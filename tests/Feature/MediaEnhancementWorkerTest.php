<?php

namespace Tests\Feature;

use App\Jobs\ProcessMediaEnhancement;
use App\Models\{MediaEnhancement, Shoot, ShootFile, ShootFileVersion, User};
use App\Services\MediaEnhance\TopazVideo;
use App\Services\Media\MediaStorage;
use App\Services\Shoots\{MediaEnhancementAccess, MediaEnhancementStack};
use App\Services\Studio\HdrExposureFusion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, Http, Queue, Storage};
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MediaEnhancementWorkerTest extends TestCase
{
    use RefreshDatabase;

    private MediaEnhancement $row;
    private ShootFile $file;
    private string $original;
    private string $web;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['media.local_disk' => 'local', 'media.tiered_storage_enabled' => false, 'media.dual_write' => false,
            'media.r2_only' => false, 'media.read_from_r2' => false, 'services.autoenhance.api_key' => 'test',
            'services.autoenhance.base_url' => 'https://api.autoenhance.ai', 'services.autoenhance.dev_mode' => false,
            'services.topaz.enabled' => false]);
        Storage::fake('local');
        Storage::fake('media_enhancements');
        Storage::fake('studio_media_enhancements', config('filesystems.disks.studio_media_enhancements'));
        $user = User::factory()->create(['role' => 'admin']);
        $shoot = Shoot::factory()->create();
        $original = UploadedFile::fake()->image('original.jpg', 80, 64);
        $web = UploadedFile::fake()->image('web.jpg', 40, 32);
        $this->original = file_get_contents($original->getRealPath());
        $this->web = file_get_contents($web->getRealPath());
        $media = app(MediaStorage::class);
        $media->put('fixture/original.jpg', $this->original);
        $media->put('fixture/web.jpg', $this->web);
        $this->file = ShootFile::create(['shoot_id' => $shoot->id, 'filename' => 'kitchen.jpg', 'stored_filename' => 'original.jpg',
            'path' => 'fixture/original.jpg', 'storage_path' => 'fixture/original.jpg', 'web_path' => 'fixture/web.jpg', 'file_type' => 'image/jpeg',
            'mime_type' => 'image/jpeg', 'file_size' => strlen($this->original), 'media_type' => 'raw', 'workflow_stage' => 'todo',
            'scan_status' => 'clean', 'uploaded_by' => $user->id])->fresh();
        $this->row = MediaEnhancement::create(['user_id' => $user->id, 'shoot_id' => $shoot->id, 'shoot_file_id' => $this->file->id,
            'source_version' => $this->file->content_version, 'kind' => 'photo', 'status' => 'pending', 'uses_free_allowance' => true]);
        $this->mock(MediaEnhancementAccess::class, function ($access) {
            $access->shouldReceive('canUse', 'canApply', 'canPublish')->andReturnTrue();
            $access->shouldReceive('kind')->andReturn('photo');
        });
    }

    private function tick(): void
    {
        app()->call([new ProcessMediaEnhancement($this->row->id), 'handle']);
        $this->row->refresh();
    }

    private function makeBracket(): ShootFile
    {
        $this->file->update(['bracket_group' => 1, 'sequence' => 1]);
        $second = $this->file->replicate();
        $second->forceFill(['filename' => 'kitchen-2.jpg', 'storage_path' => 'fixture/second.jpg', 'path' => 'fixture/second.jpg', 'sequence' => 2])->save();
        app(MediaStorage::class)->put('fixture/second.jpg', $this->web);
        $this->file->shoot->update(['bracket_mode' => 2]);
        $snapshot = app(MediaEnhancementStack::class)->snapshot(collect([$this->file->fresh(), $second->fresh()]));
        $this->row->update(['provider_state' => ['photo_stack' => $snapshot]]);
        return $second;
    }

    public function test_stack_uses_each_original_in_order_and_reuses_one_merged_upload_for_review_and_export(): void
    {
        $second = $this->makeBracket();
        $merged = UploadedFile::fake()->image('fused.jpg', 76, 60)->getContent();
        $this->mock(HdrExposureFusion::class)->shouldReceive('merge')->once()->andReturnUsing(function ($frames, $maxEdge) use ($merged) {
            $row = $this->row->fresh();
            $this->assertSame('processing', $row->status);
            $this->assertSame('merging', $row->provider_state['photo_phase']);
            $this->assertArrayNotHasKey('preview', $row->provider_state);
            $this->assertNull($maxEdge);
            $this->assertSame([$this->original, $this->web], iterator_to_array($frames));
            return $merged;
        });
        $uploads = [];
        $downloads = [];
        Http::fake(function (Request $request) use (&$uploads, &$downloads) {
            if ($request->method() === 'POST') {
                $state = $this->row->fresh()->provider_state;
                $this->assertArrayNotHasKey('photo_phase', $state);
                $this->assertNotEmpty($state['preview']['started_at']);
                return Http::response(['image_id' => 'one-hdr', 'upload_url' => 'https://api.autoenhance.ai/uploads/hdr']);
            }
            if ($request->method() === 'PUT') {
                $uploads[] = $request->body();
                return Http::response([]);
            }
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/enhanced')) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
                $downloads[] = $params['preview'];
                return Http::response($this->original, 200, ['Content-Type' => 'image/jpeg']);
            }
            return Http::response(['status' => 'processed']);
        });
        $this->tick();
        $this->tick();
        $this->assertSame('ready', $this->row->status);
        $this->assertSame(['true'], $downloads);
        $this->row->update(['status' => 'applying', 'destination' => 'version']);
        $this->tick();
        $this->tick();
        $this->assertSame('applied', $this->row->status);
        $this->assertSame([$merged], $uploads);
        $this->assertSame(['true', 'false'], $downloads);
        $this->assertSame('one-hdr', $this->row->provider_state['final']['id']);
        $version = ShootFileVersion::findOrFail($this->row->version_id);
        $this->assertNull($version->target_file_id, 'A merged edit must never overwrite a raw exposure.');
        $this->assertSame([$this->file->id => 1, $second->id => 1], $version->metadata['source_versions']);
        $second->update(['bracket_group' => 2]);
        $version->update(['status' => 'ready']);
        app(\App\Services\Shoots\MediaVersionPublisher::class)->publish($version);
        $this->assertSame('source_changed', $version->fresh()->error_code);
        $this->assertSame(2, ShootFile::where('shoot_id', $this->row->shoot_id)->count());
        $job = new ProcessMediaEnhancement($this->row->id, true);
        $this->assertSame('studio', $job->queue);
        $this->assertSame(config('services.fal.workspace_queue_connection'), $job->connection);
        Http::assertSentCount(6);
    }

    public function test_an_exposure_changed_during_fusion_is_rejected_before_provider_intent_or_upload(): void
    {
        $second = $this->makeBracket();
        $this->mock(HdrExposureFusion::class)->shouldReceive('merge')->once()->andReturnUsing(function () use ($second) {
            $second->increment('content_version');
            return $this->original;
        });
        Http::fake();
        $this->tick();
        $this->assertSame('failed', $this->row->status);
        $this->assertArrayNotHasKey('preview', $this->row->provider_state);
        Http::assertNothingSent();
    }

    public function test_database_lease_prevents_a_second_worker_from_starting_the_same_enhancement(): void
    {
        $lock = Cache::store('database')->lock('media-enhancement:'.$this->row->id, 60);
        $this->assertTrue($lock->get());
        try {
            $job = (new ProcessMediaEnhancement($this->row->id))->withFakeQueueInteractions();
            app()->call([$job, 'handle']);
            $job->assertReleased(10);
            $this->assertSame('pending', $this->row->fresh()->status);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_native_fusion_errors_stop_after_three_attempts_without_any_provider_submission(): void
    {
        $this->makeBracket();
        $this->mock(HdrExposureFusion::class)->shouldReceive('merge')->times(3)->andThrow(new \RuntimeException('Fixture decode failed.'));
        foreach ([8, 20] as $attempt => $delay) {
            $job = (new ProcessMediaEnhancement($this->row->id, true))->withFakeQueueInteractions();
            app()->call([$job, 'handle']);
            $job->assertReleased($delay);
            $state = $this->row->fresh()->provider_state;
            $this->assertSame($attempt + 1, $state['preview_failures']);
            $this->assertArrayNotHasKey('preview', $state);
        }
        $this->tick();
        $this->tick();
        $this->assertSame('failed', $this->row->status);
        $this->assertArrayNotHasKey('needs_reconciliation', $this->row->provider_state);
        Http::assertNothingSent();
    }

    public function test_transport_failure_after_submission_intent_requires_reconciliation_without_replay(): void
    {
        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('Fixture transport interruption.');
        });
        $this->tick();
        $this->tick();
        $this->assertSame('failed', $this->row->status);
        $this->assertNotEmpty($this->row->provider_state['preview']['started_at']);
        $this->assertTrue($this->row->provider_state['needs_reconciliation']);
        $this->assertSame(1, $calls);
    }

    public function test_healthy_provider_polls_preserve_the_exception_budget_and_finish_with_the_same_receipt(): void
    {
        $this->row->update(['status' => 'processing', 'provider_state' => [
            'preview_failures' => 2, 'preview' => ['id' => 'already-uploaded', 'started_at' => now()->timestamp],
        ]]);
        Http::fake([
            'https://api.autoenhance.ai/v3/images/already-uploaded' => Http::sequence()
                ->push(['status' => 'processing'])->push(['status' => 'processing'])->push(['status' => 'processed']),
            'https://api.autoenhance.ai/v3/images/already-uploaded/enhanced*' => Http::response($this->web),
        ]);
        for ($poll = 0; $poll < 2; $poll++) {
            $job = (new ProcessMediaEnhancement($this->row->id))->withFakeQueueInteractions();
            app()->call([$job, 'handle']);
            $job->assertReleased(6);
            $this->assertSame(2, $this->row->fresh()->provider_state['preview_failures']);
        }
        $this->tick();
        $this->assertSame('ready', $this->row->status);
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_private_review_and_accept_upload_different_sources_and_only_accept_purchases(): void
    {
        $posts = 0;
        $uploaded = [];
        $downloads = [];
        Http::fake(function (Request $request) use (&$posts, &$uploaded, &$downloads) {
            $uri = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'POST') {
                $id = ++$posts;
                return Http::response(['image_id' => (string) $id, 'upload_url' => 'https://api.autoenhance.ai/uploads/'.$id]);
            }
            if ($request->method() === 'PUT') {
                $uploaded[] = $request->body();
                return Http::response([]);
            }
            if (str_ends_with($uri, '/enhanced')) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $parameters);
                $downloads[] = $parameters['preview'];
                return Http::response($parameters['preview'] === 'true' ? $this->web : $this->original, 200, ['Content-Type' => 'image/jpeg']);
            }
            return Http::response(['status' => 'processed']);
        });

        $this->tick();
        $this->tick();
        $this->assertSame('ready', $this->row->status);
        $this->assertSame([$this->web], $uploaded);
        $this->assertSame(['true'], $downloads);
        $this->assertSame($this->web, Storage::disk('studio_media_enhancements')->get($this->row->preview_path));
        $this->assertSame(0660, fileperms(MediaEnhancement::resultDisk($this->row->preview_path)->path($this->row->preview_path)) & 0777);
        Storage::disk('media_enhancements')->assertMissing($this->row->preview_path);
        $this->row->update(['status' => 'applying', 'destination' => 'private']);
        $this->tick();
        $this->tick();
        $this->assertSame('applied', $this->row->status);
        $this->assertSame([$this->web, $this->original], $uploaded);
        $this->assertSame(['true', 'false'], $downloads);
        $this->assertSame($this->original, Storage::disk('studio_media_enhancements')->get($this->row->final_path));
        Sanctum::actingAs(User::findOrFail($this->row->user_id));
        $route = "/api/shoots/{$this->row->shoot_id}/files/{$this->file->id}/enhancement";
        $this->get($route.'/preview?job_id='.$this->row->id)->assertOk()->assertStreamedContent($this->web);
        $this->get($route.'/download?job_id='.$this->row->id)->assertOk()->assertStreamedContent($this->original);
        $this->assertDatabaseCount('shoot_file_versions', 0);
    }

    public function test_changed_source_and_unconfigured_video_never_submit(): void
    {
        Http::fake();
        $this->file->update(['content_version' => $this->file->content_version + 1]);
        $this->tick();
        $this->assertSame('failed', $this->row->status);
        $this->row->update(['status' => 'pending', 'kind' => 'video', 'source_version' => $this->file->fresh()->content_version]);
        $this->tick();
        $this->assertSame('failed', $this->row->status);
        $this->assertStringContainsString('setup', $this->row->error);
        Http::assertNothingSent();
    }

    public function test_ambiguous_submission_is_not_replayed_and_video_polls_existing_receipt(): void
    {
        config(['services.fal.key' => 'test-key', 'services.topaz.enabled' => true, 'studio.ffmpeg_path' => PHP_BINARY, 'studio.ffprobe_path' => PHP_BINARY]);
        Http::fake(['https://queue.fal.run/topaz/upscale/requests/receipt/status' => Http::response(['status' => 'IN_QUEUE'])]);
        $this->row->update(['status' => 'processing', 'provider_state' => ['preview' => ['started_at' => now()->timestamp]]]);
        $this->tick();
        $this->assertSame('failed', $this->row->status);
        $this->assertTrue($this->row->provider_state['needs_reconciliation']);
        Http::assertNothingSent();
        $this->row->update(['status' => 'processing', 'kind' => 'video',
            'provider_state' => ['preview' => ['id' => 'receipt', 'started_at' => now()->timestamp]]]);
        (new ProcessMediaEnhancement($this->row->id))->failed(new \RuntimeException('Temporary result download failure'));
        $this->assertTrue($this->row->fresh()->provider_state['needs_reconciliation']);
        $this->assertSame('processing', app(TopazVideo::class)->status('receipt'));
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Key test-key'));
    }

    public function test_topaz_fixture_returns_a_playable_clip_with_source_audio(): void
    {
        config(['services.fal.key' => 'fixture-key', 'services.topaz.enabled' => true]);
        if (! TopazVideo::enabled()) $this->markTestSkipped('The video fixture requires ffmpeg and ffprobe.');
        $source = tempnam(sys_get_temp_dir(), 'enhance-video-');
        $silent = tempnam(sys_get_temp_dir(), 'enhance-silent-');
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=blue:s=64x48:r=24',
                '-f', 'lavfi', '-i', 'sine=frequency=440', '-t', '0.5', '-c:v', 'libx264', '-c:a', 'aac', '-f', 'mp4', $source]))->mustRun();
            (new Process(['ffmpeg', '-v', 'error', '-y', '-i', $source, '-an', '-c:v', 'copy', '-f', 'mp4', $silent]))->mustRun();
            app(MediaStorage::class)->put('fixture/video.mp4', file_get_contents($source));
            $this->file->update(['filename' => 'tour.mp4', 'storage_path' => 'fixture/video.mp4', 'path' => 'fixture/video.mp4']);
            $this->row->update(['kind' => 'video']);
            Http::fake(function (Request $request) use ($silent) {
                if ($request->method() === 'POST') {
                    $this->assertSame('https://queue.fal.run/topaz/upscale/video/precision', $request->url());
                    $this->assertSame('Proteus', $request['model']);
                    $this->assertEquals(1, $request['upscale_factor']);
                    $this->assertTrue($request['H264_output']);
                    $this->assertTrue(\Illuminate\Support\Facades\URL::hasValidSignature(\Illuminate\Http\Request::create($request['video_url'])));
                    return Http::response(['request_id' => 'received']);
                }
                if (str_ends_with($request->url(), '/status')) return Http::response(['status' => 'COMPLETED']);
                if (str_ends_with($request->url(), '/response')) return Http::response(['video' => ['url' => 'https://test.fal.media/out.mp4']]);
                $this->assertSame('https://test.fal.media/out.mp4', $request->url());
                return Http::response(file_get_contents($silent), 200, ['Content-Type' => 'video/mp4']);
            });
            $this->tick();
            $this->assertSame('ready', $this->row->status);
            $path = Storage::disk('studio_media_enhancements')->path($this->row->preview_path);
            $probe = new Process(['ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type,width,height,avg_frame_rate', '-of', 'json', $path]);
            $probe->mustRun();
            $streams = collect(json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR)['streams']);
            $this->assertNotNull($streams->firstWhere('codec_type', 'audio'));
            $video = $streams->firstWhere('codec_type', 'video');
            $this->assertSame([64, 48, '24/1'], [$video['width'], $video['height'], $video['avg_frame_rate']]);
            $this->row->update(['destination' => 'private', 'status' => 'applying']);
            $this->tick();
            $this->assertSame($this->row->preview_path, $this->row->final_path);
            Http::assertSentCount(4);
        } finally {
            @unlink($source);
            @unlink($silent);
        }
    }

    public function test_fal_keeps_its_provider_settings_and_enforces_the_requesting_accounts_tier(): void
    {
        config(['services.fal.key' => 'fixture-key', 'services.topaz.enabled' => true, 'services.topaz.provider' => 'fal',
            'services.topaz.higgsfield_max_seconds' => 1]);
        if (! TopazVideo::enabled()) $this->markTestSkipped('Requires ffmpeg and ffprobe.');
        $source = tempnam(sys_get_temp_dir(), 'enhance-tier-');
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=blue:s=64x48:r=1',
                '-t', '16', '-c:v', 'libx264', '-f', 'mp4', $source]))->mustRun();
            app(MediaStorage::class)->put('fixture/tier.mp4', file_get_contents($source));
        } finally {
            @unlink($source);
        }
        $this->file->update(['filename' => 'tour.mp4', 'storage_path' => 'fixture/tier.mp4', 'path' => 'fixture/tier.mp4']);
        $this->row->update(['kind' => 'video']);
        Http::fake(['https://queue.fal.run/topaz/upscale/video/precision' => Http::response(['request_id' => 'fal-receipt']),
            'https://queue.fal.run/topaz/upscale/requests/fal-receipt/status' => Http::response(['status' => 'IN_QUEUE'])]);
        $this->tick();
        $this->assertSame('failed', $this->row->status);
        $this->assertStringContainsString('15 seconds', $this->row->error);
        Http::assertNothingSent();

        $this->row->update(['status' => 'pending', 'uses_free_allowance' => false]);
        $this->tick();
        $this->assertSame('processing', $this->row->status);
        $this->assertSame('fal-receipt', $this->row->provider_state['preview']['id']);
        Http::assertSentCount(2);
    }
}

