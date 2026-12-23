<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class MarketingStudioInsightsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/marketing-studio/insights';

    public function test_insights_require_an_active_primary_staff_role_and_real_session(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        foreach (['client', 'editor', 'salesRep', 'photographer'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'secondary_roles' => ['admin']]));
            $this->getJson(self::API)->assertForbidden();
        }
        Sanctum::actingAs(User::factory()->create(['role' => 'editing_manager', 'locked_at' => now()]));
        $this->getJson(self::API)->assertStatus(401);
        foreach (['admin', 'superadmin', 'editing_manager'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            Sanctum::actingAs($user);
            $this->getJson(self::API)->assertOk()->assertJsonPath('days', 30)->assertJsonPath('projects', 0)
                ->assertJsonPath('byFormat.reel', 0)->assertJsonPath('current.pendingRequests', 0)->assertJsonCount(0, 'recent');
            $this->getJson(self::API.'?days=91')->assertUnprocessable();
            $this->getJson(self::API, ['X-Impersonate-User-Id' => (string) $user->id])->assertForbidden();
        }
    }

    public function test_cross_account_totals_respect_periods_and_do_not_expose_documents_or_billing(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Queue::fake();
        $client = User::factory()->create(['role' => 'client']);
        $other = User::factory()->create(['role' => 'client']);
        $recent = ['created_at' => now()->subDay(), 'updated_at' => now()->subDay()];
        $older = ['created_at' => now()->subDays(21), 'updated_at' => now()->subDays(21)];
        foreach ([[$client, 'print', 2, $recent], [$other, 'book', 1, $recent],
            [$client, 'reel', 0, $recent], [$client, 'reel', 1, $older]] as [$owner, $format, $version, $timestamps]) {
            DB::table('marketing_projects')->insert(['id' => Str::uuid(), 'client_id' => $owner->id,
                'format' => $format, 'version' => $version, 'preview_asset_id' => 'private-source'] + $timestamps);
        }
        DB::table('listing_studio_requests')->insert(['submitted_by_id' => $other->id, 'type' => 'call',
            'contact' => json_encode(['email' => $other->email]), 'idempotency_key' => Str::uuid(),
            'request_hash' => 'private-hash'] + $older);
        DB::table('listing_studio_subscriptions')->insert(['client_id' => $client->id,
            'stripe_account_id' => config('listing-studio.stripe_account_id'),
            'livemode' => config('listing-studio.stripe_mode') === 'live', 'stripe_subscription_id' => 'private-sub',
            'stripe_customer_id' => 'private-customer', 'status' => 'active', 'sync_status' => 'synced'] + $older);
        $this->order($client, 'ai_edit', 'holiday', 'completed', $recent);
        $this->order($other, 'ai_edit', 'grass', 'needs_attention', $older);
        foreach (['ready', 'published', 'undone', 'failed'] as $status) {
            DB::table('lightbox_ai_edits')->insert([
                'actor_id' => $other->id, 'quota_owner_id' => $other->id, 'shoot_id' => 1, 'shoot_file_id' => 2,
                'source_kind' => 'delivered', 'source_version' => 1, 'source_signature' => 'private-signature',
                'source_ids' => '[2]', 'tool' => $status === 'undone' ? 'twilight' : 'holiday', 'options' => '{}',
                'lineage' => '[]', 'recipe_version' => 'lightbox-v2', 'identity_key' => 'private-key',
                'quota_bucket' => 'staff', 'quota_state' => $status === 'failed' ? 'released' : 'consumed',
                'status' => $status, 'published_at' => in_array($status, ['published', 'undone']) ? now() : null,
                'undone_at' => $status === 'undone' ? now() : null, 'preview_path' => 'private-photo',
            ] + $recent);
        }
        $revision = $this->order($client, 'human_revision', 'holiday', 'queued', $recent);
        DB::table('listing_studio_revision_tasks')->insert(['id' => Str::uuid(), 'order_item_id' => $revision] + $recent);
        DB::table('studio_video_renders')->insert(['id' => Str::uuid(), 'workspace_id' => Str::uuid(),
            'format' => 'portrait', 'branding' => 'branded', 'resolution' => '720p', 'status' => 'queued',
            'output_path' => 'private-media', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('studio_holiday_videos')->insert(['source_type' => 'edit', 'source_id' => '123',
            'source_fingerprint' => str_repeat('0', 64), 'status' => 'failed'] + $recent);
        $design = (string) Str::uuid();
        DB::table('social_designs')->insert(['id' => $design, 'client_id' => $other->id, 'version' => 1] + $recent);
        DB::table('social_design_versions')->insert(['design_id' => $design, 'version' => 1,
            'payload' => '{"title":"private-document"}', 'created_at' => now()->subDay()]);
        foreach (['published', 'unknown', 'manual_ready'] as $status) {
            DB::table('social_posts')->insert(['id' => Str::uuid(), 'client_id' => $other->id, 'design_id' => $design,
                'version' => 1, 'request_key' => Str::uuid(), 'request_hash' => 'private-hash', 'channel' => 'instagram',
                'mode' => 'direct', 'payload' => '{"caption":"private-caption"}', 'timezone' => 'UTC',
                'scheduled_at' => now(), 'approved_at' => now(), 'rights_confirmed_at' => now(), 'status' => $status] + $recent);
        }
        Sanctum::actingAs(User::factory()->create(['role' => 'editing_manager']));
        $response = $this->getJson(self::API.'?days=7')->assertOk()->assertJson([
            'days' => 7, 'projects' => 2, 'byFormat' => ['print' => 1, 'book' => 1, 'reel' => 0],
            'socialDesigns' => 1, 'socialPosts' => 3, 'publishedPosts' => 1, 'photoOrders' => 1,
            'completedOrders' => 1, 'holidayOrders' => 1, 'videoRenders' => 2, 'revisions' => 1, 'requests' => 0,
            'holidayVideos' => 1, 'holidayVideoFailures' => 1,
            'previews' => 3, 'holidayPreviews' => 2, 'publishedPreviews' => 1,
            'current' => ['pendingRequests' => 1, 'activeSubscriptions' => 1, 'openRevisions' => 1,
                'ordersNeedingAttention' => 1, 'postsNeedingAttention' => 1],
        ])->assertJsonCount(8, 'recent')->assertJsonPath('recent.0.kind', 'video')
            ->assertDontSee('private-')->assertDontSee($other->email)->assertDontSee($design);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->getJson(self::API.'?days=90')->assertOk()->assertJsonPath('projects', 3)->assertJsonPath('requests', 1)
            ->assertJsonPath('photoOrders', 2)->assertJsonPath('holidayOrders', 1)->assertJsonCount(8, 'recent');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function order(User $client, string $kind, string $service, string $status, array $timestamps): string
    {
        $base = ['client_id' => $client->id, 'kind' => $kind, 'service' => $service] + $timestamps;
        $source = ['source_kind' => 'upload', 'source_id' => Str::uuid(), 'source_snapshot' => '{}', 'options' => '{}'];
        $quote = (string) Str::uuid();
        $order = (string) Str::uuid();
        $item = (string) Str::uuid();
        DB::table('listing_studio_quotes')->insert($base + $source + ['id' => $quote, 'pricing_snapshot' => '{}',
            'catalog_version' => 'v1', 'request_hash' => 'private-hash', 'expires_at' => now()]);
        DB::table('listing_studio_orders')->insert($base + ['id' => $order, 'quote_id' => $quote,
            'funding_method' => 'credit', 'total_cents' => 1000, 'pricing_snapshot' => '{}',
            'idempotency_key' => Str::uuid(), 'request_hash' => 'private-hash']);
        DB::table('listing_studio_order_items')->insert($base + $source + ['id' => $item, 'order_id' => $order,
            'status' => $status, 'instructions' => 'private-instructions']);

        return $item;
    }
}
