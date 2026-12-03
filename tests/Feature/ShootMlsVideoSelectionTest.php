<?php

namespace Tests\Feature;

use App\Models\{Service, Shoot, ShootFile, ShootService, User};
use App\Services\Shoots\ShootPublicAssetsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Notification, Queue, Storage};
use Illuminate\Support\Str;
use Tests\TestCase;

class ShootMlsVideoSelectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Notification::fake();
        Queue::fake();
        Storage::fake('local');
        config(['media.tiered_storage_enabled' => false, 'media.local_disk' => 'local']);
    }

    private function shoot(array $attributes = []): Shoot
    {
        return Shoot::factory()->create($attributes + [
            'status' => 'delivered', 'workflow_status' => 'delivered', 'payment_status' => 'paid',
        ]);
    }

    private function file(Shoot $shoot, User $staff, string $filename = 'Address.mp4', array $attributes = []): ShootFile
    {
        $path = 'shoots/'.$shoot->id.'/final/'.$filename;
        Storage::disk('local')->put($path, 'movie');

        return $shoot->files()->create($attributes + [
            'filename' => $filename, 'stored_filename' => $filename,
            'path' => $path, 'storage_path' => $path, 'file_size' => 5,
            'file_type' => 'video/mp4', 'mime_type' => 'video/mp4', 'media_type' => 'video',
            'workflow_stage' => 'completed', 'scan_status' => 'clean', 'uploaded_by' => $staff->id,
            'metadata' => ['labels' => ['Property address']],
        ]);
    }

    private function approve(ShootFile $file, int $version = 1): array
    {
        return ['mode' => 'file', 'file_id' => $file->id, 'content_version' => $version, 'confirmed' => true];
    }

    public function test_reviewed_legacy_video_replaces_only_the_mls_video_and_can_be_skipped_or_restored(): void
    {
        $staff = User::factory()->admin()->create();
        $shoot = $this->shoot([
            'external_booking_payload' => ['legacy_migration' => ['released_to_history' => true]],
            'tour_links' => [
                'video_mls' => 'https://example.test/previous.mp4',
                'video_generic' => 'https://example.test/generic.mp4',
            ],
        ]);
        $file = $this->file($shoot, $staff);
        $settings = "/api/shoots/{$shoot->id}/mls-video";
        $public = "/api/public/shoots/{$shoot->id}";
        $this->getJson($public.'/mls')->assertOk()->assertJsonPath('video_link', 'https://example.test/previous.mp4')
            ->assertJsonCount(0, 'videos');
        $status = $this->actingAs($staff)->getJson($settings)->assertOk()->assertJsonPath('selection.mode', 'automatic')
            ->assertJsonPath('candidates.0.id', $file->id)->assertJsonPath('has_mls_video', true);
        $preview = $status->json('candidates.0.preview_url');
        $this->get($preview)->assertOk();

        $this->patchJson($settings, $this->approve($file))->assertOk()->assertJsonPath('selection.file_id', $file->id);
        $mls = $this->getJson($public.'/mls')->assertOk()->assertJsonCount(0, 'videos')
            ->assertJsonMissingPath('video_file_urls')->assertJsonMissingPath('shoot.mls_video_selection');
        $this->assertStringContainsString('Address.mp4', $mls->json('video_link'));
        $this->assertSame($mls->json('video_link'), $mls->json('tour_links.video_mls'));
        $this->getJson($public.'/g-mls')->assertJsonPath('video_link', 'https://example.test/generic.mp4');
        $this->getJson($public.'/branded')->assertJsonCount(1, 'videos');
        $this->assertSame(['labels' => ['Property address']], $file->fresh()->metadata);
        $this->assertSame('https://example.test/previous.mp4', $shoot->fresh()->tour_links['video_mls']);

        $this->patchJson($settings, ['mode' => 'skip'])->assertOk()->assertJsonPath('has_mls_video', false);
        $this->getJson($public.'/mls')->assertJsonPath('video_link', null)->assertJsonMissingPath('tour_links.video_mls');
        $this->patchJson($settings, ['mode' => 'automatic'])->assertOk();
        $this->getJson($public.'/mls')->assertJsonPath('video_link', 'https://example.test/previous.mp4');
    }

    public function test_file_selection_requires_authorization_confirmation_ownership_and_a_current_safe_version(): void
    {
        $staff = User::factory()->admin()->create();
        $shoot = $this->shoot();
        $file = $this->file($shoot, $staff);
        $infected = $this->file($shoot, $staff, 'infected.mp4', ['scan_status' => 'infected']);
        $foreign = $this->file($this->shoot(), $staff);
        $settings = "/api/shoots/{$shoot->id}/mls-video";
        $public = "/api/public/shoots/{$shoot->id}/mls";
        $this->actingAs($shoot->client)->patchJson($settings, $this->approve($file))->assertForbidden();
        $this->actingAs($staff)->patchJson($settings, array_diff_key($this->approve($file), ['confirmed' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        $this->patchJson($settings, $this->approve($infected))->assertUnprocessable()->assertJsonValidationErrors('file_id');
        $this->patchJson($settings, $this->approve($foreign))->assertUnprocessable()->assertJsonValidationErrors('file_id');
        $preview = $this->getJson($settings)->assertOk()->assertJsonCount(1, 'candidates')->json('candidates.0.preview_url');

        $this->patchJson($settings, $this->approve($file))->assertOk();
        $file->update(['content_version' => 2]);
        $this->get($preview)->assertNotFound();
        $this->getJson($public)->assertJsonPath('video_link', null)->assertJsonMissingPath('tour_links.video_mls');
        $this->patchJson($settings, $this->approve($file))->assertUnprocessable()->assertJsonValidationErrors('content_version');
        $this->patchJson($settings, $this->approve($file, 2))->assertOk();

        $this->patchJson("/api/shoots/{$shoot->id}/tour-visibility", ['show_video_on_mls' => false])->assertOk();
        $this->getJson($settings)->assertJsonPath('show_on_mls', false)->assertJsonPath('has_mls_video', false);
        $this->getJson($public)->assertJsonPath('video_link', null)->assertJsonMissingPath('tour_links.video_mls');
    }

    public function test_unit_selection_does_not_publish_another_units_video(): void
    {
        $staff = User::factory()->admin()->create();
        $shoot = $this->shoot();
        $service = Service::factory()->create(['name' => 'Video', 'upload_intake_type' => 'video']);
        $files = [];
        foreach (['101', '102'] as $label) {
            $unit = $shoot->units()->create(['label' => $label, 'client_key' => Str::uuid()->toString(), 'kind' => 'unit']);
            $line = $this->videoLine($shoot, $service, [
                'shoot_unit_id' => $unit->id, 'workflow_status' => 'delivered', 'delivery_status' => 'delivered',
                'delivery_requirements' => [['kind' => 'legacy', 'key' => 'legacy', 'label' => 'Historical delivery']],
            ]);
            $files[$unit->id] = $this->file($shoot, $staff, $label.'.mp4', ['shoot_service_id' => $line->id]);
        }
        [$first, $second] = array_keys($files);
        $settings = "/api/shoots/{$shoot->id}/mls-video";
        $public = "/api/public/shoots/{$shoot->id}/mls";
        $this->actingAs($staff)->getJson($settings)->assertUnprocessable();
        $this->getJson($settings."?unitId={$first}")->assertOk()->assertJsonCount(1, 'candidates');
        $this->patchJson($settings."?unitId={$first}", $this->approve($files[$second]))->assertUnprocessable();
        $this->patchJson($settings."?unitId={$first}", $this->approve($files[$first]))->assertOk();
        $this->assertStringContainsString('101.mp4', $this->getJson($public."?unitId={$first}")->assertOk()->json('video_link'));
        $this->getJson($public."?unitId={$second}")->assertOk()->assertJsonPath('video_link', null);
    }

    public function test_finalise_can_see_the_chosen_video_before_public_delivery(): void
    {
        $staff = User::factory()->create(['role' => 'superadmin']);
        $shoot = $this->shoot(['status' => 'ready', 'workflow_status' => 'ready', 'scheduled_at' => now()->subDay()]);
        $service = Service::factory()->create(['name' => 'Video', 'upload_intake_type' => 'video']);
        $line = $this->videoLine($shoot, $service);
        $file = $this->file($shoot, $staff, 'ready.mp4', ['shoot_service_id' => $line->id]);
        $settings = "/api/shoots/{$shoot->id}/mls-video";
        $plan = "/api/shoots/{$shoot->id}/delivery-plan";

        $this->actingAs($staff)->getJson($plan)->assertOk()->assertJsonPath('data.mls_video.shoot.has_mls_video', false);
        $this->patchJson($settings, $this->approve($file))->assertOk()->assertJsonPath('has_mls_video', true);
        $this->getJson($plan)->assertOk()->assertJsonPath('data.mls_video.shoot.has_mls_video', true);
        $assets = app(ShootPublicAssetsService::class)->buildTypedPublicAssets($shoot->fresh(), 'mls', false);
        $this->assertNull($assets['video_link']);
        $this->assertArrayNotHasKey('video_mls', $assets['tour_links']);
    }

    private function videoLine(Shoot $shoot, Service $service, array $attributes = []): ShootService
    {
        return $shoot->serviceItems()->create($attributes + [
            'service_id' => $service->id, 'price' => 100, 'quantity' => 1,
            'workflow_status' => 'ready', 'delivery_status' => 'ready', 'scheduled_at' => now()->subDay(),
        ]);
    }
}
