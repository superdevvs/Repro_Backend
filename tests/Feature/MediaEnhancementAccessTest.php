<?php

namespace Tests\Feature;

use App\Jobs\ProcessMediaEnhancement;
use App\Models\ListingStudioSubscription;
use App\Models\MediaEnhancement;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\AutoenhanceService;
use App\Services\Shoots\MediaEnhancementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MediaEnhancementAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $client;
    private User $manager;
    private Shoot $shoot;
    private ShootFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->mock(AutoenhanceService::class, fn ($mock) => $mock->shouldReceive('isConfigured')->andReturn(true));
        $this->client = User::factory()->create(['role' => 'client', 'secondary_roles' => []]);
        $this->manager = User::factory()->create(['role' => 'editing_manager']);
        $this->shoot = Shoot::factory()->create(['client_id' => $this->client->id, 'status' => 'delivered',
            'workflow_status' => 'delivered', 'total_quote' => 150, 'payment_status' => 'paid']);
        $this->file = $this->rawFile();
    }

    private function newFile(array $attributes = []): ShootFile
    {
        return ShootFile::create($attributes + ['shoot_id' => $this->shoot->id, 'filename' => 'Kitchen.jpg', 'stored_filename' => 'kitchen.jpg',
            'path' => 'test/kitchen.jpg', 'web_path' => 'test/kitchen-web.jpg', 'file_type' => 'image/jpeg', 'file_size' => 1000,
            'media_type' => 'edited', 'workflow_stage' => 'verified', 'uploaded_by' => $this->manager->id, 'scan_status' => 'clean'])->fresh();
    }

    private function routeFor(?ShootFile $file = null): string
    {
        $file ??= $this->file;
        return "/api/shoots/{$file->shoot_id}/files/{$file->id}/enhancement";
    }

    private function rawFile(array $attributes = []): ShootFile
    {
        return $this->newFile($attributes + ['workflow_stage' => ShootFile::STAGE_TODO, 'media_type' => 'raw']);
    }

    public function test_free_quota_is_per_user_and_kind_and_duplicate_submits_reserve_only_once(): void
    {
        Sanctum::actingAs($this->manager);
        $url = $this->routeFor();
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining', 10)->assertJsonPath('data.destination', 'version')
            ->assertJsonMissingPath('data.max_duration_seconds');
        $id = $this->postJson($url)->assertAccepted()->assertJsonPath('data.remaining', 9)->json('data.job.id');
        $this->postJson($url)->assertAccepted()->assertJsonPath('data.job.id', $id)->assertJsonPath('data.remaining', 9);
        Queue::assertPushed(ProcessMediaEnhancement::class, 1);
        $failed = MediaEnhancement::findOrFail($id);
        $failed->update(['status' => 'failed', 'provider_state' => ['needs_reconciliation' => true]]);
        $this->postJson($url)->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.job.can_retry', false);
        $failed->update(['provider_state' => []]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining', 10);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson($this->routeFor($this->rawFile()))->assertAccepted();
        }
        $this->postJson($url)->assertUnprocessable()->assertJsonPath('code', 'generation_limit_reached')->assertJsonPath('billing', null);
        $video = $this->newFile(['filename' => 'Tour.mp4', 'file_type' => 'video/mp4', 'media_type' => 'video']);
        $this->getJson($this->routeFor($video))->assertOk()->assertJsonPath('data.remaining', 1)->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.max_duration_seconds', 15);
        $this->postJson($this->routeFor($video))->assertConflict();
        $this->assertDatabaseMissing('media_enhancements', ['kind' => 'video']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining', 10);
    }

    public function test_ultra_reserves_workspace_and_enforces_one_active_job_across_users(): void
    {
        $workspace = '22222222-2222-4222-8222-222222222222';
        config(['services.topaz.enabled' => true, 'services.topaz.provider' => 'higgsfield',
            'services.topaz.higgsfield_workspace' => $workspace, 'services.topaz.higgsfield_concurrency' => 1,
            'services.topaz.ffmpeg_path' => PHP_BINARY, 'services.topaz.ffprobe_path' => PHP_BINARY]);
        $this->mock(\App\Services\MediaEnhance\HiggsfieldConnection::class, fn ($connection) => $connection->shouldReceive('connected')->andReturn(true));
        $file = $this->newFile(['filename' => 'tour.mp4', 'file_type' => 'video/mp4']);
        $url = $this->routeFor($file);
        Sanctum::actingAs($this->client);
        $id = $this->postJson($url)->assertAccepted()->assertJsonPath('data.remaining', 0)->assertJsonPath('data.billing.plan', 'free')
            ->assertJsonPath('data.max_duration_seconds', 15)->json('data.job.id');
        $row = MediaEnhancement::findOrFail($id);
        $this->assertSame(['provider' => 'higgsfield', 'workspace' => $workspace], $row->provider_state);
        $this->postJson($url)->assertAccepted()->assertJsonPath('data.job.id', $id);
        $this->postJson($this->routeFor($this->newFile(['filename' => 'second-tour.mp4', 'file_type' => 'video/mp4'])))
            ->assertUnprocessable()->assertJsonPath('code', 'generation_limit_reached')
            ->assertJsonPath('billing.plan', 'free')->assertJsonPath('tool', 'video');
        Sanctum::actingAs($this->manager);
        $this->postJson($url)->assertStatus(429);
        $this->getJson($url)->assertJsonPath('data.remaining', 1)->assertJsonPath('data.max_duration_seconds', 15);
        $row->update(['status' => 'ready', 'preview_path' => 'private/ready.mp4']);
        $this->postJson($url)->assertAccepted();
        config(['services.topaz.enabled' => false]);
        Sanctum::actingAs($this->client);
        $this->getJson($url)->assertOk()->assertJsonPath('data.enabled', true);
    }

    public function test_results_follow_the_account_and_revoked_file_access_and_never_publish_a_client_copy(): void
    {
        Storage::fake('media_enhancements');
        Sanctum::actingAs($this->client);
        config(['services.topaz.enabled' => true, 'services.topaz.provider' => 'fal', 'services.fal.key' => 'fake',
            'services.topaz.ffmpeg_path' => PHP_BINARY, 'services.topaz.ffprobe_path' => PHP_BINARY]);
        $video = $this->newFile(['media_type' => 'video', 'filename' => 'tour.mp4', 'file_type' => 'video/mp4']);
        $url = $this->routeFor($video);
        $id = $this->postJson($url)->assertAccepted()->json('data.job.id');
        $job = MediaEnhancement::findOrFail($id);
        $job->update(['status' => 'ready', 'preview_path' => 'preview.jpg']);
        Storage::disk('media_enhancements')->put('preview.jpg', 'preview');
        $this->get($url.'/preview?job_id='.$id)->assertOk()->assertStreamedContent('preview');
        $this->postJson($url.'/apply', ['job_id' => $id, 'destination' => 'version'])->assertAccepted()->assertJsonPath('data.destination', 'private');
        $this->postJson($url.'/apply', ['job_id' => $id])->assertAccepted();
        Queue::assertPushed(ProcessMediaEnhancement::class, 2);
        $job->update(['final_path' => 'result.jpg', 'status' => 'applied']);
        Storage::disk('media_enhancements')->put('result.jpg', 'accepted');
        $this->get($url.'/download?job_id='.$id)->assertOk()->assertStreamedContent('accepted');
        Sanctum::actingAs($this->manager);
        $this->getJson($url.'/preview?job_id='.$id)->assertNotFound();
        $this->postJson($url.'/apply', ['job_id' => $id])->assertNotFound();
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($this->client);
        $this->shoot->update(['payment_status' => 'unpaid']);
        $this->getJson($url.'/download?job_id='.$id)->assertForbidden();
        $this->shoot->update(['payment_status' => 'paid']);
        $video->update(['is_client_hidden' => true]);
        $this->getJson($url.'/preview?job_id='.$id)->assertForbidden();
    }

    public function test_only_current_paid_live_pro_or_studio_is_unmetered(): void
    {
        config(['services.topaz.provider' => 'higgsfield', 'services.topaz.higgsfield_max_seconds' => 300]);
        $video = $this->routeFor($this->newFile(['filename' => 'Tour.mp4', 'file_type' => 'video/mp4']));
        $plan = ListingStudioSubscription::create(['client_id' => $this->manager->id,
            'stripe_account_id' => 'acct_example', 'livemode' => false, 'stripe_customer_id' => 'cus_owner',
            'stripe_subscription_id' => 'sub_owner', 'stripe_price_id' => 'price_pro', 'plan_code' => 'pro', 'plan_name' => 'Pro',
            'status' => 'active', 'sync_status' => 'synced', 'last_paid_at' => now()->subDay(), 'latest_invoice_status' => 'paid',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addDays(29)]);
        Sanctum::actingAs($this->manager);
        $this->getJson($this->routeFor())->assertOk()->assertJsonPath('data.pro', false);
        $this->getJson($video)->assertOk()->assertJsonPath('data.max_duration_seconds', 15);
        $plan->update(['livemode' => true]);
        $this->postJson($this->routeFor())->assertAccepted()->assertJsonPath('data.pro', true)->assertJsonPath('data.remaining', null);
        $this->getJson($video)->assertOk()->assertJsonPath('data.max_duration_seconds', 120);
        $plan->update(['plan_code' => 'studio']);
        $this->getJson($this->routeFor())->assertOk()->assertJsonPath('data.pro', true);
        $this->getJson($video)->assertOk()->assertJsonPath('data.max_duration_seconds', 120);
        config(['services.topaz.higgsfield_max_seconds' => 60]);
        $this->getJson($video)->assertOk()->assertJsonPath('data.max_duration_seconds', 60);
        config(['services.topaz.provider' => 'fal']);
        $this->getJson($video)->assertOk()->assertJsonPath('data.max_duration_seconds', 120);
        $plan->update(['current_period_end' => now()->subMinute()]);
        $this->getJson($this->routeFor())->assertOk()->assertJsonPath('data.pro', false)->assertJsonPath('data.remaining', 10);
        $this->getJson($video)->assertOk()->assertJsonPath('data.max_duration_seconds', 15);
    }

    public function test_raw_sources_only_and_old_private_edited_purchase_stays_with_its_owner(): void
    {
        Storage::fake('media_enhancements');
        Sanctum::actingAs($this->manager);
        $edited = $this->newFile();
        foreach ([$edited, $this->rawFile(['workflow_stage' => 'completed']), $this->rawFile(['is_ai_edited' => true]),
            $this->rawFile(['is_extra' => true]), $this->rawFile(['media_type' => 'edited'])] as $file) {
            $this->getJson($this->routeFor($file))->assertForbidden();
            $this->postJson($this->routeFor($file))->assertForbidden();
        }
        $camera = $this->rawFile(['filename' => 'original.cr3', 'file_type' => 'application/octet-stream', 'web_path' => null]);
        $this->postJson($this->routeFor($camera))->assertAccepted();
        $legacy = clone $camera;
        $legacy->workflow_stage = null;
        $this->assertSame('photo', app(MediaEnhancementAccess::class)->kind($legacy));
        Sanctum::actingAs($this->client);
        $this->postJson($this->routeFor($camera))->assertForbidden();
        $job = MediaEnhancement::create(['shoot_id' => $this->shoot->id, 'user_id' => $this->client->id,
            'shoot_file_id' => $edited->id, 'source_version' => $edited->content_version, 'kind' => 'photo', 'status' => 'applied',
            'uses_free_allowance' => true, 'destination' => 'private', 'final_path' => 'paid.jpg']);
        Storage::disk('media_enhancements')->put('paid.jpg', 'paid image');
        $download = $this->routeFor($edited).'/download?job_id='.$job->id;
        $this->getJson($this->routeFor($edited))->assertForbidden();
        $this->get($download)->assertOk()->assertStreamedContent('paid image');
        Sanctum::actingAs($this->manager);
        $this->getJson($download)->assertNotFound();
        Sanctum::actingAs($this->client);
        $edited->update(['is_client_hidden' => true]);
        $this->getJson($download)->assertForbidden();
    }

    public function test_every_stack_member_resolves_one_job_and_stale_or_hidden_sources_cannot_be_read_or_applied(): void
    {
        Sanctum::actingAs($this->manager);
        $this->shoot->update(['bracket_mode' => 3]);
        $frames = collect(range(1, 5))->map(fn ($i) => $this->rawFile(['bracket_group' => 2, 'sequence' => $i]));
        $first = $this->routeFor($frames[0]);
        $third = $this->routeFor($frames[2]);
        $id = $this->postJson($third)->assertAccepted()->assertJsonPath('data.job.shoot_file_id', $frames[0]->id)->json('data.job.id');
        $this->postJson($first)->assertAccepted()->assertJsonPath('data.job.id', $id)->assertJsonPath('data.remaining', 9);
        $this->getJson($third)->assertOk()->assertJsonPath('data.job.id', $id);
        $this->getJson($this->routeFor($frames[3]))->assertOk()->assertJsonPath('data.job', null);
        $this->postJson($third, ['stack_file_ids' => [$frames[2]->id, $frames[3]->id]])->assertConflict();
        $row = MediaEnhancement::findOrFail($id);
        $this->assertSame($frames->take(3)->pluck('id')->all(), $row->provider_state['photo_stack']['ids']);
        Queue::assertPushed(ProcessMediaEnhancement::class, 1);
        Storage::fake('media_enhancements');
        Storage::disk('media_enhancements')->put('merged.jpg', 'merged');
        $row->update(['status' => 'ready', 'preview_path' => 'merged.jpg']);
        $this->get($third.'/preview?job_id='.$id)->assertOk()->assertStreamedContent('merged');
        $this->postJson($third.'/apply', ['job_id' => $id])->assertAccepted()->assertJsonPath('data.job.shoot_file_id', $frames[0]->id);
        $this->getJson($this->routeFor($frames[4]).'/preview?job_id='.$id)->assertNotFound();
        $frames[1]->update(['is_client_hidden' => true]);
        $this->postJson($first)->assertConflict();
        $this->getJson($third.'/preview?job_id='.$id)->assertConflict();
        $this->postJson($third.'/apply', ['job_id' => $id])->assertConflict();
        $frames[1]->update(['is_client_hidden' => false, 'is_hidden' => false, 'content_version' => 2]);
        $this->getJson($third)->assertOk()->assertJsonPath('data.job', null);
        $this->getJson($third.'/preview?job_id='.$id)->assertConflict();
        $frames[1]->update(['bracket_group' => 3]);
        $this->postJson($third)->assertAccepted()->assertJsonPath('data.remaining', 8);
    }

    public function test_assignment_size_wins_over_shoot_and_unbracketed_services_are_single_sources(): void
    {
        $this->shoot->update(['bracket_mode' => 5]);
        $category = \App\Models\Category::firstOrCreate(['name' => 'Photography']);
        $assign = function (int $size) use ($category) {
            $service = \App\Models\Service::create(['name' => 'Raw '.$size, 'description' => 'Photos', 'price' => 50,
                'category_id' => $category->id, 'uses_hdr_brackets' => $size > 1, 'delivery_time' => 24,
                'photo_count' => 5, 'pricing_type' => 'fixed', 'upload_intake_type' => \App\Models\Service::INTAKE_PHOTO]);
            return \App\Models\ShootService::create(['shoot_id' => $this->shoot->id, 'service_id' => $service->id,
                'price' => 50, 'quantity' => 1, 'bracket_mode' => $size > 1 ? $size : null]);
        };
        Sanctum::actingAs($this->manager);
        foreach ([3, 5, 1] as $size) {
            $assignment = $assign($size);
            $files = collect(range(1, 5))->map(fn ($i) => $this->rawFile(['shoot_service_id' => $assignment->id,
                'bracket_group' => $size > 1 ? 1 : null, 'sequence' => $i]));
            $id = $this->postJson($this->routeFor($files[0]))->assertAccepted()->json('data.job.id');
            $this->assertSame($files->take($size)->pluck('id')->all(), MediaEnhancement::findOrFail($id)->provider_state['photo_stack']['ids']);
        }
    }

    public function test_photo_preview_reports_the_recorded_worker_phase_on_poll(): void
    {
        Sanctum::actingAs($this->manager);
        $url = $this->routeFor();
        $id = $this->postJson($url)->assertAccepted()->assertJsonPath('data.job.phase', 'queued')->json('data.job.id');
        $poll = $url.'?job_id='.$id;
        $job = MediaEnhancement::findOrFail($id);
        $state = $job->provider_state + ['photo_phase' => 'merging'];
        $job->update(['status' => 'processing', 'provider_state' => $state]);
        $this->getJson($poll)->assertOk()->assertJsonPath('data.job.phase', 'merging');
        $job->update(['provider_state' => $state + ['preview' => ['started_at' => now()->timestamp]]]);
        $this->getJson($poll)->assertOk()->assertJsonPath('data.job.phase', 'enhancing')->assertJsonMissingPath('data.job.provider_state');
        $job->update(['status' => 'ready']);
        $this->getJson($poll)->assertOk()->assertJsonMissingPath('data.job.phase');
        Queue::assertPushed(ProcessMediaEnhancement::class, 1);
    }

    public function test_legacy_untagged_burst_is_inferred_and_unrelated_ids_are_rejected(): void
    {
        $this->shoot->update(['bracket_mode' => null]);
        Sanctum::actingAs($this->manager);
        $frames = collect([21, 22, 23, 34])->map(fn ($i) => $this->rawFile(['filename' => "DSC_{$i}.NEF", 'metadata' => ['captured_at' => '2026:11:30 09:20:00']]));
        $other = $this->rawFile(['filename' => 'DSC_24.NEF', 'uploaded_by' => $this->client->id, 'metadata' => ['captured_at' => '2026:11:30 09:20:00']]);
        $url = $this->routeFor($frames[1]);
        $this->postJson($url, ['stack_file_ids' => [$frames[1]->id, $other->id]])->assertConflict();
        $this->postJson($url, ['stack_file_ids' => [$frames[1]->id, $frames[3]->id]])->assertConflict();
        $id = $this->postJson($url, ['stack_file_ids' => $frames->take(3)->pluck('id')->all()])->assertAccepted()->json('data.job.id');
        $this->getJson($this->routeFor($frames[0]))->assertOk()->assertJsonPath('data.job.id', $id);
        $this->getJson($this->routeFor($frames[3]))->assertOk()->assertJsonPath('data.job', null);
    }

    public function test_tagged_legacy_stack_without_a_recorded_size_splits_at_seven_exposures(): void
    {
        $this->shoot->update(['bracket_mode' => null]);
        Sanctum::actingAs($this->manager);
        $frames = collect(range(1, 9))->map(fn ($index) => $this->rawFile([
            'bracket_group' => 8, 'sequence' => $index,
        ]));
        $id = $this->postJson($this->routeFor($frames[8]))->assertAccepted()->json('data.job.id');
        $this->assertSame($frames->slice(7)->pluck('id')->all(), MediaEnhancement::findOrFail($id)->provider_state['photo_stack']['ids']);
        $this->getJson($this->routeFor($frames[6]))->assertOk()->assertJsonPath('data.job', null);
    }

    public function test_version_changes_and_non_photographic_sources_are_rejected(): void
    {
        Sanctum::actingAs($this->manager);
        $url = $this->routeFor();
        $id = $this->postJson($url)->assertAccepted()->assertJsonPath('data.destination', 'version')->json('data.job.id');
        MediaEnhancement::findOrFail($id)->update(['status' => 'ready']);
        $this->file->update(['content_version' => 2]);
        $this->postJson($url.'/apply', ['job_id' => $id])->assertConflict();
        $this->getJson($url)->assertOk()->assertJsonPath('data.job', null);
        $floorplan = $this->newFile(['media_type' => 'floorplan']);
        $this->postJson($this->routeFor($floorplan))->assertForbidden();
        $infected = $this->newFile(['scan_status' => 'infected']);
        $this->postJson($this->routeFor($infected))->assertForbidden();
    }
}
