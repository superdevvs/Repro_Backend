<?php

namespace Tests\Feature;

use App\Jobs\ProcessMediaEnhancement;
use App\Models\ListingStudioSubscription;
use App\Models\MediaEnhancement;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\AutoenhanceService;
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
        $this->file = $this->newFile();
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

    public function test_free_quota_is_per_user_and_kind_and_duplicate_submits_reserve_only_once(): void
    {
        Sanctum::actingAs($this->client);
        $url = $this->routeFor();
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining', 10)->assertJsonPath('data.destination', 'private');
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
            $this->postJson($this->routeFor($this->newFile()))->assertAccepted();
        }
        $this->postJson($url)->assertUnprocessable();
        $video = $this->newFile(['filename' => 'Tour.mp4', 'file_type' => 'video/mp4', 'media_type' => 'video']);
        $this->getJson($this->routeFor($video))->assertOk()->assertJsonPath('data.remaining', 1)->assertJsonPath('data.enabled', false);
        $this->postJson($this->routeFor($video))->assertConflict();
        $this->assertDatabaseMissing('media_enhancements', ['kind' => 'video']);
        Sanctum::actingAs($this->manager);
        $this->getJson($url)->assertOk()->assertJsonPath('data.remaining', 10);
    }

    public function test_results_follow_the_account_and_revoked_file_access_and_never_publish_a_client_copy(): void
    {
        Storage::fake('media_enhancements');
        Sanctum::actingAs($this->client);
        $url = $this->routeFor();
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
        $this->file->update(['is_client_hidden' => true]);
        $this->getJson($url.'/preview?job_id='.$id)->assertForbidden();
    }

    public function test_only_current_paid_live_pro_or_studio_is_unmetered(): void
    {
        $plan = ListingStudioSubscription::create(['client_id' => $this->client->id,
            'stripe_account_id' => 'acct_example', 'livemode' => false, 'stripe_customer_id' => 'cus_owner',
            'stripe_subscription_id' => 'sub_owner', 'stripe_price_id' => 'price_pro', 'plan_code' => 'pro', 'plan_name' => 'Pro',
            'status' => 'active', 'sync_status' => 'synced', 'last_paid_at' => now()->subDay(), 'latest_invoice_status' => 'paid',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addDays(29)]);
        Sanctum::actingAs($this->client);
        $this->getJson($this->routeFor())->assertOk()->assertJsonPath('data.pro', false);
        $plan->update(['livemode' => true]);
        $this->postJson($this->routeFor())->assertAccepted()->assertJsonPath('data.pro', true)->assertJsonPath('data.remaining', null);
        $plan->update(['plan_code' => 'studio']);
        $this->getJson($this->routeFor())->assertOk()->assertJsonPath('data.pro', true);
        $plan->update(['current_period_end' => now()->subMinute()]);
        $this->getJson($this->routeFor())->assertOk()->assertJsonPath('data.pro', false)->assertJsonPath('data.remaining', 10);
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
