<?php

namespace Tests\Feature;

use App\Jobs\RenderHolidayVideo;
use App\Models\LightboxAiEdit;
use App\Models\ListingStudioOrderItem;
use App\Models\StudioHolidayVideo;
use App\Models\User;
use App\Services\FalService;
use App\Services\LightboxAi\EditAccess;
use App\Services\LightboxAi\EditFiles;
use App\Services\ListingStudio\ListingStudioPaidMedia;
use App\Services\ListingStudio\ListingStudioPaidStorage;
use App\Services\Studio\HolidayVideo;
use App\Services\Studio\HolidayWeather;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class HolidayVideoTest extends TestCase
{
    use RefreshDatabase;

    private const POST = 'https://queue.fal.run/'.FalService::KLING_25_TURBO_IMAGE_TO_VIDEO;
    private const RECEIPT = 'https://queue.fal.run/fal-ai/kling-video/requests/movie-1';
    private const CLIP = 'https://v3.fal.media/fixture.mp4';

    protected function setUp(): void
    {
        parent::setUp();
        config(['listing-studio.paid_enabled' => true, 'listing-studio.paid_services.holiday' => true,
            'lightbox-ai.enabled' => true, 'lightbox-ai.tools.holiday.enabled' => true,
            'services.fal.key' => 'test-fal', 'services.fal.test_mode' => false, 'services.fal.workspace_queue_connection' => 'studio']);
        foreach ([LightboxAiEdit::DISK, ListingStudioPaidStorage::DISK] as $name) {
            $disk = Storage::fake($name, config('filesystems.disks.'.$name));
            $disk->makeDirectory('');
            $disk->setVisibility('', 'private');
        }
        Queue::fake();
        Http::preventStrayRequests();
        $this->mock(EditAccess::class)->shouldReceive('assertCurrent')->andReturn(collect());
    }

    public function test_without_motion_or_a_completed_still_there_are_no_sidecar_reads_or_writes(): void
    {
        $edit = $this->edit();
        $original = $edit->getAttributes();
        DB::enableQueryLog();
        foreach ([['options' => '{}'], ['options' => '{"video":1}'], ['options' => '{"santa":"false"}'],
            ['source_kind' => 'ordered'], ['status' => 'processing'], ['tool' => 'twilight'], ['quota_state' => 'released'],
            ['private_bytes_deleted_at' => now()], ['expires_at' => now()->subMinute()]] as $invalid) {
            $edit->setRawAttributes($invalid + $original);
            HolidayVideo::enqueue($edit);
            $this->assertNull(HolidayVideo::status($edit));
        }
        $this->assertSame([], DB::getQueryLog());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_opted_in_ready_photo_has_a_short_grace_period_while_enqueue_commits(): void
    {
        $edit = $this->edit();
        $this->assertSame('queued', HolidayVideo::status($edit));
        $this->travel(91)->seconds();
        $this->assertSame('failed', HolidayVideo::status($edit));
        $this->assertSame('ready', $edit->fresh()->status);
    }

    public function test_separate_queue_waits_for_commit_and_failure_never_reverses_a_finished_photo(): void
    {
        config(['queue.connections.studio.connection' => 'separate_queue_database']);
        $edit = $this->edit();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        DB::transaction(function () use ($edit) {
            HolidayVideo::enqueue($edit);
            $this->assertSame('queued', StudioHolidayVideo::sole()->status);
        });
        $this->assertSame('failed', HolidayVideo::status($edit));
        $this->assertSame('queue_unavailable', StudioHolidayVideo::sole()->error_code);
        $this->assertSame('ready', $edit->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_shared_database_dispatch_failure_rolls_back_only_the_video_row(): void
    {
        $edit = $this->edit();
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        HolidayVideo::enqueue($edit);
        $this->assertDatabaseCount('studio_holiday_videos', 0);
        $this->assertSame('ready', $edit->fresh()->status);
        $this->assertSame('consumed', $edit->fresh()->quota_state);
        Http::assertNothingSent();
    }

    public function test_motion_uses_the_exact_private_png_without_santa_and_replays_the_same_receipt(): void
    {
        $edit = $this->edit();
        $still = EditFiles::disk()->get($edit->result_path);
        $clip = $this->clip();
        Http::fake([
            self::POST => Http::response(['request_id' => 'movie-1']),
            self::RECEIPT.'/status' => Http::sequence()->push(['status' => 'IN_PROGRESS'])->push(['status' => 'COMPLETED'])->push(['status' => 'COMPLETED']),
            self::RECEIPT.'/response' => Http::response(['video' => ['url' => self::CLIP]]),
            self::CLIP => Http::sequence()->push('', 503)->push($clip),
        ]);
        HolidayVideo::enqueue($edit);
        HolidayVideo::enqueue($edit);
        Queue::assertPushedOn('studio', RenderHolidayVideo::class, fn ($job) => $job->connection === 'studio');
        Queue::assertPushed(RenderHolidayVideo::class, 1);
        $this->assertDatabaseCount('studio_holiday_videos', 1);
        $this->assertSame('queued', HolidayVideo::status($edit));
        $this->advance();
        $this->assertSame('processing', HolidayVideo::status($edit));
        $this->assertSame('movie-1', StudioHolidayVideo::sole()->provider_request_id);
        Http::assertSent(fn (Request $request) => $request->url() === self::POST && $request->method() === 'POST'
            && $request['duration'] === '5' && $request['image_url'] === 'data:image/png;base64,'.base64_encode($still)
            && $request['prompt'] === HolidayWeather::motionPrompt($edit->options)
            && $request['negative_prompt'] === HolidayWeather::motionNegativePrompt($edit->options));
        $this->advance();
        $this->advance();
        $this->assertSame('processing', HolidayVideo::status($edit));
        $this->advance();
        $this->advance();
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        $this->assertSame('completed', HolidayVideo::status($edit));
        $this->assertSame(['status' => 'completed'], StudioHolidayVideo::sole()->toArray());
        $response = HolidayVideo::download($edit);
        $this->assertSame('video/mp4', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame($clip, file_get_contents($response->getFile()->getPathname()));
        $this->assertSame(0660, fileperms($response->getFile()->getPathname()) & 0777);
        $this->assertSame($still, EditFiles::disk()->get($edit->result_path));
        $this->assertSame('consumed', $edit->fresh()->quota_state);
        EditFiles::disk()->put($edit->result_path, 'replaced photo');
        $this->assertDenied($edit);
        EditFiles::disk()->put($edit->result_path, $still);
        $edit->fresh()->update(['expires_at' => now()->subMinute()]);
        $this->assertDenied($edit);
    }

    public function test_santa_order_uses_the_paid_jpeg_and_denies_a_stale_download_after_refund(): void
    {
        $item = $this->paid();
        $still = Storage::disk(ListingStudioPaidStorage::DISK)->get($item->output_descriptor['path']);
        $this->fakeResult(self::CLIP, $this->clip());
        HolidayVideo::enqueue($item);
        $this->advance();
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['image_url'] === 'data:image/jpeg;base64,'.base64_encode($still)
            && $request['prompt'] === HolidayWeather::motionPrompt($item->options)
            && $request['negative_prompt'] === HolidayWeather::motionNegativePrompt($item->options));
        $this->advance();
        $this->assertSame('completed', HolidayVideo::status($item));
        $path = Storage::disk(ListingStudioPaidStorage::DISK)->path('items/'.$item->id.'/holiday.mp4');
        $this->assertSame($path, HolidayVideo::download($item)->getFile()->getPathname());
        $this->assertSame(0660, fileperms($path) & 0777);
        $item->order()->update(['refunded_amount_cents' => 1000]);
        $this->assertDenied($item);
        $this->assertSame('completed', $item->fresh()->status);
    }

    public function test_ambiguous_submit_does_not_resubmit_or_disturb_an_already_delivered_still(): void
    {
        $edit = $this->edit();
        Http::fake([self::POST => Http::response('uncertain', 503)]);
        HolidayVideo::enqueue($edit);
        $this->advance();
        HolidayVideo::enqueue($edit);
        $this->advance();
        $this->assertSame('failed', HolidayVideo::status($edit));
        $video = StudioHolidayVideo::sole();
        $this->assertSame('submission_unconfirmed', $video->error_code);
        $this->assertNotNull($video->submission_started_at);
        $this->assertNull($video->provider_request_id);
        // Simulate a worker dying between the POST and the receipt write.
        $video->update(['status' => 'processing', 'error_code' => null]);
        $this->advance();
        $this->assertSame('failed', HolidayVideo::status($edit));
        $this->assertSame('ready', $edit->fresh()->status);
        $this->assertSame('consumed', $edit->fresh()->quota_state);
        Http::assertSentCount(1);
    }

    public function test_changed_opt_in_and_disabled_credentials_prevent_submission(): void
    {
        $edit = $this->edit();
        HolidayVideo::enqueue($edit);
        $edit->fresh()->update(['options' => []]);
        $this->advance();
        $this->assertSame('source_unavailable', StudioHolidayVideo::sole()->error_code);
        $item = $this->paid();
        HolidayVideo::enqueue($item);
        config(['services.fal.key' => '']);
        $this->advance();
        $this->assertSame('failed', HolidayVideo::status($item));
        $this->assertSame('completed', $item->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_untrusted_result_host_is_not_contacted(): void
    {
        $this->fakeResult('https://fal.media.invalid/fixture.mp4', '');
        $edit = $this->edit();
        HolidayVideo::enqueue($edit);
        $this->advance();
        $this->advance();
        Http::assertSentCount(3);
        $this->assertSame('failed', HolidayVideo::status($edit));
        $this->assertDenied($edit);
    }

    public function test_a_real_mp4_with_the_wrong_duration_never_replaces_the_still_or_creates_a_clip(): void
    {
        $this->fakeResult(self::CLIP, $this->clip(1));
        $edit = $this->edit();
        HolidayVideo::enqueue($edit);
        $this->advance();
        $this->advance();
        $this->assertSame('failed', HolidayVideo::status($edit));
        $this->assertSame([$edit->result_path], EditFiles::disk()->files());
        $this->assertSame('ready', $edit->fresh()->status);
    }

    private function assertDenied(LightboxAiEdit|ListingStudioOrderItem $source): void
    {
        try {
            HolidayVideo::download($source);
            $this->fail('A stale or unavailable private movie was returned.');
        } catch (HttpExceptionInterface $failure) {
            $this->assertSame(404, $failure->getStatusCode());
        }
    }

    private function advance(): void
    {
        (new RenderHolidayVideo(StudioHolidayVideo::max('id')))->handle(app(HolidayVideo::class));
    }

    private function fakeResult(string $url, string $bytes): void
    {
        Http::fake([
            self::POST => Http::response(['request_id' => 'movie-1']),
            self::RECEIPT.'/status' => Http::response(['status' => 'COMPLETED']),
            self::RECEIPT.'/response' => Http::response(['video' => ['url' => $url]]),
            self::CLIP => Http::response($bytes),
        ]);
    }

    private function clip(int $seconds = 5): string
    {
        $path = tempnam(sys_get_temp_dir(), 'holiday-video-test-');
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=96x64:rate=12',
                '-t', (string) $seconds, '-c:v', 'libx264', '-threads', '1', '-f', 'mp4', $path]))->mustRun();
            return file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    private function edit(): LightboxAiEdit
    {
        $edit = LightboxAiEdit::create([
            'actor_id' => 3, 'quota_owner_id' => 3, 'shoot_id' => 1, 'shoot_file_id' => 2,
            'source_kind' => 'delivered', 'source_version' => 1, 'source_signature' => 'signature',
            'source_ids' => [2], 'tool' => 'holiday', 'options' => ['video' => true, 'decorations' => 'maximum'],
            'lineage' => [], 'recipe_version' => 'lightbox-v2', 'identity_key' => 'fixture',
            'quota_bucket' => 'staff', 'quota_state' => 'consumed', 'status' => 'ready', 'expires_at' => now()->addDay(),
        ]);
        $edit->update(['result_path' => EditFiles::path($edit->id, 'clean.png')]);
        EditFiles::put($edit->result_path, UploadedFile::fake()->image('photo.png', 2048, 1536)->get());
        return $edit;
    }

    private function paid(): ListingStudioOrderItem
    {
        $client = User::factory()->create(['role' => 'client']);
        $base = ['client_id' => $client->id, 'kind' => 'ai_edit', 'service' => 'holiday', 'created_at' => now(), 'updated_at' => now()];
        $source = ['source_kind' => 'upload', 'source_id' => Str::uuid(), 'source_snapshot' => '{}', 'options' => '{"santa":true}'];
        $quote = (string) Str::uuid();
        $order = (string) Str::uuid();
        $workspace = (string) Str::uuid();
        DB::table('listing_studio_quotes')->insert($base + $source + ['id' => $quote, 'pricing_snapshot' => '{}',
            'catalog_version' => 'v1', 'request_hash' => 'fixture', 'expires_at' => now()]);
        DB::table('listing_studio_orders')->insert($base + ['id' => $order, 'quote_id' => $quote,
            'funding_method' => 'card', 'funding_status' => 'settled', 'paid_amount_cents' => 1000,
            'total_cents' => 1000, 'pricing_snapshot' => '{}', 'idempotency_key' => Str::uuid(), 'request_hash' => 'fixture']);
        DB::table('listing_studio_order_items')->insert($base + $source + ['id' => Str::uuid(), 'order_id' => $order,
            'status' => 'completed', 'completed_at' => now(), 'workspace_id' => $workspace, 'instructions' => '']);
        $item = ListingStudioOrderItem::sole();
        $path = 'studio/workspaces/'.$workspace.'/photo.jpg';
        Storage::disk(ListingStudioPaidStorage::DISK)->put($path, UploadedFile::fake()->image('photo.jpg')->get());
        $item->update(['output_descriptor' => app(ListingStudioPaidMedia::class)->completeOutput($item,
            ['disk' => ListingStudioPaidStorage::DISK, 'path' => $path])]);
        return $item->fresh();
    }
}
