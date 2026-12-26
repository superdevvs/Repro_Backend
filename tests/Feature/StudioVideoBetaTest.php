<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioVideo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

class StudioVideoBetaTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStudioVideos();
        config(['studio.client_access_enabled' => true]);
        $this->travelTo(Carbon::parse('2027-01-01 04:59:59 UTC'));
    }

    public function test_regular_accounts_can_save_drafts_but_cannot_start_or_pay_for_video(): void
    {
        foreach (['client', 'admin', 'editor', 'salesRep'] as $role) {
            $actor = User::factory()->create(['role' => $role, 'metadata' => ['team_id' => 100]]);
            Sanctum::actingAs($actor);
            $record = $this->workspace($actor);
            $url = '/api/studio/workspaces/'.$record->id;
            $this->getJson($url)->assertOk();
            $this->patchJson($url, ['name' => 'Saved draft', 'version' => 1])->assertOk();
            $before = $record->refresh()->getAttributes();
            $this->postJson($url.'/generate', ['version' => 2, 'billing' => ['funding' => 'credits']])
                ->assertForbidden()->assertJsonPath('code', 'studio_video_beta')
                ->assertJsonPath('opensAt', '2027-01-01T00:00:00-05:00');
            $this->postJson($url.'/video-checkout', [], ['Idempotency-Key' => (string) Str::uuid()])
                ->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
            $this->assertSame($before, $record->refresh()->getAttributes());
        }
        $this->assertDatabaseCount('listing_studio_orders', 0);
        $this->assertDatabaseCount('listing_studio_credit_reservations', 0);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_both_testing_roles_can_render_and_the_exact_launch_instant_restores_normal_rules(): void
    {
        foreach (['superadmin', 'editing_manager', 'admin'] as $role) {
            $actor = User::factory()->create(['role' => $role, 'metadata' => ['team_id' => 100]]);
            Sanctum::actingAs($actor);
            $url = '/api/studio/workspaces/'.$this->workspace($actor)->id.'/generate';
            if ($role === 'admin') {
                $this->postJson($url, ['version' => 1])->assertForbidden();
                $this->travel(1)->second();
                config(['studio_videos.generation_enabled' => false]);
                $this->postJson($url, ['version' => 1])->assertUnprocessable();
                config(['studio_videos.generation_enabled' => true]);
            }
            $this->postJson($url, ['version' => 1])->assertAccepted();
        }
        Queue::assertPushed(ProcessStudioVideo::class, 3);
    }

    public function test_video_frame_requests_use_the_saved_preset_and_photo_work_is_unchanged(): void
    {
        $actor = $this->actor();
        $media = $this->workspace($actor)->media;
        foreach (['property-reel', 'walkthrough', 'social-teaser', 'listing-ready'] as $preset) {
            $id = $this->postJson('/api/studio/workspaces', [
                'name' => 'Draft', 'presetId' => $preset, 'media' => $media, 'config' => [],
            ])->assertCreated()->json('data.id');
            if ($preset === 'listing-ready') {
                $this->postJson("/api/studio/workspaces/{$id}/generate")->assertAccepted();

                continue;
            }
            foreach (['prepare', 'generate', 'revisions', 'scene-previews'] as $path) {
                $this->postJson("/api/studio/workspaces/{$id}/{$path}", ['presetId' => 'listing-ready'])
                    ->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
            }
            Queue::assertNothingPushed();
        }
    }

    public function test_legacy_submission_paths_reject_admin_secondary_roles_and_impersonation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'secondary_roles' => ['editing_manager']]);
        Sanctum::actingAs($admin);
        foreach (['reels/generate', 'listing-videos/generate', 'higgsfield/generate',
            'higgsfield/jobs/1/select-variants', 'higgsfield/jobs/1/regenerate-variants'] as $path) {
            $this->postJson('/api/'.$path)->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
        }
        $this->getJson('/api/reels/jobs')->assertOk();
        $manager = User::factory()->create(['role' => 'editing_manager']);
        $this->postJson('/api/reels/generate', [], ['X-Impersonate-User-Id' => (string) $manager->id])
            ->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
        Sanctum::actingAs($manager);
        $this->postJson('/api/reels/generate')->assertUnprocessable();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
