<?php

namespace Tests\Feature;

use App\Jobs\FinalizeShootJob;
use App\Models\{Service, Shoot, ShootFile, ShootService, User};
use App\Services\ShootActivityLogger;
use App\Services\Shoots\{DeliveryPlanService, ShootClientReleaseAccessService, ShootMediaInteractionService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Mail, Notification, Queue, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class ShootMediaReleaseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $client;
    private User $editor;
    private Shoot $shoot;
    private ShootService $line;
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        Storage::fake('public');
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->client = User::factory()->create(['role' => 'client']);
        $this->editor = User::factory()->create(['role' => 'editor']);
        $this->shoot = Shoot::factory()->create(['status' => 'ready', 'workflow_status' => 'ready',
            'client_id' => $this->client->id, 'editor_id' => null, 'admin_verified_at' => null, 'completed_at' => null,
            'scheduled_at' => now()->subDay(), 'scheduled_date' => now()->subDay()->toDateString(),
            'created_at' => now()->subDays(2), 'timezone' => 'UTC', 'total_quote' => 250, 'payment_status' => 'unpaid',
            'require_full_payment_before_downloads' => true]);
        $this->line = $this->line($this->editor);
        $this->url = '/api/shoots/'.$this->shoot->id.'/media-release';
    }

    private function line(User $editor, string $kind = 'photo'): ShootService
    {
        $service = Service::factory()->create(['name' => 'Booked package', 'upload_intake_type' => $kind,
            'requires_editing' => true, 'included_components' => [['name' => 'Photos', 'upload_intake_type' => $kind, 'uses_hdr_brackets' => false]]]);
        return $this->shoot->serviceItems()->create(['service_id' => $service->id, 'price' => 250, 'quantity' => 1,
            'is_deliverable' => true, 'workflow_status' => 'ready', 'delivery_status' => 'ready',
            'editor_id' => $editor->id, 'scheduled_at' => now()->subDay()]);
    }

    private function file(array $attributes = []): ShootFile
    {
        $file = new ShootFile;
        $file->forceFill($attributes + ['shoot_id' => $this->shoot->id, 'shoot_service_id' => $this->line->id,
            'filename' => 'output.jpg', 'stored_filename' => 'output.jpg', 'path' => 'shoots/'.$this->shoot->id.'/output.jpg',
            'file_size' => 100, 'file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg',
            'media_type' => 'edited', 'workflow_stage' => 'completed', 'scan_status' => 'clean',
            'uploaded_by' => $this->editor->id])->save();
        return $file;
    }

    private function input(User $actor, array $ids, string $action = 'release'): array
    {
        $review = $this->actingAs($actor)->getJson($this->url)->assertOk()->json('data');
        return ['action' => $action, 'file_ids' => $ids, 'revision' => $review['revision'],
            'confirmed' => true, 'reason' => 'Reviewed client request', 'idempotency_key' => (string) Str::uuid()];
    }

    private function runWorker(): void
    {
        Queue::assertPushed(FinalizeShootJob::class);
        $job = Queue::pushed(FinalizeShootJob::class)->last();
        $job->handle(app(ShootActivityLogger::class));
    }

    public function test_editor_releases_two_of_ten_exact_versions_and_admin_finishes_only_remaining_work(): void
    {
        $files = collect(range(1, 10))->map(fn ($n) => $this->file(['filename' => "Photo $n.jpg", 'web_path' => "https://example.test/gallery/$n.jpg"]));
        $ids = $files->pluck('id')->all();
        $selected = array_slice($ids, 0, 2);
        $input = $this->input($this->editor, $selected);
        $this->getJson($this->url)->assertJsonPath('data.files.0.payment_locked', true);
        $this->postJson($this->url, $input)->assertAccepted();
        $this->runWorker();
        $this->getJson($this->url.'?operation='.$input['idempotency_key'])->assertJsonPath('data.status', 'released');
        $this->assertSame($selected, $this->shoot->files()->where('workflow_stage', 'verified')->orderBy('id')->pluck('id')->all());
        $this->assertSame($selected, app(DeliveryPlanService::class)->releasedFileIds($this->shoot));
        $access = app(ShootClientReleaseAccessService::class);
        $this->assertTrue($access->isApprovedFile($this->shoot, $files[0]->fresh()));
        $this->assertFalse($access->isApprovedFile($this->shoot, $files[2]->fresh()));
        $this->assertTrue($access->isFileReleaseLocked($this->shoot, $files[0]->fresh(), $this->client));
        $this->assertNull($this->line->fresh()->editing_completed_at);
        $this->assertNotSame('delivered', $this->line->fresh()->delivery_status);
        $this->assertSame('unpaid', $this->shoot->fresh()->payment_status);
        $this->postJson($this->url, $input)->assertOk()->assertJsonPath('data.status', 'released');
        $this->postJson($this->url, ['file_ids' => [$ids[3]]] + $input)->assertConflict();
        $this->assertDatabaseCount('shoot_delivery_receipts', 1);
        $gallery = $this->actingAs($this->client)->getJson('/api/shoots/'.$this->shoot->id.'/files?type=edited&include_hidden=1')
            ->assertOk()->json('data');
        $this->assertEqualsCanonicalizing($selected, array_column($gallery, 'id'));
        $this->getJson('/api/shoots/'.$this->shoot->id.'/files/'.$ids[2].'/preview')->assertForbidden();
        $archive = app(\App\Services\Shoots\ShootMediaArchiveService::class);
        $token = $archive->buildArchiveTypeToken('edited', verifiedOnly: true);
        $this->assertEqualsCanonicalizing($selected, $archive->getFilesForType($this->shoot->fresh(), $token)->pluck('id')->all());
        $tour = app(\App\Services\Shoots\ShootPublicAssetsService::class)->buildTypedPublicAssets($this->shoot->fresh(), 'branded', false);
        $this->assertEqualsCanonicalizing(['https://example.test/gallery/1.jpg', 'https://example.test/gallery/2.jpg'], $tour['photos']);
        $rest = $this->input($this->admin, array_slice($ids, 2));
        $this->postJson($this->url, $rest)->assertAccepted();
        $this->runWorker();
        $this->assertDatabaseCount('shoot_delivery_receipts', 2);
        $this->assertSame('delivered', $this->line->fresh()->delivery_status);
        $this->assertSame('delivered', $this->shoot->fresh()->workflow_status);
        $this->assertEqualsCanonicalizing($ids, app(DeliveryPlanService::class)->releasedFileIds($this->shoot));
    }

    public function test_editor_cannot_see_or_release_other_assignments_or_invoke_general_finalization(): void
    {
        $mine = $this->file();
        $other = User::factory()->create(['role' => 'editor']);
        $bundle = $this->line($other, 'photo_video');
        $bundle->forceFill(['video_editor_id' => $this->editor->id])->save();
        $private = $this->file(['shoot_service_id' => $bundle->id, 'filename' => 'private.jpg']);
        $video = $this->file(['shoot_service_id' => $bundle->id, 'file_type' => 'video/mp4', 'mime_type' => 'video/mp4',
            'filename' => 'final.mp4', 'media_type' => 'video']);
        $this->actingAs($this->client)->getJson($this->url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'editor']))->getJson($this->url)->assertForbidden();
        $input = $this->input($this->editor, [$mine->id, $private->id]);
        $this->getJson($this->url)->assertJsonCount(2, 'data.files')->assertJsonMissing(['filename' => 'private.jpg'])
            ->assertJsonFragment(['id' => $video->id]);
        $this->postJson($this->url, $input)->assertUnprocessable();
        $this->postJson('/api/shoots/'.$this->shoot->id.'/finalize', [])->assertForbidden();
        Queue::assertNotPushed(FinalizeShootJob::class);
    }

    public function test_safety_holds_and_raw_files_are_never_released(): void
    {
        foreach ([['scan_status' => 'quarantined'], ['media_type' => 'raw'], ['media_type' => 'reference'],
            ['is_hidden' => true], ['is_extra' => true]] as $attrs) {
            $file = $this->file($attrs);
            $input = $this->input($this->admin, [$file->id]);
            $this->postJson($this->url, $input)->assertUnprocessable();
        }
        Queue::assertNotPushed(FinalizeShootJob::class);
    }

    public function test_changed_version_and_reassignment_invalidate_reviews_before_and_after_queue(): void
    {
        $file = $this->file();
        $input = $this->input($this->editor, [$file->id]);
        $file->forceFill(['content_version' => 2])->save();
        $this->postJson($this->url, $input)->assertConflict();
        $input = $this->input($this->editor, [$file->id]);
        $this->postJson($this->url, $input)->assertAccepted();
        $file->forceFill(['content_version' => 3])->save();
        $this->runWorker();
        $this->assertDatabaseCount('shoot_delivery_receipts', 0);
        $this->getJson($this->url.'?operation='.$input['idempotency_key'])->assertJsonPath('data.status', 'failed');
        $input = $this->input($this->editor, [$file->id]);
        $this->postJson($this->url, $input)->assertAccepted();
        DB::table('shoot_service')->where('id', $this->line->id)->update(['editor_id' => null]);
        $this->runWorker();
        $this->assertDatabaseCount('shoot_delivery_receipts', 0);
        $this->assertSame('completed', $file->fresh()->workflow_stage);
    }

    public function test_restoring_a_staff_hold_keeps_client_choices_and_requires_separate_delivery(): void
    {
        $hidden = $this->file(['is_hidden' => true]);
        $pending = $this->file();
        $ids = [$hidden->id, $pending->id];
        app(ShootMediaInteractionService::class)->setClientHidden($this->shoot, $ids, true, $this->admin);
        $input = $this->input($this->editor, $ids, 'restore');
        $this->postJson($this->url, ['action' => 'release'] + $input)->assertUnprocessable();
        $this->postJson($this->url, $input)->assertOk()->assertJsonPath('data.status', 'restored');
        $this->assertTrue($hidden->fresh()->is_hidden);
        $this->assertFalse($hidden->fresh()->isClientHidden());
        $this->assertFalse($pending->fresh()->is_hidden);
        $this->getJson($this->url)->assertJsonPath('data.files.0.state', 'blocked')->assertJsonPath('data.files.1.state', 'ready');
        $this->actingAs($this->client)->getJson('/api/shoots/'.$this->shoot->id.'/files?type=edited&include_hidden=1')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('shoot_delivery_receipts', 0);
        $this->assertTrue($this->shoot->workflowLogs()->where('action', 'client_media_restored')->where('user_id', $this->editor->id)->exists());
    }

    public function test_ordered_studio_edits_do_not_appear_in_client_previews_until_the_exact_version_is_released(): void
    {
        $file = $this->file(['metadata' => ['ordered_studio_edit_id' => (string) Str::uuid()]]);
        $listing = '/api/shoots/'.$this->shoot->id.'/files?type=edited';
        $preview = '/api/shoots/'.$this->shoot->id.'/files/'.$file->id.'/preview';
        $this->actingAs($this->client)->getJson($listing)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($preview)->assertForbidden();
        $input = $this->input($this->admin, [$file->id]);
        $this->postJson($this->url, $input)->assertAccepted();
        $this->runWorker();
        $this->actingAs($this->client)->getJson($listing)->assertOk()->assertJsonCount(1, 'data');
        $file->fresh()->forceFill(['content_version' => 2])->save();
        $this->getJson($preview)->assertForbidden();
    }

    public function test_client_can_restore_an_approved_photo_they_hid_after_selective_delivery(): void
    {
        $file = $this->file();
        $this->file();
        $input = $this->input($this->editor, [$file->id]);
        $this->postJson($this->url, $input)->assertAccepted();
        $this->runWorker();
        $file->fresh()->forceFill(['is_hidden' => true])->save();
        $this->actingAs($this->client)->getJson('/api/shoots/'.$this->shoot->id.'/files?type=edited&include_hidden=1')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->assertTrue(app(\App\Services\Shoots\ShootAuthorizationSupport::class)
            ->canManageFileVisibility($this->shoot->fresh(), $file->fresh(), $this->client));
    }
}
