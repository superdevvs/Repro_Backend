<?php

namespace Tests\Feature;

use App\Events\ShootGalleryChanged;
use App\Jobs\{FinalizeShootJob, ProcessMediaVersion};
use App\Models\{Service, Shoot, ShootFile, ShootFileVersion, User};
use App\Services\Media\MediaStorage;
use App\Services\Scanning\{ClamAvClient, ClamAvScanResult};
use App\Services\ShootActivityLogger;
use App\Services\Shoots\{DeliveryPlanService, MediaVersionPublisher, ShootActiveWorkLifecycle};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Event, Http, Mail, Notification, Queue, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class ComponentMediaVersionReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $editor;
    private Shoot $shoot;
    private ShootFile $file;
    private ShootFile $otherFile;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests(); Queue::fake(); Mail::fake(); Notification::fake();
        Storage::fake('local'); Storage::fake('public');
        config(['media.local_disk' => 'local', 'media.tiered_storage_enabled' => false, 'media.dual_write' => false,
            'media.r2_only' => false, 'media.read_from_r2' => false]);
        $this->manager = User::factory()->create(['role' => 'editing_manager']);
        $this->editor = User::factory()->create(['role' => 'editor']);
        $this->shoot = Shoot::factory()->create(['status' => 'ready', 'workflow_status' => 'ready',
            'admin_verified_at' => null, 'completed_at' => null, 'editor_id' => $this->editor->id,
            'scheduled_at' => now()->subDay(), 'scheduled_date' => now()->subDay()->toDateString(), 'timezone' => 'UTC']);
        $service = Service::factory()->create(['upload_intake_type' => 'photo', 'requires_editing' => true,
            'included_components' => [['name' => 'Photos', 'upload_intake_type' => 'photo', 'uses_hdr_brackets' => false]]]);
        $item = $this->shoot->serviceItems()->create(['service_id' => $service->id, 'price' => 100, 'quantity' => 1,
            'is_deliverable' => true, 'editor_id' => $this->editor->id, 'workflow_status' => 'ready', 'delivery_status' => 'ready',
            'scheduled_at' => now()->subDay()]);
        $old = UploadedFile::fake()->image('old.jpg', 32, 24);
        $path = "shoots/{$this->shoot->id}/completed/original.jpg";
        app(MediaStorage::class)->put($path, file_get_contents($old->getRealPath()));
        $this->file = ShootFile::create(['shoot_id' => $this->shoot->id, 'shoot_service_id' => $item->id,
            'filename' => 'Kitchen.jpg', 'stored_filename' => 'original.jpg', 'path' => $path, 'storage_path' => $path,
            'file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg', 'file_size' => $old->getSize(), 'media_type' => 'edited',
            'workflow_stage' => 'completed', 'uploaded_by' => $this->editor->id, 'scan_status' => 'clean', 'content_version' => 1]);
        $otherPath = "shoots/{$this->shoot->id}/completed/other.jpg";
        app(MediaStorage::class)->put($otherPath, file_get_contents($old->getRealPath()));
        $this->otherFile = $this->file->replicate();
        $this->otherFile->forceFill(['filename' => 'Other.jpg', 'stored_filename' => 'other.jpg', 'path' => $otherPath, 'storage_path' => $otherPath])->save();
        $intent = app(DeliveryPlanService::class)->validateSelection($this->shoot, $this->manager, []);
        (new FinalizeShootJob($this->shoot->id, $this->manager->id, null, null, false, $intent['idempotency_key'], $intent))
            ->handle(app(ShootActivityLogger::class));
        $this->file->refresh(); $this->shoot->refresh();
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file));
        $this->assertSame('delivered', $this->shoot->status);
        $this->mock(ClamAvClient::class, fn ($mock) => $mock->shouldReceive('scan')->andReturn(ClamAvScanResult::clean()));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['virtual-staging'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['green-grass'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['twilight'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['sky-replacement'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['extend-vertically'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['golden-hour'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['declutter'])]
    public function test_client_gallery_edit_and_undo_preserve_the_exact_delivered_photo_and_receipt_history(string $preset): void
    {
        Event::fake([ShootGalleryChanged::class]);
        $client = User::factory()->create();
        $this->shoot->update(['client_id' => $client->id, 'bypass_paywall' => true]);
        $disk = Storage::fake('studio_media_enhancements');
        $original = app(MediaStorage::class)->get($this->file->path);
        $upload = UploadedFile::fake()->image('staged.jpg', 24, 16);
        $replacement = file_get_contents($upload->getRealPath());
        $disk->put('sample-result.jpg', $replacement);
        $signature = app(\App\Services\Shoots\MediaEnhancementStack::class)->snapshot(collect([$this->file]))['signature'];
        $edit = \App\Models\LightboxAiEdit::create(['actor_id' => $client->id, 'quota_owner_id' => $client->id,
            'shoot_id' => $this->shoot->id, 'shoot_file_id' => $this->file->id, 'source_kind' => 'delivered', 'source_version' => 1,
            'source_signature' => $signature, 'source_ids' => [$this->file->id], 'tool' => $preset, 'options' => [],
            'lineage' => [$preset], 'recipe_version' => 'test', 'identity_key' => hash('sha256', 'qa'), 'quota_bucket' => 'free',
            'quota_state' => 'consumed', 'status' => 'ready', 'result_path' => 'sample-result.jpg', 'expires_at' => now()->addDays(30),
            'width' => 24, 'height' => 16]);
        $firstReceipt = DB::table('shoot_delivery_receipts')->first();
        $publisher = app(\App\Services\LightboxAi\EditPublisher::class);
        try {
            $publisher->publish($edit, $client, false, 1);
            $this->fail('The smaller output must be confirmed.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $publisher->publish($edit, $client, true, 1);
        $publisher->stage($edit->fresh(), 1, false);
        app()->call([new ProcessMediaVersion($edit->fresh()->version_id), 'handle']);
        $this->assertSame('published', $edit->fresh()->status, (string) $edit->fresh()->error);
        $publisher->sync(ShootFileVersion::findOrFail($edit->fresh()->version_id));
        Event::assertDispatchedTimes(ShootGalleryChanged::class, 1);
        Event::assertDispatched(ShootGalleryChanged::class, fn ($changed) =>
            $changed->broadcastOn()->name === 'private-shoot.'.$this->shoot->id
            && $changed->broadcastWith() === ['shootId' => $this->shoot->id]);
        $this->assertSame(2, $this->file->refresh()->content_version);
        $this->assertSame($replacement, app(MediaStorage::class)->get($this->file->path));
        $this->assertSame($preset === 'virtual-staging' ? 'Virtually staged' : 'AI edited', $this->file->ai_editing_metadata['disclosure']);
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file));
        $receipt = DB::table('shoot_delivery_receipts')->latest('id')->first();
        $this->assertSame($firstReceipt->id, data_get(json_decode($receipt->evidence, true), 'client_gallery_edit.previous_receipt_id'));
        $this->assertSame($client->id, $receipt->actor_id);
        $this->assertClientSurfaces($client, $replacement, $preset);
        $publisher->undo($edit->fresh(), $client, 2);
        $publisher->stage($edit->fresh(), 2, true);
        app()->call([new ProcessMediaVersion($edit->fresh()->undo_version_id), 'handle']);
        $this->assertNotNull($edit->fresh()->undone_at, (string) $edit->fresh()->error);
        Event::assertDispatchedTimes(ShootGalleryChanged::class, 2);
        $this->assertSame(3, $this->file->refresh()->content_version);
        $this->assertSame($original, app(MediaStorage::class)->get($this->file->path));
        $this->assertFalse((bool) $this->file->is_ai_edited);
        $this->assertNull($this->file->ai_editing_metadata);
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file));
        $this->assertEquals($firstReceipt, DB::table('shoot_delivery_receipts')->first());
        $this->assertDatabaseCount('lightbox_ai_edits', 1);
        $this->assertClientSurfaces($client, $original, null);
    }

    private function assertClientSurfaces(User $client, string $bytes, ?string $preset): void
    {
        $shoot = $this->shoot->fresh();
        $files = $this->actingAs($client)->getJson("/api/shoots/{$shoot->id}/files?type=edited")->assertOk()->json('data');
        $file = collect($files)->sole('id', $this->file->id);
        $this->assertSame($preset, $file['gallery_edit_preset']);
        $this->assertSame('edited', $file['media_type']);
        foreach (['branded', 'mls', 'generic_mls'] as $type) {
            $assets = app(\App\Services\Shoots\ShootPublicAssetsService::class)->buildTypedPublicAssets($shoot, $type, false);
            $labels = collect($assets['photo_renditions'])->pluck('disclosure')->filter();
            $expectedLabels = $preset ? [$preset === 'virtual-staging' ? 'Virtually staged' : 'AI edited'] : [];
            $this->assertSame($expectedLabels, $labels->values()->all(), $type);
        }
        $download = $this->actingAs($client)->get("/api/images/{$this->file->id}/download/original")->assertOk();
        $response = $download->baseResponse;
        $received = $response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? file_get_contents($response->getFile()->getPathname()) : $download->streamedContent();
        $this->assertSame(hash('sha256', $bytes), hash('sha256', $received));
        $archive = app(\App\Services\Shoots\ShootMediaArchiveService::class);
        $archive->generateArchive($shoot, 'edited|verified', 'original');
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($archive->getArchivePath($shoot, 'edited|verified', 'original'))));
        try {
            $contents = [];
            for ($i = 0; $i < $zip->numFiles; $i++) $contents[basename($zip->getNameIndex($i))] = hash('sha256', $zip->getFromIndex($i));
            $this->assertContains(hash('sha256', $bytes), $contents);
        } finally {
            $zip->close();
        }
    }

    private function returned(string $origin, ?User $actor = null): ShootFileVersion
    {
        $upload = UploadedFile::fake()->image('returned.png', 48, 32);
        $version = app(MediaVersionPublisher::class)->stage($this->file->fresh(), $upload->getRealPath(), 'returned.png',
            $this->file->fresh()->content_version, $actor ?? $this->editor, 'review:'.Str::uuid(), ['origin' => $origin]);
        app()->call([new ProcessMediaVersion($version->id), 'handle']);
        return $version->fresh();
    }

    public function test_automatic_intake_human_and_ai_returns_cannot_replace_a_delivered_component(): void
    {
        $path = $this->file->path;
        $bytes = app(MediaStorage::class)->get($path);
        $originalReceipt = DB::table('shoot_delivery_receipts')->first();
        foreach (['intake', 'human', 'ai'] as $origin) {
            // Even an admin who starts AI generation has not reviewed its result.
            $version = $this->returned($origin, $origin === 'ai' ? $this->manager : $this->editor);
            $this->assertSame('conflict', $version->status);
            $this->assertSame('delivery_review_required', $version->error_code);
            $this->assertSame(1, $this->file->fresh()->content_version);
            $this->assertSame($path, $this->file->fresh()->path);
            $this->assertSame($bytes, app(MediaStorage::class)->get($path));
            $this->assertTrue(app(MediaStorage::class)->exists($version->snapshot['path']));
        }
        $this->assertDatabaseCount('shoot_delivery_receipts', 1);
        $this->assertEquals($originalReceipt, DB::table('shoot_delivery_receipts')->first());
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file->fresh()));
        $this->assertSame('delivered', $this->shoot->fresh()->status);
    }

    public function test_actual_staff_resolve_records_exact_new_version_without_reopening_or_rewriting_history(): void
    {
        $deliveredAt = $this->shoot->admin_verified_at;
        $first = DB::table('shoot_delivery_receipts')->first();
        $oldPath = $this->file->path;
        $version = $this->returned('human');
        $url = "/api/shoots/{$this->shoot->id}/media-versions/{$version->id}/resolve";
        $this->actingAs($this->editor)->postJson($url, ['choice' => 'replace_latest', 'expected_latest_version' => 1])->assertForbidden();
        $this->assertSame(1, $this->file->fresh()->content_version);
        $this->actingAs($this->manager)->postJson($url, ['choice' => 'replace_latest', 'expected_latest_version' => 1])
            ->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.version', 2);
        $this->assertDatabaseCount('shoot_delivery_receipts', 2);
        $receipt = DB::table('shoot_delivery_receipts')->orderByDesc('id')->first();
        $this->assertSame($this->manager->id, (int) $receipt->actor_id);
        $this->assertContains(['id' => $this->file->id, 'version' => 2], json_decode($receipt->evidence, true)['files']);
        $this->assertEquals($first, DB::table('shoot_delivery_receipts')->where('id', $first->id)->first());
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file->fresh()));
        $this->assertSame('delivered', $this->shoot->fresh()->status);
        $this->assertEquals($deliveredAt, $this->shoot->fresh()->admin_verified_at);
        $this->assertTrue(app(MediaStorage::class)->exists($oldPath));
        $this->assertSame([], app(DeliveryPlanService::class)->plan($this->shoot->fresh(), $this->manager)['ready_component_ids']);
        app(MediaVersionPublisher::class)->publish($version->fresh());
        $this->assertDatabaseCount('shoot_delivery_receipts', 2);
    }

    public function test_saved_manual_staff_review_carries_only_its_approved_component_version(): void
    {
        $response = $this->actingAs($this->manager)->postJson("/api/shoots/{$this->shoot->id}/files/{$this->file->id}/versions", [
            'file' => UploadedFile::fake()->image('returned.png', 48, 32), 'request_id' => (string) Str::uuid(), 'expected_version' => 1,
        ])->assertAccepted();
        $version = ShootFileVersion::findOrFail($response->json('data.id'));
        app()->call([new ProcessMediaVersion($version->id), 'handle']);
        $version->refresh();
        $this->assertSame('published', $version->status);
        $this->assertSame(2, $this->file->fresh()->content_version);
        $this->assertDatabaseCount('shoot_delivery_receipts', 2);
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file->fresh()));
        $this->assertSame('delivered', $this->shoot->fresh()->status);
    }

    public function test_staff_upload_permission_is_rechecked_before_worker_publication(): void
    {
        $response = $this->actingAs($this->manager)->postJson("/api/shoots/{$this->shoot->id}/files/{$this->file->id}/versions", [
            'file' => UploadedFile::fake()->image('returned.png', 48, 32), 'request_id' => (string) Str::uuid(), 'expected_version' => 1,
        ])->assertAccepted();
        $this->manager->forceFill(['permission_overrides' => ['deny' => ['shoots-manage']]])->save();
        $version = ShootFileVersion::findOrFail($response->json('data.id'));
        app()->call([new ProcessMediaVersion($version->id), 'handle']);
        $this->assertSame('delivery_review_required', $version->fresh()->error_code);
        $this->assertSame(1, $this->file->fresh()->content_version);
        $this->assertDatabaseCount('shoot_delivery_receipts', 1);
    }

    public function test_staff_save_copy_preserves_existing_approval_and_approves_only_the_new_copy(): void
    {
        $oldPath = $this->file->path;
        $version = $this->returned('intake');
        $this->actingAs($this->manager)->postJson("/api/shoots/{$this->shoot->id}/media-versions/{$version->id}/resolve",
            ['choice' => 'save_copy', 'expected_latest_version' => 1])->assertOk()->assertJsonPath('data.status', 'published');
        $copy = ShootFile::findOrFail($version->fresh()->published_file_id);
        $this->assertNotSame($this->file->id, $copy->id);
        $this->assertSame($oldPath, $this->file->fresh()->path);
        $this->assertSame(1, $this->file->fresh()->content_version);
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file->fresh()));
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($copy));
        $this->assertSame('delivered', $this->shoot->fresh()->status);
        $this->assertDatabaseCount('shoot_delivery_receipts', 2);
    }

    public function test_review_rechecks_effective_permission_and_the_exact_latest_version(): void
    {
        $version = $this->returned('human');
        $url = "/api/shoots/{$this->shoot->id}/media-versions/{$version->id}/resolve";
        $this->manager->forceFill(['permission_overrides' => ['deny' => ['shoots-manage']]])->save();
        $this->actingAs($this->manager)->postJson($url, ['choice' => 'replace_latest', 'expected_latest_version' => 1])->assertForbidden();
        $this->assertSame(1, $this->file->fresh()->content_version);
        $this->manager->forceFill(['permission_overrides' => []])->save();
        $this->returned('manual', $this->manager);
        $this->actingAs($this->manager)->postJson($url, ['choice' => 'replace_latest', 'expected_latest_version' => 1])->assertConflict();
        $this->assertSame(2, $this->file->fresh()->content_version);
        $this->assertDatabaseCount('shoot_delivery_receipts', 2);
    }

    public function test_two_sequential_staff_replacements_preserve_the_other_approved_file_proof(): void
    {
        $this->assertSame('published', $this->returned('manual', $this->manager)->status);
        $firstFile = $this->file->fresh();
        $this->file = $this->otherFile->fresh();
        $this->assertSame('published', $this->returned('manual', $this->manager)->status);
        $this->assertSame(2, $firstFile->fresh()->content_version);
        $this->assertSame(2, $this->file->fresh()->content_version);
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($firstFile->fresh()));
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file->fresh()));
        $this->assertSame('delivered', $this->shoot->fresh()->status);
        $this->assertDatabaseCount('shoot_delivery_receipts', 3);
        $this->assertSame([], app(DeliveryPlanService::class)->plan($this->shoot->fresh(), $this->manager)['ready_component_ids']);
    }

    public function test_reviewing_a_delivered_photo_cannot_finish_another_pending_video_service(): void
    {
        $service = Service::factory()->videoIntake()->create();
        $video = $this->shoot->serviceItems()->create(['service_id' => $service->id, 'quantity' => 1, 'price' => 100,
            'is_deliverable' => true, 'workflow_status' => 'pending', 'delivery_status' => 'not_started', 'scheduled_at' => now()->subHour()]);
        app(ShootActiveWorkLifecycle::class)->begin($this->shoot->fresh());
        $this->assertSame('active', $this->shoot->fresh()->status);
        $this->assertSame('published', $this->returned('manual', $this->manager)->status);
        $this->assertSame('active', $this->shoot->fresh()->status);
        $this->assertNotSame('delivered', $video->fresh()->delivery_status);
        $this->assertSame(0, DB::table('shoot_delivery_receipts')->where('shoot_service_id', $video->id)->count());
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file->fresh()));
    }

    public function test_ineligible_staff_carry_rolls_back_new_current_bytes_and_archiving(): void
    {
        $oldPath = $this->file->path;
        $item = $this->file->serviceItem;
        $item->forceFill(['scheduled_at' => now()->addDay()])->save();
        $version = $this->returned('manual', $this->manager);
        $this->assertSame('delivery_review_required', $version->error_code);
        $this->assertSame(1, $this->file->fresh()->content_version);
        $this->assertSame($oldPath, $this->file->fresh()->path);
        $this->assertDatabaseMissing('shoot_file_versions', ['request_key' => 'baseline:'.$this->file->id.':1']);
        $this->assertDatabaseCount('shoot_delivery_receipts', 1);
        $this->assertTrue(app(DeliveryPlanService::class)->releasedFile($this->file->fresh()));
    }
}
