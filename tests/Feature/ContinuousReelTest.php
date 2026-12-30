<?php

namespace Tests\Feature;

use App\Exceptions\PublicApiException;
use App\Jobs\ProcessStudioVideo;
use App\Models\ListingStudioOrder;
use App\Models\ListingStudioSubscription;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\StudioVideoRender;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\ListingStudio\ListingStudioCreditService;
use App\Services\ListingStudio\ListingStudioOrderService;
use App\Services\MarketingStudio\ProjectMedia;
use App\Services\Studio\WorkspaceProviderState;
use App\Services\StudioVideo\ClipPlanner;
use App\Services\StudioVideo\ContinuousReel;
use App\Services\StudioVideo\ContinuousReelFiles;
use App\Services\StudioVideo\TimelineValidator;
use App\Services\StudioVideo\VideoPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

class ContinuousReelTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    private bool $cut = false;

    private bool $missingAudio = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStudioVideos();
        Storage::fake('studio_receipts');
        config([
            'services.openai.api_key' => 'moderate-only', 'studio_videos.continuous_reels' => true,
            'studio_videos.render.script' => null, 'studio_videos.reel_previews' => $this->root.'/previews',
            'filesystems.disks.studio_reels.root' => $this->root.'/dedicated-reels',
            'listing-studio.video_pricing' => ['base_cents' => 1900, 'ai_clip_cents' => 300, 'extended_photo_cents' => 100],
        ]);
    }

    protected function fakeRenderer(): void
    {
        Process::fake(function (PendingProcess $process) {
            $cmd = $process->command;
            if ($cmd[0] === config('studio.ffprobe_path')) {
                if (File::get(end($cmd)) === 'damaged-header') {
                    return Process::result(exitCode: 1);
                }
                $streams = [['codec_type' => 'video', 'width' => 720, 'height' => 1280, 'duration' => '30', 'codec_name' => 'h264']];
                if (! $this->missingAudio) {
                    $streams[] = ['codec_type' => 'audio', 'duration' => '30'];
                }

                return Process::result(json_encode(['streams' => $streams]));
            }
            $this->assertSame(config('studio.ffmpeg_path'), $cmd[0]);
            if (str_ends_with($cmd[array_search('-i', $cmd, true) + 1], '.mp4') && in_array('null', $cmd, true) && ! in_array('-af', $cmd, true)) {
                $input = File::get($cmd[array_search('-i', $cmd, true) + 1]);
                if ($input === 'damaged-frames') {
                    return Process::result(exitCode: 1);
                }
                if (in_array('image2pipe', $cmd, true)) {
                    $this->assertSame('1.5', $cmd[array_search('-ss', $cmd, true) + 1]);

                    return Process::result($this->jpeg(720, 1280));
                }

                return Process::result();
            }
            if (in_array('-frames:v', $cmd, true)) {
                File::put(end($cmd), 'poster');

                return Process::result();
            }
            $dir = dirname($cmd[array_search('-i', $cmd, true) + 1]);
            $this->assertSame('fake-media-bytes', File::get($dir.'/source.mp4'));
            File::put($dir.'/master.mp4', 'master');

            $sample = "lavfi.signalstats.YAVG=110\nlavfi.signalstats.YDIF=5\nlavfi.scene_score=0.02\n";
            $jump = "lavfi.signalstats.YAVG=113\nlavfi.signalstats.YDIF=34\nlavfi.scene_score=0.17\n";

            return Process::result(str_repeat($sample, 360).($this->cut ? $jump : $sample).str_repeat($sample, 359));
        });
    }

    private function timeline(int $id = 1005, bool $long = false): array
    {
        $clips = $beats = [];
        $lengths = $long ? [3.25, 4.5, 3.25, 4, 4, 4, 4, 3] : [4.25, 3.75, 4, 6, 6, 6];
        foreach ($lengths as $i => $seconds) {
            $beats[] = ['seconds' => $seconds, 'caption' => 'Overlay '.($i + 1)];
            $clips[] = [
                'id' => 'take'.$i, 'mediaId' => 'm'.[3, 1, 1, 2, 2, 2, 3, 1][$i], 'duration' => $seconds,
                'effect' => ['prompt' => "Walk toward opening {$i}.", 'presenter' => ['mode' => 'character', 'character' => 5]],
            ];
        }

        return [
            'version' => 2, 'format' => 'portrait', 'branding' => 'unbranded', 'resolution' => '720p', 'framing' => 'fill',
            'continuousReel' => ['title' => 'Pool Rules', 'templateId' => $id, 'beats' => $beats],
            'variants' => [['name' => 'Reel takes', 'clips' => $clips, 'text' => [], 'audio' => null, 'transitions' => []]],
        ];
    }

    private function draft(User $user, int $templateId = 1005): StudioWorkspace
    {
        $media = [];
        foreach ([1, 2, 3] as $i) {
            $ref = "studio/uploads/100/{$user->id}/photo-{$i}.jpg";
            Storage::disk('public')->put($ref, $this->jpeg(600 + $i, 400));
            $media[] = ['id' => 'm'.$i, 'mediaRef' => $ref];
        }
        $timeline = $this->postJson('/api/studio/videos/timeline/validate', ['timeline' => $this->timeline($templateId), 'mediaIds' => array_column($media, 'id')])
            ->assertOk()->assertJsonPath('data.continuousReel.templateId', $templateId)->json('data');
        $response = $this->postJson('/api/studio/workspaces', [
            'name' => 'Takes · Pool Rules', 'presetId' => 'video-editor', 'media' => $media,
            'config' => ['ratio' => '9:16', 'duration' => 30, 'timeline' => $timeline],
        ])->assertCreated()->assertJsonPath('data.config.timeline.continuousReel.beats.0.seconds', 4.25);

        return StudioWorkspace::findOrFail($response->json('data.id'));
    }

    private function tester(): User
    {
        $user = User::factory()->create(['role' => 'superadmin', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($user);

        return $user;
    }

    #[TestWith(['superadmin'])]
    #[TestWith(['editing_manager'])]
    public function test_staff_can_request_an_in_app_alert_for_the_exact_continuous_reel(string $role): void
    {
        $this->travelTo(now()->setDate(2026, 12, 27));
        $actor = User::factory()->create(['role' => $role, 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($actor);
        $workspace = $this->draft($actor);
        $path = '/api/studio/workspaces/'.$workspace->id;
        $job = $this->postJson($path.'/generate', ['version' => 1, 'requestId' => 'approved-take'])
            ->assertAccepted()->assertJsonPath('data.videoNotificationEnabled', false)->json('data');
        $this->putJson($path.'/video-notification', [
            'enabled' => true, 'template' => 1005, 'version' => $job['version'], 'operationId' => $job['operationReceipt']['id'],
        ])->assertOk()->assertJsonPath('data.videoNotificationEnabled', true);
        $this->runJob($workspace->id);
        $events = collect($this->getJson('/api/notifications')->assertOk()->json('data.activity_log'))
            ->where('action', 'studio_video_ready');
        $this->assertCount(1, $events);
        $this->assertSame('/marketing-studio/reel?template=1005&take='.$workspace->id
            .'&operation='.$job['operationReceipt']['id'].'&attempt=1', $events->first()['actionUrl']);
        $this->assertCount(1, $this->submits);
        $this->assertDatabaseCount('listing_studio_orders', 0);
        Queue::assertPushed(ProcessStudioVideo::class, 1);
    }

    public function test_one_paid_submission_is_polled_once_and_the_master_is_served_to_each_editable_scene(): void
    {
        $user = $this->tester();
        $this->getJson('/api/studio/videos/catalog')->assertOk()->assertJsonPath('data.creation.continuousReel', true)
            ->assertJsonPath('data.creation.enabled', false);
        $workspace = $this->draft($user);
        $pricing = app(VideoPricing::class)->quote($workspace);
        $this->assertSame(1, $pricing['aiClips']);
        $this->assertSame(0, $pricing['extendedPhotos']);
        $this->assertSame(2200, $pricing['totalPriceCents']);
        $this->assertDirectoryDoesNotExist(config('filesystems.disks.studio_reels.root'));
        $run = "/api/studio/workspaces/{$workspace->id}/generate";
        $order = ['version' => 1, 'requestId' => 'approved-take'];
        $this->postJson($run, $order)->assertAccepted();
        $this->postJson($run, $order)->assertAccepted();
        $this->assertDirectoryDoesNotExist(config('filesystems.disks.studio_reels.root'));
        Queue::assertPushed(ProcessStudioVideo::class, 1);
        $job = new ProcessStudioVideo($workspace->id, $workspace->refresh()->operation['id']);
        app()->call([$job, 'handle']);
        $this->assertCount(1, $this->submits);
        $this->assertSame([603, 601, 602], array_map(fn ($jpeg) => getimagesizefromstring($jpeg)[0], $this->uploads));
        $request = $this->submits[0];
        $this->assertSame('720p', $request['resolution']);
        $this->assertSame('9:16', $request['aspect_ratio']);
        $this->assertSame(30, $request['duration']);
        $this->assertCount(3, $request['reference_image_urls']);
        $this->assertStringContainsString('one friendly living pet crocodile', $request['prompt']);
        $this->assertStringContainsString('A repeated photo means the same location', $request['prompt']);
        $this->assertStringContainsString('Track the same subject', $request['prompt']);
        $this->assertStringContainsString('Slow for the final reveal', $request['prompt']);
        $this->assertStringNotContainsString('Leave the final curve', $request['prompt']);
        $this->assertStringContainsString('4.25–8s @Image2 Walk toward opening 1.', $request['prompt']);
        $this->assertStringContainsString('8–12s @Image2 Walk toward opening 2.', $request['prompt']);
        $this->assertStringNotContainsString('Overlay', $request['prompt']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v1/moderations') && $r['input'] === $request['prompt']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://queue.fal.run/'.ContinuousReel::MODEL);
        $this->assertSame('generating', $workspace->refresh()->status);
        $this->getJson("/api/studio/workspaces/{$workspace->id}")->assertOk()->assertJsonPath('data.generation.total', 1);
        $this->runJob($workspace->id);
        $this->assertSame('completed', $workspace->refresh()->status, $workspace->error ?? '');
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://queue.fal.run/meta/muse-video-2/requests/req-1/status');
        $response = $this->getJson("/api/studio/workspaces/{$workspace->id}")->assertOk()->assertJsonPath('data.outputs.0.durationSeconds', 30)
            ->assertJsonCount(1, 'data.videoFiles.clips')->assertJsonCount(1, 'data.videoFiles.renders');
        $this->assertStringNotContainsString('req-1', $response->getContent());
        $files = $response->json('data.videoFiles');
        $this->get($files['clips']['take0'])->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $master = ClipPlanner::clipPath($workspace, array_key_first(ContinuousReel::plan($workspace)));
        $this->assertFalse(Storage::disk('studio_videos')->exists($master));
        if (PHP_OS_FAMILY !== 'Windows') {
            $file = ContinuousReelFiles::disk()->path($master);
            $this->assertSame(02770, fileperms(dirname($file)) & 07777);
            $this->assertSame(0660, fileperms($file) & 0777);
        }
        $this->get(array_values($files['renders'])[0]['posterUrl'])->assertOk();
        $this->get($files['clips']['take0'].'x')->assertForbidden();

        $sources = array_map(fn ($beat) => ['source' => ['kind' => 'generated', 'workspace' => $workspace->id, 'id' => 'take0', 'duration' => 30],
            'clipVolume' => 1, 'trim' => $beat * 5], range(0, 5));
        $this->assertNull(app(ProjectMedia::class)->authorize($user, 'reel', json_encode(['recipe' => ['shots' => $sources]])));
        $timeline = $workspace->config['timeline'];
        $timeline['continuousReel']['beats'][0]['caption'] = 'Changed in editor';
        $this->patchJson("/api/studio/workspaces/{$workspace->id}", ['version' => $workspace->version, 'config' => ['timeline' => $timeline]])
            ->assertOk()->assertJsonCount(1, 'data.videoFiles.clips');
        $this->get($files['clips']['take0'])->assertOk();
        $revised = app(VideoPricing::class)->quote($workspace->refresh());
        $this->assertSame(1, $revised['reusedClips']);
        $this->assertSame(0, $revised['aiClips']);
        $this->assertCount(1, $this->submits);
    }

    #[TestWith(['starter', 'client'])]
    #[TestWith(['pro', 'client'])]
    #[TestWith(['studio', 'client'])]
    #[TestWith(['studio', 'salesRep'])]
    public function test_listing_studio_charges_once_for_the_whole_master_and_releases_failed_orders(string $plan, string $role): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        config(['studio.client_access_enabled' => true, 'listing-studio.paid_enabled' => true, 'listing-studio.paid_services.video' => true]);
        $client = User::factory()->create(['role' => $role, 'account_status' => 'active', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($client);
        $subscription = ListingStudioSubscription::create([
            'stripe_account_id' => config('listing-studio.stripe_account_id'), 'livemode' => true,
            'stripe_subscription_id' => 'sub_movie', 'stripe_customer_id' => 'cus_movie', 'client_id' => $client->id,
            'plan_code' => $plan, 'plan_name' => ucfirst($plan), 'status' => 'active', 'sync_status' => 'synced', 'currency' => 'usd',
            'current_period_start' => now()->startOfMonth(), 'current_period_end' => now()->addMonth()->startOfMonth(),
        ]);
        DB::table('listing_studio_credit_entries')->insert([
            'subscription_id' => $subscription->id, 'stripe_invoice_id' => 'in_movie', 'source_type' => 'invoice',
            'source_key' => 'in_movie', 'plan_code' => $plan, 'amount_cents' => 5000, 'currency' => 'usd',
            'period_start' => $subscription->current_period_start, 'expires_at' => $subscription->current_period_end,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([false, true] as $reject) {
            $this->cut = $reject;
            $workspace = $this->draft($client, $plan === 'starter' ? 1005 : 1199);
            $url = "/api/studio/workspaces/{$workspace->id}";
            $this->getJson($url.'/video-price')->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.pricing.aiClips', 1)
                ->assertJsonPath('data.pricing.totalPriceCents', 2200)->assertJsonPath('data.pricing.planCode', $plan);
            $order = ['version' => 1, 'requestId' => 'one-master', 'billing' => ['funding' => 'credits', 'expectedCents' => 2200]];
            $this->postJson($url.'/generate', $order)->assertAccepted();
            $this->postJson($url.'/generate', $order)->assertAccepted();
            $this->runJob($workspace->id);
            $this->assertSame($reject ? 'failed' : 'completed', $workspace->refresh()->status);
            $this->assertSame(2800, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);
        }
        $this->assertCount(2, $this->submits);
        $this->assertDatabaseCount('listing_studio_orders', 2);
    }

    public function test_card_history_can_resume_only_the_correct_enabled_render_path(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        config([
            'studio.client_access_enabled' => true, 'listing-studio.paid_enabled' => true, 'listing-studio.paid_services.video' => true,
            'listing-studio.paid_checkout_enabled' => true, 'listing-studio.stripe_enabled' => true,
        ]);
        $client = User::factory()->create(['role' => 'client', 'account_status' => 'active', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($client);
        $workspace = $this->draft($client);
        $this->postJson("/api/studio/workspaces/{$workspace->id}/generate", [
            'version' => 1, 'requestId' => 'single-card', 'billing' => ['funding' => 'card', 'expectedCents' => 2200],
        ])->assertAccepted()->assertJsonPath('data.generation.phase', 'payment');
        $order = ListingStudioOrder::firstOrFail();
        $this->assertTrue($order->item->options['continuousReel']);
        $this->assertTrue(app(ListingStudioOrderService::class)->present($order)['actions']['canCheckout']);
        config(['studio_videos.continuous_reels' => false]);
        $this->assertFalse(app(ListingStudioOrderService::class)->present($order)['actions']['canCheckout']);
        Queue::assertNotPushed(ProcessStudioVideo::class);
        $this->assertEmpty($this->submits);
    }

    public function test_a_missing_receipt_blocks_resubmission_and_a_late_receipt_resumes_the_accepted_take(): void
    {
        $workspace = $this->draft($this->tester());
        $url = "/api/studio/workspaces/{$workspace->id}/generate";
        $order = ['requestId' => 'original', 'version' => 1];
        $this->postJson($url, $order)->assertAccepted();
        $state = new WorkspaceProviderState($workspace, $workspace->refresh()->operation['id']);
        $key = 'muse-'.array_key_first(ContinuousReel::plan($workspace));
        $state->put($key, ['submitting' => true, 'receiptId' => 'delayed']);
        $this->runJob($workspace->id);
        $this->assertSame('failed', $workspace->refresh()->status);
        $this->assertStringContainsString('not confirmed', $workspace->error);
        $this->postJson($url, ['requestId' => 'new', 'version' => $workspace->version])->assertConflict();
        $state->saveReceipt($key, 'delayed', ['id' => 'resume-1', 'model' => ContinuousReel::MODEL]);
        $this->postJson($url, $order)->assertAccepted();
        $this->runJob($workspace->id);
        $this->assertSame('completed', $workspace->refresh()->status, $workspace->error ?? '');
        $this->assertEmpty($this->submits);
        $this->assertEmpty($this->uploads);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/requests/resume-1/status'));
    }

    #[TestWith(['failed'])]
    #[TestWith(['cancelled'])]
    public function test_caption_edits_preserve_the_pending_receipt_and_only_resume_the_original_take(string $status): void
    {
        $workspace = $this->draft($this->tester());
        $uri = "/api/studio/workspaces/{$workspace->id}";
        $order = ['requestId' => 'original', 'version' => 1];
        $this->postJson($uri.'/generate', $order)->assertAccepted();
        $operation = $workspace->refresh()->operation['id'];
        $state = new WorkspaceProviderState($workspace, $operation);
        $key = 'muse-'.array_key_first(ContinuousReel::plan($workspace));
        $state->put($key, ['submitting' => true, 'receiptId' => 'delayed']);
        if ($status === 'cancelled') {
            $this->postJson($uri.'/cancel')->assertOk();
        } else {
            $this->runJob($workspace->id);
        }
        $timeline = $workspace->refresh()->config['timeline'];
        $timeline['continuousReel']['beats'][0]['caption'] = 'Updated caption';
        $timeline['continuousReel']['title'] = 'Updated title';
        $timeline['continuousReel']['hideCaptions'] = true;
        $this->patchJson($uri, ['version' => $workspace->version, 'config' => ['timeline' => $timeline]])
            ->assertOk()->assertJsonPath('data.status', $status)->assertJsonPath('data.operationReceipt.id', $operation);
        $this->assertSame($key, 'muse-'.array_key_first(ContinuousReel::plan($workspace->refresh())));
        $order['version'] = $workspace->version;
        $timeline['variants'][0]['clips'][0]['effect']['prompt'] = 'A different camera move';
        $this->patchJson($uri, ['config' => ['timeline' => $timeline]])->assertConflict();
        $this->patchJson($uri, ['config' => ['timeline' => null]])->assertConflict();
        $this->postJson($uri.'/generate', ['requestId' => 'new', 'version' => $workspace->version])->assertConflict();
        $this->postJson($uri.'/generate', $order)->assertConflict();
        foreach ([['id' => 'bad', 'model' => 'wrong/model'], ['model' => ContinuousReel::MODEL]] as $invalid) {
            $state->saveReceipt($key, 'delayed', $invalid);
            $this->postJson($uri.'/generate', $order)->assertConflict();
        }
        Queue::assertPushed(ProcessStudioVideo::class, 1);
        $state->saveReceipt($key, 'delayed', ['id' => 'accepted', 'model' => ContinuousReel::MODEL]);
        $this->postJson($uri.'/generate', $order)->assertAccepted()->assertJsonPath('data.operationReceipt.id', $operation);
        $this->runJob($workspace->id);
        $this->assertSame('completed', $workspace->refresh()->status);
        $this->assertSame('Updated caption', $workspace->config['timeline']['continuousReel']['beats'][0]['caption']);
        $this->assertEmpty($this->uploads);
        $this->assertEmpty($this->submits);
    }

    #[TestWith(['missing'])]
    #[TestWith(['damaged'])]
    #[TestWith(['valid'])]
    public function test_a_cached_master_is_reused_and_only_an_unusable_poster_is_repaired(string $condition): void
    {
        $workspace = $this->draft($this->tester());
        $key = array_key_first(ContinuousReel::plan($workspace));
        $master = ClipPlanner::clipPath($workspace, $key);
        $poster = ClipPlanner::framePath($workspace, $key);
        $disk = ContinuousReelFiles::disk();
        $disk->put($master, 'original-master');
        $original = $this->jpeg(720, 1280, 180);
        if ($condition !== 'missing') {
            $disk->put($poster, $condition === 'valid' ? $original : substr($original, 0, -100));
        }
        $pricing = app(VideoPricing::class)->quote($workspace);
        $this->assertSame(0, $pricing['aiClips']);
        $this->assertSame(1900, $pricing['totalPriceCents']);
        $uri = "/api/studio/workspaces/{$workspace->id}";
        $this->postJson($uri.'/generate', ['version' => 1, 'requestId' => 'reuse'])->assertAccepted();
        $this->runJob($workspace->id);
        $this->assertSame('completed', $workspace->refresh()->status, $workspace->error ?? '');
        $this->assertSame('original-master', $disk->get($master));
        $this->assertSame($condition === 'valid' ? $original : $this->jpeg(720, 1280), $disk->get($poster));
        $this->assertEqualsCanonicalizing([$master, $poster], $disk->allFiles());
        $files = $this->getJson($uri)->assertOk()->json('data.videoFiles');
        $this->get(array_values($files['renders'])[0]['posterUrl'])->assertOk();
        $this->assertEmpty($this->submits);
        $this->assertEmpty($this->uploads);
    }

    public function test_corrupt_master_stops_before_checkout_or_fails_decode_without_buying_a_replacement(): void
    {
        $workspace = $this->draft($this->tester());
        $key = array_key_first(ContinuousReel::plan($workspace));
        $master = ClipPlanner::clipPath($workspace, $key);
        $disk = ContinuousReelFiles::disk();
        $disk->put($master, 'damaged-header');
        $uri = "/api/studio/workspaces/{$workspace->id}/generate";
        $input = ['version' => 1, 'requestId' => 'reuse'];
        $this->postJson($uri, $input)->assertConflict();
        Queue::assertNotPushed(ProcessStudioVideo::class);
        $this->assertSame('draft', $workspace->refresh()->status);
        $disk->put($master, 'damaged-frames');
        $this->postJson($uri, $input)->assertAccepted();
        $this->runJob($workspace->id);
        $this->assertSame('failed', $workspace->refresh()->status);
        $this->assertStringContainsString('could not be decoded', $workspace->error);
        $this->assertSame([$master], $disk->allFiles());
        $this->assertEmpty($workspace->outputs);
        $this->assertEmpty($this->submits);
        $this->assertEmpty($this->uploads);
    }

    public function test_interrupted_reel_delivery_keeps_the_cached_master_private_until_a_successful_retry(): void
    {
        $workspace = $this->draft($this->tester());
        $uri = "/api/studio/workspaces/{$workspace->id}";
        $input = ['requestId' => 'resume-from-cache', 'version' => 1];
        $this->postJson($uri.'/generate', $input)->assertAccepted();
        $operation = $workspace->refresh()->operation['id'];
        $fingerprint = array_key_first(ContinuousReel::plan($workspace));
        $master = ClipPlanner::clipPath($workspace, $fingerprint);
        $poster = ClipPlanner::framePath($workspace, $fingerprint);
        ContinuousReelFiles::disk()->put($master, 'master');
        ContinuousReelFiles::disk()->put($poster, 'poster');
        StudioVideoRender::create([
            'workspace_id' => $workspace->id, 'operation_id' => $operation, 'variant' => 0, 'branding' => 'unbranded',
            'resolution' => '720p', 'format' => 'portrait', 'status' => 'completed', 'output_path' => $master, 'poster_path' => $poster,
        ]);
        $signed = URL::temporarySignedRoute('studio.videos.clip-file', now()->addHour(), [
            'workspace' => $workspace->id, 'fingerprint' => $fingerprint,
        ]);
        $this->getJson($uri)->assertOk()->assertJsonCount(0, 'data.videoFiles.clips');
        $this->get($signed)->assertNotFound();
        (new ProcessStudioVideo($workspace->id, $operation, 1))->failed(null);
        $this->getJson($uri)->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonCount(0, 'data.videoFiles.clips');
        $this->get($signed)->assertNotFound();

        $this->postJson($uri.'/generate', $input)->assertAccepted();
        $this->runJob($workspace->id);
        $this->getJson($uri)->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonCount(1, 'data.videoFiles.clips');
        $this->get($signed)->assertOk();
        $this->assertEmpty($this->submits);
    }

    public function test_missing_cached_take_after_checkout_cannot_silently_order_a_replacement(): void
    {
        $workspace = $this->draft($this->tester());
        $disk = ContinuousReelFiles::disk();
        $path = ClipPlanner::clipPath($workspace, array_key_first(ContinuousReel::plan($workspace)));
        $disk->put($path, 'cached-take');
        $this->assertSame(0, app(VideoPricing::class)->quote($workspace)['aiClips']);
        $this->postJson("/api/studio/workspaces/{$workspace->id}/generate", ['requestId' => 'cached', 'version' => 1])->assertAccepted();
        $disk->delete($path);
        $this->runJob($workspace->id);
        $this->assertSame('failed', $workspace->refresh()->status);
        $this->assertStringContainsString('saved take is missing', $workspace->error);
        $this->assertEmpty($this->submits);
    }

    public function test_bad_takes_never_surface_as_paid_reusable_video(): void
    {
        foreach (['cut', 'missingAudio'] as $issue) {
            $this->{$issue} = true;
            $workspace = $this->draft($this->tester());
            $this->postJson("/api/studio/workspaces/{$workspace->id}/generate", ['version' => 1, 'requestId' => 'qa-'.$issue])->assertAccepted();
            $this->runJob($workspace->id);
            $this->assertSame('failed', $workspace->refresh()->status);
            $this->assertStringContainsString($issue === 'cut' ? 'camera cut' : 'audio', $workspace->error);
            $this->assertSame(0, app(VideoPricing::class)->quote($workspace)['reusedClips']);
            $this->assertEmpty($workspace->outputs);
            $this->{$issue} = false;
        }
        $this->assertCount(2, $this->submits);
    }

    public function test_rejects_invalid_plans_and_cross_property_references(): void
    {
        $this->tester();
        $media = ['m1', 'm2', 'm3'];
        foreach ([
            'continuousReel.templateId' => 1201, 'continuousReel.beats.2.seconds' => 2,
            'continuousReel.beats.1.caption' => str_repeat('a', 121), 'resolution' => '4K',
            'variants.0.clips.2.effect.presenter.character' => 3,
            'variants.0.clips.0.effect.prompt' => 'Use @Image99 now.',
            'continuousReel.direction' => 'Use @image42 instead.', 'continuousReel.floorplanMediaId' => 'file:99',
            'variants.0.clips.0.mediaId' => 'other-home', 'variants.0.clips.1.linkedToNext' => true,
        ] as $key => $value) {
            $timeline = $this->timeline();
            data_set($timeline, $key, $value);
            $this->postJson('/api/studio/videos/timeline/validate', ['timeline' => $timeline, 'mediaIds' => $media])->assertStatus(422);
        }
        $eight = app(TimelineValidator::class)->validate($this->timeline(1125, true), $media);
        $this->assertCount(8, $eight['continuousReel']['beats']);
        $this->expectException(ValidationException::class);
        ContinuousReel::assertSources($eight, [['id' => 'm1', 'shootId' => 4], ['id' => 'm2', 'shootId' => 5], ['id' => 'm3', 'shootId' => 4]]);
    }

    private function labeledPlan(): string
    {
        $image = imagecreatetruecolor(704, 450);
        imagefill($image, 0, 0, 0xFFFFFF);
        imagesetthickness($image, 5);
        imagerectangle($image, 45, 30, 655, 380, 0x101010);
        imageline($image, 330, 30, 330, 380, 0x101010);
        imageline($image, 45, 210, 655, 210, 0x101010);
        imagestring($image, 5, 100, 100, 'Private room label', 0);
        imagestring($image, 5, 140, 406, 'NOT FOR DISPLAY', 0);
        imageline($image, 100, 430, 300, 430, 0);
        ob_start();
        imagejpeg($image, null, 95);
        imagedestroy($image);

        return ob_get_clean();
    }

    public function test_architecture_uses_only_a_released_matching_shoot_plan_and_keeps_it_out_of_the_photo_track(): void
    {
        $user = $this->tester();
        $shoot = Shoot::factory()->create([
            'client_id' => User::factory()->create(['role' => 'client'])->id, 'status' => 'completed', 'workflow_status' => 'delivered',
            'admin_verified_at' => now(), 'completed_at' => now(), 'total_quote' => 0, 'payment_status' => 'paid',
        ]);
        $files = [];
        foreach ([1 => 'photo', 2 => 'photo', 3 => 'photo', 4 => 'floorplan', 5 => 'floorplan'] as $i => $type) {
            $path = "reels/room{$i}.jpg";
            $jpeg = $i === 4 ? $this->labeledPlan() : $this->jpeg(700 + $i, 450);
            Storage::disk('public')->put($path, $jpeg);
            $files[$i] = ShootFile::create([
                'shoot_id' => $shoot->id, 'filename' => basename($path), 'stored_filename' => basename($path),
                'path' => $path, 'file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg', 'file_size' => strlen($jpeg),
                'media_type' => $type, 'uploaded_by' => $user->id, 'workflow_stage' => ShootFile::STAGE_VERIFIED,
                'scan_status' => 'clean', 'is_hidden' => $i === 5,
            ]);
        }
        $url = "/api/studio/videos/reel-floorplans/{$shoot->id}";
        $this->getJson($url)->assertOk()->assertExactJson(['data' => [['fileId' => $files[4]->id, 'name' => 'room4.jpg']]]);
        $diagramUrl = $url.'/'.$files[4]->id;
        $image = imagecreatefromstring($this->get($diagramUrl)->assertOk()->assertHeader('Content-Type', 'image/png')->getContent());
        $this->assertSame([704, 450], [imagesx($image), imagesy($image)]);
        $this->assertSame(0x182D42, imagecolorat($image, 330, 100));
        foreach ([[80, 90, 220, 60], [50, 400, 500, 50]] as [$x, $y, $width, $height]) {
            $region = imagecrop($image, compact('x', 'y', 'width', 'height'));
            $this->assertSame(0xFFFFFF, imagecolorat($region, 0, 0));
            imagetruecolortopalette($region, false, 256);
            $this->assertSame(1, imagecolorstotal($region));
        }
        $this->getJson($url.'/'.$files[2]->id)->assertNotFound();
        config(['studio.client_access_enabled' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'client', 'account_status' => 'active']));
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($diagramUrl)->assertNotFound();
        Sanctum::actingAs($user);
        $timeline = $this->timeline(1111);
        $timeline['continuousReel']['direction'] = 'Guide the viewer with the same gentle host.';
        $media = array_map(fn ($i) => ['id' => 'm'.$i, 'fileId' => $files[$i]->id, 'shootId' => $shoot->id], [1, 2, 3]);
        $create = fn ($plan) => $this->postJson('/api/studio/workspaces', [
            'name' => 'Plan tour', 'presetId' => 'video-editor', 'media' => $media,
            'config' => ['ratio' => '9:16', 'duration' => 30, 'timeline' => $plan],
        ]);
        $create($timeline)->assertUnprocessable();
        $timeline['continuousReel']['floorplanMediaId'] = 'file:'.$files[5]->id;
        $create($timeline)->assertUnprocessable();
        $timeline['continuousReel']['floorplanMediaId'] = 'file:'.$files[4]->id;
        $id = $create($timeline)->assertCreated()->assertJsonCount(3, 'data.media')->json('data.id');
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['requestId' => 'map', 'version' => 1])->assertAccepted();
        $this->runJob($id);
        $workspace = StudioWorkspace::findOrFail($id);
        $this->assertSame('completed', $workspace->status, $workspace->error ?? '');
        $this->getJson("/api/studio/workspaces/{$id}")->assertOk()
            ->assertJsonPath('data.media.0.shootId', $shoot->id)
            ->assertJsonPath('data.config.timeline.continuousReel.floorplanMediaId', 'file:'.$files[4]->id);
        $sources = array_fill(0, 6, ['source' => ['kind' => 'generated', 'workspace' => $id, 'id' => 'take0', 'duration' => 30]]);
        $doc = ['recipe' => ['shots' => $sources, 'floorplan' => [
            'reviewed' => true, 'fileId' => $files[4]->id, 'shootId' => $shoot->id,
            'points' => array_fill(0, 6, ['x' => 0.25, 'y' => 0.5]),
        ]]];
        $this->assertNull(app(ProjectMedia::class)->authorize($user, 'reel', json_encode($doc)));
        foreach (['reviewed' => false, 'points.2.x' => 1.01, 'points' => [], 'fileId' => $files[3]->id, 'shootId' => -1] as $path => $value) {
            $invalid = $doc;
            data_set($invalid, 'recipe.floorplan.'.$path, $value);
            try {
                app(ProjectMedia::class)->authorize($user, 'reel', json_encode($invalid));
                $this->fail("Invalid map {$path} accepted");
            } catch (ValidationException|PublicApiException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([703, 701, 702, 704], array_map(fn ($jpeg) => getimagesizefromstring($jpeg)[0], $this->uploads));
        $this->assertStringContainsString('Use @Image4 only for spatial guidance', $this->submits[0]['prompt']);
        $this->assertStringContainsString('Guide the viewer with the same gentle host.', $this->submits[0]['prompt']);
        Storage::disk('public')->put('reels/room4.jpg', $this->jpeg(704, 450));
        $this->getJson($diagramUrl)->assertUnprocessable();
        $signed = $this->getJson("/api/studio/workspaces/{$id}")->assertOk()->json('data.videoFiles');
        $this->get($signed['clips']['take0'])->assertOk();
        $files[4]->forceFill(['is_hidden' => true])->save();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($diagramUrl)->assertNotFound();
        $this->getJson("/api/studio/workspaces/{$id}")->assertStatus(403);
        $this->getJson($signed['clips']['take0'])->assertForbidden();
        foreach (array_values($signed['renders'])[0] as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }

    public function test_flags_revoke_access_before_charging_and_recheck_the_photos_before_fal(): void
    {
        $workspace = $this->draft($this->tester());
        $url = "/api/studio/workspaces/{$workspace->id}/generate";
        $payload = ['requestId' => 'my-order', 'version' => 1];
        config(['studio_videos.continuous_reels' => false]);
        $this->postJson($url, $payload)->assertStatus(503);
        config(['studio_videos.continuous_reels' => true]);
        $this->postJson($url, ['version' => 3, 'requestId' => 'stale'])->assertConflict();
        $this->postJson($url, $payload)->assertAccepted();
        Storage::disk('public')->delete($workspace->media[0]['mediaRef']);
        $this->runJob($workspace->id);
        $this->assertSame('failed', $workspace->refresh()->status);
        $this->assertEmpty($this->submits);
        $this->assertEmpty($this->uploads);
    }

    public function test_entire_template_id_range_and_plan_requirements_work_without_external_fixtures(): void
    {
        $validator = app(TimelineValidator::class);
        $ids = ['m1', 'm2', 'm3'];
        $plans = [1105, 1109, 1110, 1111, 1112, 1114, 1115, 1116, 1117, 1130, 1131, 1133, 1135, 1136, 1139, 1140, 1142, 1145, 1147];
        foreach (range(1001, 1200) as $id) {
            $input = $this->timeline($id);
            if (in_array($id, $plans, true)) {
                try {
                    $validator->validate($input, $ids);
                    $this->fail("Plan missing on template {$id}");
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey('timeline.continuousReel', $exception->errors());
                }
                $input['continuousReel']['floorplanMediaId'] = 'file:99';
            }
            $this->assertSame($id, $validator->validate($input, $ids)['continuousReel']['templateId']);
        }
        $this->tester();
        foreach ([0, 11, 1000, 1201, '1200'] as $invalid) {
            $input = $this->timeline();
            $input['continuousReel']['templateId'] = $invalid;
            $this->postJson('/api/studio/videos/timeline/validate', ['timeline' => $input, 'mediaIds' => $ids])->assertUnprocessable();
        }
        Http::assertNothingSent();
        Queue::assertNotPushed(ProcessStudioVideo::class);
    }

    private function enableBilling(): void
    {
        config([
            'studio.client_access_enabled' => true, 'listing-studio.paid_enabled' => true,
            'listing-studio.paid_services.video' => true, 'listing-studio.paid_checkout_enabled' => true,
            'listing-studio.stripe_enabled' => true,
        ]);
    }

    public function test_launch_boundary_preserves_drafts_and_existing_staff_and_billing_rules(): void
    {
        $this->enableBilling();
        $before = Carbon::parse('2027-01-01 04:59:59 UTC');
        $pending = [];
        $this->travelTo($before);
        foreach (['superadmin', 'editing_manager', 'admin', 'editor', 'client', 'salesRep'] as $i => $role) {
            $user = User::factory()->create(['role' => $role, 'metadata' => ['team_id' => 100], 'account_status' => 'active']);
            Sanctum::actingAs($user);
            $draft = $this->draft($user, [1089, 1098, 1126, 1198, 1199, 1200][$i]);
            $url = "/api/studio/workspaces/{$draft->id}";
            $this->getJson($url)->assertOk();
            $request = ['version' => 1, 'requestId' => "launch-{$role}"];
            if (in_array($role, ['superadmin', 'editing_manager'], true)) {
                $this->postJson($url.'/generate', $request)->assertAccepted();

                continue;
            }
            $this->postJson($url.'/generate', $request)->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
            $this->postJson($url.'/video-checkout')->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
            $this->assertSame('draft', $draft->refresh()->status);
            $pending[] = [$user, $url, $request];
        }
        $this->assertDatabaseCount('listing_studio_orders', 0);
        Queue::assertPushed(ProcessStudioVideo::class, 2);
        $this->travelTo($before->copy()->addSecond());
        foreach ($pending as [$user, $url, $request]) {
            Sanctum::actingAs($user);
            $paid = in_array($user->role, ['salesRep', 'client'], true);
            $price = $this->getJson($url.'/video-price')->assertOk()->assertJsonPath('data.required', $paid);
            if ($paid) {
                $price->assertJsonPath('data.pricing.aiClips', 1)->assertJsonPath('data.pricing.totalPriceCents', 2200);
                $request['billing'] = ['funding' => 'card', 'expectedCents' => 2200];
                $this->postJson($url.'/generate', $request)->assertAccepted()->assertJsonPath('data.generation.phase', 'payment');
            }
            $this->postJson($url.'/generate', $request)->assertAccepted();
        }
        $this->assertDatabaseCount('listing_studio_orders', 2);
        Queue::assertPushed(ProcessStudioVideo::class, 4);
        $this->assertEmpty($this->submits);
    }

    private function listingOrder(User $client): array
    {
        $shoot = Shoot::factory()->create([
            'client_id' => $client->id, 'status' => 'completed', 'workflow_status' => 'delivered',
            'admin_verified_at' => now(), 'completed_at' => now(), 'total_quote' => 0, 'payment_status' => 'paid',
        ]);
        $timeline = $this->timeline(1147);
        $media = [];
        foreach (['edited', 'edited', 'edited', 'floorplan'] as $index => $type) {
            $path = "reels/{$shoot->id}-{$index}.jpg";
            $file = ShootFile::create([
                'shoot_id' => $shoot->id, 'filename' => basename($path), 'stored_filename' => basename($path),
                'path' => $path, 'file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg', 'file_size' => 800,
                'media_type' => $type, 'uploaded_by' => $client->id, 'workflow_stage' => ShootFile::STAGE_VERIFIED,
                'scan_status' => 'clean', 'is_hidden' => false,
            ]);
            if ($type === 'floorplan') {
                $timeline['continuousReel']['floorplanMediaId'] = 'file:'.$file->id;
            } else {
                $media[] = ['id' => 'm'.($index + 1), 'fileId' => $file->id, 'shootId' => $shoot->id];
            }
        }

        return ['name' => 'Floorplan tour', 'presetId' => 'video-editor', 'media' => $media, 'config' => ['timeline' => $timeline]];
    }

    public function test_owned_and_assigned_shoots_keep_plan_privacy_and_bill_the_rep_only(): void
    {
        $this->enableBilling();
        $this->travelTo(Carbon::parse('2027-01-01 05:00:00 UTC'));
        $rep = User::factory()->create(['role' => 'salesRep', 'account_status' => 'active']);
        $client = User::factory()->create(['role' => 'client', 'account_status' => 'active', 'metadata' => ['accountRepId' => $rep->id]]);
        $outsider = User::factory()->create(['role' => 'client', 'account_status' => 'active']);
        $own = $this->listingOrder($rep);
        $assigned = $this->listingOrder($client);
        $other = $this->listingOrder($outsider);
        $uri = '/api/studio/workspaces';
        $planUri = '/api/studio/videos/reel-floorplans/'.$assigned['media'][0]['shootId'];
        $planId = (int) substr($assigned['config']['timeline']['continuousReel']['floorplanMediaId'], 5);
        Sanctum::actingAs($client);
        $this->postJson($uri, $assigned)->assertCreated();
        $this->postJson($uri, $other)->assertForbidden();
        Sanctum::actingAs($outsider);
        $this->getJson($planUri)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($uri, $assigned)->assertForbidden();
        Sanctum::actingAs($rep);
        $this->postJson($uri, $own)->assertCreated();
        $this->postJson($uri, $other)->assertForbidden();
        $this->getJson($planUri)->assertOk()->assertJsonPath('data.0.fileId', $planId);
        $mismatch = $assigned;
        $mismatch['config']['timeline']['continuousReel']['floorplanMediaId'] = $other['config']['timeline']['continuousReel']['floorplanMediaId'];
        $this->postJson($uri, $mismatch)->assertUnprocessable();
        $id = $this->postJson($uri, $assigned)->assertCreated()->json('data.id');
        $order = ['version' => 1, 'requestId' => 'rep-tour', 'billing' => ['funding' => 'card', 'expectedCents' => 2200]];
        $this->postJson("{$uri}/{$id}/generate", $order)->assertAccepted()->assertJsonPath('data.generation.phase', 'payment');
        $this->assertSame($rep->id, ListingStudioOrder::sole()->client_id);
        Sanctum::actingAs($client);
        $this->getJson("{$uri}/{$id}")->assertForbidden();
        Sanctum::actingAs($rep);
        $client->forceFill(['metadata' => ['accountRepId' => null]])->save();
        $this->getJson("{$uri}/{$id}")->assertForbidden();
        $this->getJson($planUri)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("{$uri}/{$id}/video-checkout")->assertForbidden();
        Queue::assertNotPushed(ProcessStudioVideo::class);
        $this->assertEmpty($this->submits);

        $this->tester();
        $this->postJson($uri, $other)->assertCreated();
        $other['media'][0]['fileId'] = (int) substr($other['config']['timeline']['continuousReel']['floorplanMediaId'], 5);
        $other['config']['timeline'] = $this->timeline(1200);
        $this->postJson($uri, $other)->assertUnprocessable();
    }

    public function test_unavailable_media_tools_roles_and_switches_do_not_open_checkout(): void
    {
        $this->enableBilling();
        $this->travelTo(Carbon::parse('2027-01-01 05:00:00 UTC'));
        $catalog = '/api/studio/videos/catalog';
        $this->getJson($catalog)->assertUnauthorized();
        foreach (['photographer', 'guest'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'secondary_roles' => ['salesRep']]));
            $this->getJson($catalog)->assertForbidden();
            $this->postJson('/api/studio/videos/timeline/validate')->assertForbidden();
        }
        $client = User::factory()->create(['role' => 'client', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($client);
        config(['studio.client_access_enabled' => false]);
        $this->getJson($catalog)->assertForbidden();
        config(['studio.client_access_enabled' => true]);
        $draft = $this->draft($client, 1200);
        $url = "/api/studio/workspaces/{$draft->id}";
        $finder = new ExecutableFinder;
        config(['studio.ffmpeg_path' => $finder->find('ffmpeg'), 'studio.ffprobe_path' => $finder->find('ffprobe')]);
        $this->getJson($catalog)->assertOk()->assertJsonPath('data.creation.continuousReel', true);
        $request = ['version' => 1, 'requestId' => 'blocked', 'billing' => ['funding' => 'card', 'expectedCents' => 2200]];
        foreach (['studio.ffmpeg_path' => '/missing/ffmpeg', 'studio.ffprobe_path' => '/missing/ffprobe',
            'services.fal.key' => null, 'studio_videos.continuous_reels' => false] as $key => $disabled) {
            $original = config($key);
            config([$key => $disabled]);
            $this->getJson($catalog)->assertOk()->assertJsonPath('data.creation.continuousReel', false);
            $this->getJson($url.'/video-price')->assertOk()->assertJsonPath('data.available', false);
            $this->postJson($url.'/generate', $request)->assertStatus(503);
            config([$key => $original]);
        }
        config(['listing-studio.paid_services.video' => false]);
        $this->postJson($url.'/generate', $request)->assertStatus(503);
        config(['studio_videos.generation_enabled' => false]);
        $this->postJson($url.'/generate', $request)->assertUnprocessable();
        config(['studio_videos.enabled' => false]);
        $this->getJson($catalog)->assertNotFound();
        $this->assertSame('draft', $draft->refresh()->status);
        $this->assertDatabaseCount('listing_studio_orders', 0);
        Queue::assertNotPushed(ProcessStudioVideo::class);
        $this->assertEmpty($this->submits);
    }

    public function test_revoked_owner_or_unwritable_workspace_stops_the_worker_before_photo_upload(): void
    {
        foreach (['locked', 'blocked'] as $mode) {
            $user = $this->tester();
            $draft = $this->draft($user, 1089);
            $this->postJson("/api/studio/workspaces/{$draft->id}/generate", ['version' => 1, 'requestId' => $mode])->assertAccepted();
            if ($mode === 'locked') {
                $user->forceFill(['locked_at' => now()])->save();
            } else {
                File::put(ContinuousReelFiles::disk()->path(ContinuousReelFiles::PREFIX.$draft->id), 'occupied');
            }
            $this->runJob($draft->id);
            $this->assertSame('failed', $draft->refresh()->status, $mode);
            $this->assertEmpty($this->uploads);
            $this->assertEmpty($this->submits);
        }
    }

    public function test_showcase_assets_require_studio_access_and_match_the_template_and_digest(): void
    {
        $bytes = 'demo';
        $hash = hash('sha256', $bytes);
        $url = "/api/studio/videos/reel-previews/1005/{$hash}";
        $source = $this->root.'/stage';
        $manifest = $source.'/manifest.json';
        $dir = config('studio_videos.reel_previews').'/1005';
        $file = '/1005/'.$hash.'.mp4';
        $entry = ['home' => 'Palm House', 'sha256' => $hash, 'bytes' => strlen($bytes)];
        File::ensureDirectoryExists($source.'/1005');
        File::put($manifest, json_encode(['1005' => [$entry]]));
        File::put($source.$file, 'xxxx');
        $command = 'studio:reel-previews';
        $args = ['manifest' => $manifest];
        $install = $args + ['--install' => true];
        if (function_exists('posix_getgid')) {
            $install['--group'] = posix_getgid();
        }
        $this->artisan($command, $install)->assertFailed();
        $this->assertDirectoryDoesNotExist($dir);
        File::put($source.$file, $bytes);
        $this->artisan($command, $args)->assertSuccessful();
        $this->assertDirectoryDoesNotExist($dir);
        $this->artisan($command, $install)->expectsOutput('Installed 1 previews. Reused 0.')->assertSuccessful();
        $this->artisan($command, $install)->expectsOutput('Installed 0 previews. Reused 1.')->assertSuccessful();
        $this->artisan($command, $args + ['--installed' => true])->assertSuccessful();
        $this->assertSame($bytes, File::get($dir.'/'.$hash.'.mp4'));
        File::put($manifest, json_encode(['1005' => [['bytes' => 8] + $entry]]));
        $this->artisan($command, $args + ['--installed' => true])->assertFailed();
        File::put($manifest, json_encode(['../1005' => [$entry]]));
        $this->artisan($command, $install)->assertFailed();
        $this->getJson($url)->assertUnauthorized();
        $this->tester();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Cache-Control', 'max-age=3600, private');
        Sanctum::actingAs(User::factory()->create(['role' => 'salesRep', 'account_status' => 'active']));
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->get($url, ['Range' => 'bytes=0-1'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-1/4')->assertHeader('Cache-Control', 'max-age=3600, private');
        $this->get(str_replace('1005', '1004', $url))->assertNotFound();
        $this->get($url.'x')->assertNotFound();
    }
}
