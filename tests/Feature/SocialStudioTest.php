<?php

namespace Tests\Feature;

use App\Jobs\ProcessSocialPost;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\Scanning\ClamAvClient;
use App\Services\Scanning\ClamAvScanResult;
use App\Services\SocialProviders\Publisher;
use App\Services\SocialStudio\SocialDispatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SocialStudioTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/social-studio/';

    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=';

    private User $client;

    private object $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Event::fake();
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('social_studio');
        Storage::fake('public');
        config(['social_studio.dispatch_enabled' => false, 'social_studio.direct_channels' => ['instagram', 'tiktok'],
            'clamav.scan_on_upload' => false]);
        $this->client = User::factory()->create();
        $this->actingAs($this->client);
        $this->provider = new class
        {
            public bool $connected = true;

            public bool $compatible = true;

            public int $sent = 0;

            public int $polled = 0;

            public array $result = ['status' => 'processing', 'receiptId' => 'provider-job'];

            public array $pollResult = ['status' => 'published', 'receiptId' => 'post-1', 'receiptUrl' => 'https://example.org/1'];

            public function canPublish(...$params): bool
            {
                return $this->connected;
            }

            public function validMedia(string $channel, string $format, string $caption, array $files): bool
            {
                return $this->compatible && is_readable($files[0]['path']) && $files[0]['mime'] === 'image/png';
            }

            public function publish(...$params): array
            {
                $this->sent++;
                if (! $this->result) {
                    throw new \RuntimeException('uncertain submission with sensitive details');
                }

                return $this->result;
            }

            public function poll(int $clientId, array $post): array
            {
                $this->polled++;
                if ($post['receiptId'] !== 'provider-job') {
                    throw new \RuntimeException('unexpected receipt');
                }

                return $this->pollResult;
            }
        };
        $this->app->instance(Publisher::class, $this->provider);
    }

    private function upload(): string
    {
        return $this->post(self::API.'assets', ['file' => UploadedFile::fake()->createWithContent('asset.png', base64_decode(self::PIXEL))],
            ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.mime', 'image/png')->json('data.id');
    }

    private function delivery(): array
    {
        $shoot = Shoot::factory()->create(['client_id' => $this->client->id, 'status' => 'completed', 'workflow_status' => 'delivered',
            'address' => '10 Elm Lane', 'city' => 'Boston', 'state' => 'MA', 'admin_verified_at' => now(), 'completed_at' => now(),
            'total_quote' => 0, 'payment_status' => 'paid']);
        $file = ShootFile::create(['shoot_id' => $shoot->id, 'filename' => 'room.png', 'stored_filename' => 'room.png',
            'path' => 'social/room.png', 'file_type' => 'image/png', 'mime_type' => 'image/png', 'file_size' => strlen(base64_decode(self::PIXEL)),
            'media_type' => 'photo', 'uploaded_by' => $this->client->id, 'workflow_stage' => ShootFile::STAGE_VERIFIED,
            'scan_status' => 'clean', 'is_hidden' => false]);
        Storage::disk('public')->put('social/room.png', base64_decode(self::PIXEL));

        return [$shoot, $file];
    }

    private function createDesign(?array $listing = null): array
    {
        $assetIds = $listing ? [$listing['coverId']] : [$this->upload()];

        return $this->postJson(self::API.'designs', ['title' => 'Listing', 'format' => 'image',
            'listingId' => $listing['id'] ?? null, 'assetIds' => $assetIds,
            'document' => ['scenes' => [['headline' => '', 'caption' => '  Keep spaces  ']]]])
            ->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.document.scenes.0.headline', '')
            ->assertJsonPath('data.document.scenes.0.caption', '  Keep spaces  ')->json('data');
    }

    private function approval(array $design, string $mode = 'manual', string $channel = 'instagram'): array
    {
        return ['designId' => $design['id'], 'version' => $design['version'], 'approved' => true, 'rightsConfirmed' => true,
            'scheduledAt' => now('UTC')->toISOString(), 'timezone' => 'America/New_York', 'destinations' => [[
                'channel' => $channel, 'mode' => $mode, 'caption' => 'Approved', 'altText' => '',
                'connectionId' => $mode === 'direct' ? (string) Str::uuid() : null, 'assetIds' => $design['assetIds']]]];
    }

    private function submit(array $input, ?string $key = null)
    {
        return $this->postJson(self::API.'posts', $input, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function runPost(string $id): void
    {
        (new ProcessSocialPost($id))->handle(app(SocialDispatch::class));
    }

    public function test_only_authorized_primary_roles_can_access_the_studio(): void
    {
        $this->getJson(self::API.'channels')->assertOk()->assertJsonCount(16, 'data')
            ->assertJsonPath('data.0.manual', true)->assertJsonPath('data.0.direct', false);
        $this->getJson(self::API.'designs', ['X-Impersonate-User-Id' => (string) $this->client->id])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'editor', 'secondary_roles' => ['admin']]))
            ->getJson(self::API.'listings')->assertForbidden();
    }

    public function test_staff_use_released_listing_media_under_their_own_identity_and_permissions(): void
    {
        [$shoot, $file] = $this->delivery();
        $owner = $this->getJson(self::API.'listings')->assertOk()
            ->assertJsonPath('data.listings.0.shootId', $shoot->id)
            ->assertJsonPath('data.listings.0.assets.0.fileId', $file->id)->json('data.listings.0');
        $clientUpload = $this->upload();
        $clientDesign = $this->createDesign($owner);
        foreach (['admin', 'superadmin', 'editing_manager'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $listing = $this->getJson(self::API.'listings')->assertOk()
                ->assertJsonPath('data.listings.0.shootId', $shoot->id)
                ->assertJsonPath('data.listings.0.assets.0.fileId', $file->id)->json('data.listings.0');
            $this->assertNotSame($owner['id'], $listing['id']);
            $this->getJson('/api/marketing-studio/listing-for-photo/'.$shoot->id.'/'.$file->id)->assertOk()->assertJsonPath('id', $listing['id']);
            $this->getJson('/api/marketing-studio/listing-for-photo/'.$shoot->id.'/999999')->assertNotFound();
            $this->getJson(self::API.'assets/'.$listing['coverId'])->assertOk();
            $this->getJson(self::API.'assets/'.$owner['coverId'])->assertNotFound();
            $this->getJson(self::API.'assets/'.$clientUpload)->assertNotFound();
            $this->getJson(self::API.'designs/'.$clientDesign['id'])->assertNotFound();
            $design = $this->createDesign($listing);
            $id = $this->submit($this->approval($design))->assertCreated()->json('data.0.id');
            $this->runPost($id);
            $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'manual_ready']);
        }
        $file->update(['is_client_hidden' => true]);
        $this->getJson(self::API.'assets/'.$listing['coverId'])->assertNotFound();
        $file->update(['is_client_hidden' => false]);
        $this->actingAs(User::factory()->create(['role' => 'admin', 'permission_overrides' => ['deny' => ['media-download']]]));
        $this->getJson(self::API.'listings')->assertOk()->assertJsonCount(0, 'data.listings');
        $this->actingAs($this->client);
        $this->getJson(self::API.'assets/'.$listing['coverId'])->assertNotFound();
        $this->getJson(self::API.'designs/'.$design['id'])->assertNotFound();
    }

    public function test_assets_are_private_deduplicated_scanned_and_tampering_is_detected(): void
    {
        config(['clamav.scan_on_upload' => true]);
        $this->mock(ClamAvClient::class)->shouldReceive('scan')->twice()
            ->andReturn(ClamAvScanResult::infected('synthetic'), ClamAvScanResult::clean());
        $this->post(self::API.'assets', ['file' => UploadedFile::fake()->createWithContent('bad.png', base64_decode(self::PIXEL))],
            ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('social_assets', 0);
        $asset = $this->upload();
        $this->assertSame($asset, $this->upload());
        $this->assertDatabaseCount('social_assets', 1);
        $this->getJson(self::API.'assets/'.$asset)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $this->post(self::API.'assets', ['file' => UploadedFile::fake()->createWithContent('not.png', '<html>')],
            ['Accept' => 'application/json'])->assertUnprocessable();
        $this->actingAs(User::factory()->create())->getJson(self::API.'assets/'.$asset)->assertNotFound();
        $this->postJson(self::API.'designs', ['assetIds' => [$asset], 'title' => 'x', 'format' => 'image', 'document' => []])->assertNotFound();
        Storage::disk('social_studio')->put($this->client->id.'/'.$asset, 'replaced');
        $this->actingAs($this->client)->getJson(self::API.'assets/'.$asset)->assertNotFound();
    }

    public function test_only_eligible_delivered_files_may_be_downloaded_or_used_and_access_is_rechecked(): void
    {
        [$shoot, $file] = $this->delivery();
        $listing = $this->getJson(self::API.'listings?q=Elm')->assertOk()->assertJsonCount(1, 'data.listings')
            ->assertJsonPath('data.listings.0.assetCount', 1)->json('data.listings.0');
        $asset = self::API.'assets/'.$listing['coverId'];
        $this->getJson(self::API.'listings/'.$listing['id'])->assertOk()->assertJsonPath('data.coverId', $listing['coverId']);
        $this->getJson($asset)->assertOk()->assertHeader('Content-Type', 'image/png');
        $design = $this->createDesign($listing);
        $id = $this->submit($this->approval($design))->assertCreated()->json('data.0.id');
        $this->actingAs(User::factory()->create())->getJson(self::API.'listings')->assertJsonCount(0, 'data.listings');
        $this->getJson(self::API.'listings/'.$listing['id'])->assertNotFound();
        $this->getJson($asset)->assertNotFound();
        $this->actingAs($this->client);
        $file->update(['is_client_hidden' => true]);
        $this->getJson($asset)->assertNotFound();
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'needs_attention']);
        $file->update(['is_client_hidden' => false, 'scan_status' => 'quarantined']);
        $this->getJson($asset)->assertNotFound();
        $file->update(['scan_status' => 'clean']);
        $shoot->update(['payment_status' => 'unpaid', 'total_quote' => 50]);
        $this->getJson($asset)->assertNotFound();
        $this->getJson(self::API.'listings')->assertJsonCount(0, 'data.listings');
    }

    public function test_recent_designs_flag_only_current_unapproved_versions_as_drafts(): void
    {
        $design = $this->createDesign();
        $path = self::API.'designs';
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.isDraft', true);
        $approval = $this->approval($design);
        $approval['destinations'][] = $this->approval($design, 'manual', 'facebook')['destinations'][0];
        $posts = $this->submit($approval)->assertCreated()->assertJsonCount(2, 'data')->json('data');
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.isDraft', false);

        foreach ($posts as $post) {
            $this->postJson(self::API.'posts/'.$post['id'].'/cancel')->assertOk();
        }
        $this->getJson($path)->assertOk()->assertJsonPath('data.0.isDraft', false);

        $design['title'] = 'Revised listing';
        $this->putJson($path.'/'.$design['id'], $design)->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.version', 2)->assertJsonPath('data.0.isDraft', true);
    }

    public function test_manual_reminder_is_durable_idempotent_and_uses_the_approved_version(): void
    {
        $design = $this->createDesign();
        $approval = $this->approval($design);
        $key = (string) Str::uuid();
        $this->getJson(self::API.'approvals/'.$key)->assertOk()->assertJsonCount(0, 'data');
        $id = $this->submit($approval, $key)->assertCreated()->assertJsonPath('data.0.status', 'scheduled')->json('data.0.id');
        $this->getJson(self::API.'approvals/'.$key)->assertOk()->assertJsonPath('data.0.id', $id);
        $path = self::API.'posts/'.$id;
        $this->submit($approval, $key)->assertCreated()->assertJsonPath('data.0.id', $id);
        $this->submit($approval)->assertConflict();
        $approval['destinations'][0]['caption'] = 'Changed';
        $this->submit($approval, $key)->assertConflict();
        $this->assertDatabaseCount('social_posts', 1);
        $this->postJson($path.'/complete', ['completed' => true])->assertConflict();
        $design['title'] = 'Changed';
        $this->putJson(self::API.'designs/'.$design['id'], $design)->assertOk()->assertJsonPath('data.version', 2);
        $this->putJson(self::API.'designs/'.$design['id'], $design)->assertConflict();
        $this->submit($approval)->assertConflict();
        $this->artisan('social-studio:tick')->assertSuccessful();
        Queue::assertPushed(ProcessSocialPost::class, fn ($job) => $job->id === $id);
        $this->runPost($id);
        $this->runPost($id);
        $this->getJson($path)->assertOk()->assertJsonPath('data.design.title', 'Listing')->assertJsonCount(2, 'data.events')
            ->assertJsonPath('data.status', 'manual_ready')->assertJsonPath('data.caption', 'Approved');
        $this->postJson($path.'/complete', ['completed' => true, 'receiptUrl' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->postJson($path.'/complete', ['completed' => true, 'receiptUrl' => 'https://example.org/post'])
            ->assertOk()->assertJsonPath('data.status', 'manual_completed')->assertJsonPath('data.receiptId', null);
        $this->postJson($path.'/cancel')->assertConflict();
        $this->assertSame(0, $this->provider->sent);
        $this->actingAs(User::factory()->create())->getJson($path)->assertNotFound();
        $this->getJson(self::API.'approvals/'.$key)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'designs/'.$design['id'])->assertNotFound();
        $this->postJson($path.'/cancel')->assertNotFound();
    }

    public function test_approval_requires_consent_dates_and_supported_options_and_never_silently_changes_mode(): void
    {
        $approval = $this->approval($this->createDesign(), 'direct');
        $this->submit($approval)->assertConflict();
        $this->submit(['approved' => false] + $approval)->assertUnprocessable();
        $this->submit(['rightsConfirmed' => false] + $approval)->assertUnprocessable();
        $this->submit(['scheduledAt' => now()->addDays(91)->toISOString()] + $approval)->assertUnprocessable();
        $this->submit(['scheduledAt' => now()->toDateTimeString()] + $approval)->assertUnprocessable();
        config(['social_studio.dispatch_enabled' => true]);
        $this->provider->compatible = false;
        $this->submit($approval)->assertUnprocessable();
        $this->provider->compatible = true;
        foreach ([['extra' => true], ['audience' => 'unknown'], ['boardId' => 'board'], ['subreddit' => 'bad/'], ['privacy' => 'unknown']] as $option) {
            $approval['destinations'][0]['options'] = $option;
            $this->submit($approval)->assertUnprocessable();
        }
        $this->assertDatabaseCount('social_posts', 0);
    }

    public function test_cancelled_revoked_and_stale_direct_posts_cannot_dispatch(): void
    {
        config(['social_studio.dispatch_enabled' => true]);
        $design = $this->createDesign();
        $id = $this->submit($this->approval($design, 'direct'))->assertCreated()->json('data.0.id');
        $this->postJson(self::API.'posts/'.$id.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->runPost($id);
        $id = $this->submit($this->approval($design, 'direct'))->assertCreated()->json('data.0.id');
        $this->provider->connected = false;
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'needs_attention']);
        $this->provider->connected = true;
        $id = $this->submit($this->approval($design, 'direct'))->assertCreated()->json('data.0.id');
        $this->travel(11)->minutes();
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'needs_attention']);
        $this->assertSame(0, $this->provider->sent);
    }

    public function test_direct_provider_one_submission_only_then_poll_for_a_final_receipt(): void
    {
        config(['social_studio.dispatch_enabled' => true]);
        $approval = ['scheduledAt' => now()->addMinute()->toISOString()] + $this->approval($this->createDesign(), 'direct');
        $id = $this->submit($approval)->assertCreated()->json('data.0.id');
        $this->runPost($id);
        $this->assertSame(0, $this->provider->sent);
        $this->travel(2)->minutes();
        $this->runPost($id);
        $this->runPost($id);
        $this->postJson(self::API.'posts/'.$id.'/cancel')->assertConflict();
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'processing', 'receipt_id' => 'provider-job']);
        $this->travel(2)->minutes();
        $this->runPost($id);
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'published', 'receipt_id' => 'post-1']);
        $this->assertSame(1, $this->provider->sent);
        $this->assertSame(1, $this->provider->polled);
    }

    public function test_provider_exception_or_absent_receipt_are_never_retried_or_reported_as_published(): void
    {
        config(['social_studio.dispatch_enabled' => true]);
        $design = $this->createDesign();
        foreach ([[], ['status' => 'published'], ['status' => 'processing']] as $result) {
            $this->provider->result = $result;
            $id = $this->submit($this->approval($design, 'direct'))->assertCreated()->json('data.0.id');
            $this->runPost($id);
            $this->runPost($id);
            $this->getJson(self::API.'posts/'.$id)->assertOk()->assertJsonPath('data.status', 'unknown')->assertDontSee('sensitive details');
        }
        $this->assertSame(3, $this->provider->sent);
        $this->assertSame(0, $this->provider->polled);
    }

    public function test_tiktok_transport_receipt_requires_manual_action_and_cannot_prove_publication(): void
    {
        config(['social_studio.dispatch_enabled' => true]);
        $design = $this->createDesign();
        $this->provider->pollResult = ['status' => 'manual_ready', 'receiptId' => 'inbox'];
        $id = $this->submit($this->approval($design, 'direct', 'tiktok'))->assertCreated()->json('data.0.id');
        $this->runPost($id);
        $this->travel(2)->minutes();
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'manual_ready', 'receipt_id' => 'inbox']);
        $this->postJson(self::API.'posts/'.$id.'/cancel')->assertConflict();
        $this->postJson(self::API.'posts/'.$id.'/complete', ['completed' => true])->assertOk()->assertJsonPath('data.status', 'manual_completed');
        $this->provider->result = ['status' => 'published', 'receiptId' => 'not-supported'];
        $id = $this->submit($this->approval($design, 'direct', 'tiktok'))->assertCreated()->json('data.0.id');
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'unknown']);
    }

    public function test_stale_dispatch_is_reconciled_without_a_second_attempt(): void
    {
        config(['social_studio.dispatch_enabled' => true]);
        $id = $this->submit($this->approval($this->createDesign(), 'direct'))->assertCreated()->json('data.0.id');
        DB::table('social_posts')->where('id', $id)->update(['status' => 'dispatching', 'updated_at' => now()->subMinutes(11)]);
        $this->artisan('social-studio:tick')->assertSuccessful();
        Queue::assertPushed(ProcessSocialPost::class, fn ($job) => $job->id === $id);
        $this->runPost($id);
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'unknown']);
        $this->assertSame(0, $this->provider->sent);
    }

    public function test_media_references_cannot_be_hidden_inside_a_document_or_sent_unrendered(): void
    {
        [, $source] = $this->delivery();
        $listing = $this->getJson(self::API.'listings')->assertOk()->json('data.listings.0');
        $design = $this->createDesign($listing);
        $design['document']['scenes'][0]['media'] = ['id' => $listing['coverId'], 'url' => ''];
        $path = self::API.'designs/'.$design['id'];
        $this->putJson($path, ['assetIds' => []] + $design)->assertUnprocessable();
        $this->putJson($path, $design)->assertOk();
        $design['version'] = 2;
        config(['social_studio.dispatch_enabled' => true]);
        $intent = $this->approval($design, 'direct');
        $intent['destinations'][] = $this->approval($design, 'manual', 'facebook')['destinations'][0];
        $this->submit($intent)->assertNotFound();
        $this->assertDatabaseCount('social_posts', 0);
        $render = $this->upload();
        $intent['destinations'][0]['assetIds'] = [$render];
        $this->submit($intent)->assertCreated()->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('social_post_events', 2);
        $this->getJson(self::API.'assets/'.$render)->assertOk();
        $source->update(['is_client_hidden' => true]);
        $this->getJson(self::API.'assets/'.$render)->assertNotFound();
        $this->postJson(self::API.'designs', ['title' => 'Reuse', 'format' => 'image', 'document' => [], 'assetIds' => [$render]])->assertNotFound();
    }

    public static function uploadCases(): array
    {
        return ['approved' => [false, false], 'release withdrawn during upload' => [true, false],
            'stop remaining uploads on withdrawal' => [true, true],
            'disconnect accepted post' => [false, false, 200], 'incomplete disconnect' => [false, false, 503]];
    }

    #[DataProvider('uploadCases')]
    public function test_real_adapter_and_queue_roundtrip_with_only_fake_http_and_the_actual_upload_bytes(bool $revoke, bool $carousel, ?int $disconnect = null): void
    {
        $this->app->forgetInstance(Publisher::class);
        config(['social_studio.dispatch_enabled' => true, 'services.post_for_me.api_key' => 'stub',
            'services.post_for_me.upload_hosts' => ['upload.example.org'], 'services.post_for_me.media_hosts' => ['media.example.org']]);
        [, $file] = $this->delivery();
        $listing = $this->getJson(self::API.'listings')->assertOk()->json('data.listings.0');
        $host = 'https://api.postforme.dev/v1/';
        $account = fn () => ['platform' => 'instagram', 'id' => 'spc_demo', 'user_id' => 'native', 'username' => 'test-user',
            'status' => 'connected', 'external_id' => 'repro_'.DB::table('social_provider_profiles')->where('user_id', $this->client->id)->value('reference')];
        $meta = ['total' => 1, 'offset' => 0, 'limit' => 50, 'next' => null];
        $uploaded = [];
        Http::fake([
            $host.'social-accounts/auth-url' => Http::response(['platform' => 'instagram', 'url' => 'https://www.instagram.com/oauth/authorize']),
            $host.'social-accounts?*' => fn () => Http::response(['data' => [$account()], 'meta' => $meta]),
            $host.'social-accounts/spc_demo' => fn () => Http::response($account()),
            $host.'social-accounts/spc_demo/disconnect' => fn () => Http::response(['status' => 'disconnected'] + $account(), $disconnect ?? 200),
            $host.'media/create-upload-url' => Http::response(['upload_url' => 'https://upload.example.org/demo', 'media_url' => 'https://media.example.org/demo']),
            'https://upload.example.org/demo' => function ($request) use ($revoke, $file, &$uploaded) {
                $uploaded[] = $request->body();
                if ($revoke) {
                    $file->update(['is_client_hidden' => true]);
                }

                return Http::response('', 200);
            },
            $host.'social-posts' => fn ($request) => Http::response(['status' => 'processing', 'id' => 'job',
                'external_id' => $request['external_id'], 'social_accounts' => [$account()]]),
            $host.'social-post-results?*' => Http::response(['meta' => $meta, 'data' => [[
                'id' => 'res_confirmed', 'social_account_id' => 'spc_demo', 'post_id' => 'job', 'success' => true,
                'error' => null, 'platform_data' => ['id' => 'confirmed'],
            ]]]),
        ]);
        $this->postJson(self::API.'accounts/link', ['channel' => 'instagram'])->assertOk();
        $connection = $this->postJson(self::API.'accounts/refresh')->assertOk()->json('data.accounts.0.id');
        $design = $this->createDesign($listing);
        if ($carousel) {
            $design['format'] = 'carousel';
            $design = $this->putJson(self::API.'designs/'.$design['id'], $design)->assertOk()->json('data');
        }
        $intent = $this->approval($design, 'direct');
        $intent['destinations'][0]['assetIds'] = array_fill(0, $carousel ? 2 : 1, $this->upload());
        $intent['destinations'][0]['connectionId'] = $connection;
        $id = $this->submit($intent)->assertCreated()->json('data.0.id');
        $this->runPost($id);
        $this->assertSame([base64_decode(self::PIXEL)], $uploaded);
        if ($revoke) {
            $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'needs_attention']);
            Http::assertNotSent(fn ($request) => $request->url() === $host.'social-posts');

            return;
        }
        Http::assertSent(fn ($request) => $request->url() === $host.'social-posts' && $request['external_id'] === 'repro_'.$id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'processing', 'receipt_id' => 'job', 'provider_account_id' => 'spc_demo']);
        $this->getJson(self::API.'posts/'.$id)->assertOk()->assertDontSee('spc_demo');
        if ($disconnect) {
            $this->postJson(self::API.'accounts/'.$connection.'/disconnect')->assertStatus($disconnect);
            $this->assertFalse(app(Publisher::class)->canPublish($this->client->id, $connection, 'instagram', 'image'));
            if ($disconnect === 503) {
                $this->postJson(self::API.'accounts/refresh')->assertOk()
                    ->assertJsonPath('data.accounts.0.disconnectPending', true)
                    ->assertJsonPath('data.accounts.0.formats', []);
            }
        }
        config(['social_studio.dispatch_enabled' => false, 'social_studio.direct_channels' => []]);
        $this->travel(2)->minutes();
        $this->runPost($id);
        $this->assertDatabaseHas('social_posts', ['id' => $id, 'status' => 'published', 'receipt_id' => 'confirmed', 'provider_request_id' => 'job']);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->url() === $host.'social-posts'));
    }

    public function test_boolean_platform_id_is_not_a_publication_receipt_and_request_id_is_retained(): void
    {
        $this->app->forgetInstance(Publisher::class);
        config(['social_studio.dispatch_enabled' => false, 'services.post_for_me.api_key' => 'stub']);
        $connection = (string) Str::uuid();
        DB::table('social_provider_accounts')->insert(['id' => $connection, 'user_id' => $this->client->id, 'channel' => 'instagram',
            'identity_hash' => hash('sha256', 'demo'), 'post_for_me_id' => 'spc_demo', 'label' => 'Demo']);
        Http::fake(['https://api.postforme.dev/v1/social-post-results?*' => Http::response([
            'meta' => ['total' => 1, 'offset' => 0, 'limit' => 2, 'next' => null],
            'data' => [['id' => 'res_1', 'post_id' => 'request-1', 'social_account_id' => 'spc_demo',
                'success' => true, 'error' => null, 'platform_data' => ['id' => true]]],
        ])]);
        $result = app(Publisher::class)->poll($this->client->id, ['connectionId' => $connection, 'channel' => 'instagram', 'receiptId' => 'request-1']);
        $this->assertSame('unknown', $result['status']);
        $this->assertSame('request-1', $result['providerRequestId']);
        $this->assertArrayNotHasKey('receiptId', $result);
    }

    public function test_rule_creates_only_new_deliveries_once_and_never_publishes(): void
    {
        $path = self::API.'automation';
        $this->getJson($path)->assertJsonPath('data.enabled', false);
        $this->putJson($path, ['enabled' => true])->assertUnprocessable();
        $this->delivery();
        $this->travel(1)->minutes();
        $settings = ['enabled' => true, 'format' => 'carousel', 'timezone' => 'America/New_York',
            'document' => ['eyebrow' => '', 'caption' => 'Visit {address} in {city}'], 'expiresAt' => now()->addDay()->toISOString()];
        $this->putJson($path, $settings)->assertOk()->assertJsonPath('data.enabled', true);
        $this->delivery();
        $this->artisan('social-studio:tick')->assertSuccessful();
        $this->travel(6)->minutes();
        $this->artisan('social-studio:tick')->assertSuccessful();
        $this->getJson(self::API.'designs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.document.automated', true)
            ->assertJsonPath('data.0.isDraft', false)
            ->assertJsonPath('data.0.document.caption', 'Visit 10 Elm Lane in Boston')->assertJsonPath('data.0.document.eyebrow', '');
        $this->putJson($path, ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
        $this->delivery();
        $this->travel(6)->minutes();
        $this->artisan('social-studio:tick')->assertSuccessful();
        $this->assertDatabaseCount('social_designs', 1);
        $this->assertDatabaseCount('social_posts', 0);
        Queue::assertNotPushed(ProcessSocialPost::class);
    }
}
