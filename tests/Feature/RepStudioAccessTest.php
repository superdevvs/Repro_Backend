<?php

namespace Tests\Feature;

use App\Models\LightboxAiEdit;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\SocialStudio\SocialMedia;
use App\Services\Studio\WorkspaceMediaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class RepStudioAccessTest extends TestCase
{
    use RefreshDatabase;

    private const MEDIA = '/api/marketing-studio/media';
    private const SOCIAL = '/api/social-studio/listings';
    private const VIDEO = '/api/studio/workspaces';

    private User $rep;
    private User $client;
    private ShootFile $photo;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['studio.client_access_enabled' => true, 'studio_videos.enabled' => true, 'lightbox-ai.enabled' => true,
            'lightbox-ai.tools.extend-vertically.enabled' => true, 'services.fal.key' => 'fixture']);
        $this->rep = User::factory()->create(['role' => 'salesRep', 'account_status' => 'active']);
        $this->client = User::factory()->create(['role' => 'client', 'secondary_roles' => [],
            'metadata' => ['accountRepId' => (string) $this->rep->id]]);
        $this->photo = $this->delivery($this->client);
        Sanctum::actingAs($this->rep);
    }

    private function delivery(User $client, array $attributes = []): ShootFile
    {
        $shoot = Shoot::factory()->create($attributes + [
            'client_id' => $client->id, 'status' => 'completed', 'workflow_status' => 'delivered',
            'admin_verified_at' => now(), 'completed_at' => now(), 'total_quote' => 0, 'payment_status' => 'paid',
        ]);

        return ShootFile::create([
            'shoot_id' => $shoot->id, 'filename' => 'Room.jpg', 'stored_filename' => 'room.jpg',
            'path' => 'test/room.jpg', 'file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg', 'file_size' => 800,
            'media_type' => 'edited', 'workflow_stage' => 'verified', 'uploaded_by' => $client->id,
            'scan_status' => 'clean', 'content_version' => 1, 'width' => 1200, 'height' => 800, 'is_hidden' => false,
        ])->fresh();
    }

    public function test_floorplan_guidance_follows_assignments_without_turning_plans_into_photos(): void
    {
        $file = $this->delivery($this->client);
        $file->forceFill(['media_type' => 'floorplan'])->save();
        $uri = "/api/studio/videos/reel-floorplans/{$file->shoot_id}";
        $this->getJson($uri)->assertOk()->assertJsonPath('data.0.fileId', $file->id);
        $this->assertSame([], app(SocialMedia::class)->repPhotos($this->rep, [$file->shoot_id], [$file->id]));
        $this->client->forceFill(['metadata' => []])->save();
        $this->getJson($uri)->assertOk()->assertJsonCount(0, 'data');
    }

    private function edits(ShootFile $file): string
    {
        return "/api/shoots/{$file->shoot_id}/files/{$file->id}/ai-edits";
    }

    private function project(ShootFile ...$photos): array
    {
        return ['name' => 'Rep tour', 'presetId' => 'video-editor', 'media' => array_map(
            fn ($file) => ['id' => 'file:'.$file->id, 'fileId' => $file->id, 'shootId' => $file->shoot_id], $photos
        )];
    }

    public function test_active_primary_aliases_never_grant_staff_or_switch_account_access(): void
    {
        foreach (['salesRep', 'sales_rep', 'sales-rep', 'rep', 'representative'] as $role) {
            $actor = $this->rep->forceFill(compact('role'));
            Sanctum::actingAs($actor);
            $this->assertTrue(MarketingStudioAccess::rep($actor));
            $this->assertFalse(MarketingStudioAccess::staff($actor));
            $this->getJson(self::MEDIA)->assertOk()->assertJsonCount(1, 'listings');
            $this->getJson(self::VIDEO.'?view=summary')->assertOk();
        }
        $this->getJson('/api/marketing-studio/insights')->assertForbidden();
        $this->getJson('/api/marketing-studio/holiday')->assertForbidden();
        $this->getJson(self::MEDIA.'?client=Taylor')->assertUnprocessable();
        $this->getJson(self::MEDIA, ['X-Impersonate-User-Id' => (string) $this->client->id])->assertForbidden();
        Sanctum::actingAs($this->rep);
        $this->getJson(self::VIDEO, ['X-Impersonate-User-Id' => (string) $this->client->id])->assertForbidden();
        $this->assertFalse(MarketingStudioAccess::rep($this->rep->forceFill(['locked_at' => now()])));
        Sanctum::actingAs(User::factory()->create(['role' => 'photographer', 'secondary_roles' => ['salesRep']]));
        $this->getJson(self::SOCIAL)->assertForbidden();
        $this->getJson(self::VIDEO)->assertForbidden();
    }

    public function test_impersonation_cannot_use_client_video_credit_or_start_checkout(): void
    {
        Sanctum::actingAs($this->client);
        $id = $this->postJson(self::VIDEO, $this->project($this->photo))->assertCreated()->json('data.id');
        $headers = ['X-Impersonate-User-Id' => (string) $this->client->id, 'Idempotency-Key' => (string) Str::uuid()];
        Sanctum::actingAs($this->rep);
        $this->postJson(self::VIDEO."/$id/generate", ['version' => 1, 'requestId' => 'denied',
            'billing' => ['funding' => 'credits', 'expectedCents' => 2500]], $headers)->assertForbidden();
        Sanctum::actingAs($this->rep);
        $this->postJson(self::VIDEO."/$id/video-checkout", [], $headers)->assertForbidden();
        $this->assertDatabaseCount('listing_studio_orders', 0);
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_only_currently_assigned_and_owned_released_photos_are_returned(): void
    {
        $own = $this->delivery($this->rep);
        $stale = $this->delivery(User::factory()->create(['role' => 'client']), ['rep_id' => $this->rep->id]);
        $this->delivery($this->client, ['total_quote' => 100, 'payment_status' => 'unpaid']);
        $this->delivery($this->client)->forceFill(['is_hidden' => true])->save();
        $this->delivery($this->client)->forceFill(['workflow_stage' => 'completed'])->save();
        $this->delivery($this->client)->forceFill(['media_type' => 'floorplan'])->save();
        $this->delivery($this->client)->forceFill(['metadata' => ['reference_only' => true]])->save();

        $listings = $this->getJson(self::MEDIA)->assertOk()->assertJsonMissingPath('listings.0.client')->json('listings');
        $this->assertEqualsCanonicalizing([$this->photo->shoot_id, $own->shoot_id], array_column($listings, 'shootId'));
        $this->getJson(self::MEDIA.'?shoots[]='.$stale->shoot_id)->assertOk()->assertJsonCount(0, 'listings');
        $this->getJson($this->edits($stale))->assertForbidden();
        $this->postJson(self::VIDEO, $this->project($own, $stale))->assertForbidden();
        $this->getJson(self::VIDEO.'/sources/files/'.$stale->id.'/preview')->assertForbidden();
        $this->getJson(self::VIDEO.'/sources/shoots?page=1&per_page=20')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::VIDEO.'/sources/shoots/'.$this->photo->shoot_id.'/media?workflow=photo-enhancement')
            ->assertOk()->assertJsonPath('data.0.id', $this->photo->id);
    }

    public function test_clearing_or_reassigning_an_account_revokes_saved_media_even_for_its_creator(): void
    {
        $this->client->forceFill(['created_by_id' => $this->rep->id, 'metadata' => []])->save();
        $listing = $this->getJson(self::SOCIAL)->assertOk()->assertJsonCount(1, 'data.listings')->json('data.listings.0');
        $ref = $listing['assets'][0]['id'];
        $media = app(SocialMedia::class);
        $media->designSources($this->rep, [$ref]);
        foreach ([['repId' => null], ['accountRep' => 'Old rep'], ['account_rep_id' => $this->client->id]] as $metadata) {
            $this->client->forceFill(compact('metadata'))->save();
            $this->getJson(self::SOCIAL.'/'.$listing['id'])->assertNotFound();
            $this->assertSame([], $media->previewTypes($this->rep, [$ref]));
        }
        $this->client->forceFill(['metadata' => ['rep_id' => $this->rep->id]])->save();
        $this->getJson(self::SOCIAL.'/'.$listing['id'])->assertOk();
        $this->client->forceFill(['locked_at' => now()])->save();
        $this->getJson(self::SOCIAL.'/'.$listing['id'])->assertNotFound();
    }

    public function test_reel_print_and_social_designs_belong_to_the_rep_and_recheck_saved_sources(): void
    {
        $api = '/api/marketing-studio/robbie';
        $social = '/api/social-studio/designs';
        $listing = $this->getJson(self::SOCIAL)->assertOk()->json('data.listings.0');
        $asset = $listing['assets'][0]['id'];
        $id = $this->postJson($social, ['title' => 'My design', 'format' => 'image', 'listingId' => $listing['id'],
            'assetIds' => [$asset], 'document' => ['scenes' => [['media' => ['id' => $asset]]]]])
            ->assertCreated()->json('data.id');
        $this->getJson($social)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->assertDatabaseHas('social_designs', ['id' => $id, 'client_id' => $this->rep->id]);
        $urls = ["$social/$id"];
        foreach ([
            'print' => ['art' => ['hero' => 'asset:'.$asset]],
            'reel' => ['listing' => $listing['id'], 'recipe' => ['shots' => [['source' => ['kind' => 'social', 'id' => $asset]]]]],
        ] as $format => $document) {
            $project = (string) Str::uuid();
            $review = ['project_id' => $project, 'version' => 0, 'edit_ids' => []];
            $quote = $this->postJson("$api/quote", $review)->assertOk()->assertJsonPath('amount_cents', 0)->json('quote_id');
            $this->postJson("$api/save", $review + ['mode' => 'draft', 'format' => $format, 'title' => 'Tour',
                'quote_id' => $quote, 'idempotency_key' => (string) Str::uuid(), 'document' => $document])->assertOk();
            $this->assertDatabaseHas('marketing_projects', ['id' => $project, 'client_id' => $this->rep->id]);
            $urls[] = "$api/projects/$project";
        }
        foreach ($urls as $url) {
            $this->getJson($url)->assertOk();
        }
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
        Sanctum::actingAs($this->client);
        foreach ($urls as $url) {
            $this->getJson($url)->assertNotFound();
        }
        Sanctum::actingAs($this->rep);
        $this->client->forceFill(['metadata' => ['accountRepId' => null]])->save();
        foreach ($urls as $url) {
            $this->getJson($url)->assertNotFound();
        }
        $this->getJson($social)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$api/projects")->assertOk()->assertJsonMissingPath('projects.0.preview_asset_id');
    }

    public function test_lightbox_edit_is_private_deducts_from_rep_and_rechecks_source(): void
    {
        $url = $this->edits($this->photo);
        $this->getJson($url)->assertOk()->assertJsonPath('data.source.kind', 'delivered');
        $id = $this->postJson($url, ['tool' => 'extend-vertically', 'settings' => ['ratio' => '9:16'],
            'variation' => true, 'source_version' => 1, 'idempotency_key' => (string) Str::uuid()])
            ->assertAccepted()->json('data.id');
        $edit = LightboxAiEdit::findOrFail($id);
        $this->assertEquals($this->rep->id, $edit->quota_owner_id);
        $this->assertSame('reserved', $edit->quota_state);
        $this->postJson("$url/$id/publish", ['expected_version' => 1])->assertForbidden();
        $this->postJson("$url/$id/undo", ['expected_version' => 1])->assertForbidden();
        $this->client->forceFill(['metadata' => ['accountRepId' => null]])->save();
        $this->getJson("$url/$id")->assertForbidden();
        $this->getJson($url)->assertForbidden();
    }

    public function test_rep_video_drafts_reject_legacy_image_ops_and_reauthorize_at_worker_time(): void
    {
        $own = $this->delivery($this->rep);
        $project = $this->project($own, $this->photo);
        $this->getJson('/api/studio/videos/catalog')->assertOk();
        $this->getJson(self::VIDEO.'/capabilities')->assertOk();
        $this->postJson(self::VIDEO, ['presetId' => 'listing-ready'] + $project)->assertForbidden();
        $id = $this->postJson(self::VIDEO, $project)->assertCreated()->assertJsonPath('data.presetId', 'video-editor')->json('data.id');
        $url = self::VIDEO.'/'.$id;
        $this->getJson(self::VIDEO.'?view=summary')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson($url)->assertOk();
        $this->patchJson($url, ['presetId' => 'listing-ready'])->assertForbidden();
        $this->postJson($url.'/upscale')->assertForbidden();
        $this->postJson($url.'/edits')->assertForbidden();
        $this->postJson(self::VIDEO.'/sources/hdr')->assertForbidden();
        $workspace = StudioWorkspace::findOrFail($id);
        $this->assertEquals($this->rep->id, $workspace->created_by);
        app(WorkspaceMediaService::class)->authorizeWorkspace($workspace);
        Sanctum::actingAs($this->client);
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($this->rep);
        $this->client->forceFill(['metadata' => ['accountRepId' => null]])->save();
        $this->getJson(self::VIDEO.'?view=summary')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url)->assertForbidden();
        $this->expectException(AuthorizationException::class);
        app(WorkspaceMediaService::class)->authorizeWorkspace($workspace);
    }
}
