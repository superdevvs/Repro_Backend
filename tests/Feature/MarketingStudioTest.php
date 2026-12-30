<?php

namespace Tests\Feature;

use App\Models\ListingStudioSubscription;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\ListingStudio\ListingStudioCreditService;
use App\Services\ReproAi\LlmClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\MarketingStudioWriters;
use Tests\TestCase;

class MarketingStudioTest extends TestCase
{
    use MarketingStudioWriters, RefreshDatabase;

    private const API = '/api/marketing-studio/robbie/';

    private User $client;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Queue::fake();
        Http::preventStrayRequests();
        $this->client = User::factory()->create(['role' => 'client', 'account_status' => 'active']);
        Sanctum::actingAs($this->client);
        $this->id = (string) Str::uuid();
        config([
            'marketing-studio.model' => 'gpt-4o',
            'marketing-studio.confirmed_rate_version' => config('ai_usage.pricing_version'),
            'services.openai.api_key' => 'unused-test-key',
            'listing-studio.stripe_mode' => 'test',
        ]);
        $this->mock(LlmClient::class)->shouldNotReceive('chatCompletion');
    }

    private function subscription(int $amount = 1000): ListingStudioSubscription
    {
        $subscription = ListingStudioSubscription::create([
            'stripe_account_id' => config('listing-studio.stripe_account_id'), 'livemode' => false,
            'stripe_subscription_id' => 'sub_'.Str::random(12), 'stripe_customer_id' => 'cus_client',
            'client_id' => $this->client->id, 'plan_code' => 'starter', 'plan_name' => 'Starter', 'status' => 'active',
            'sync_status' => 'synced', 'currency' => 'usd', 'current_period_start' => now()->subDay(), 'current_period_end' => now()->addDays(30),
        ]);
        DB::table('listing_studio_credit_entries')->insert([
            'subscription_id' => $subscription->id, 'stripe_invoice_id' => 'in_initial',
            'source_type' => 'invoice', 'source_key' => 'in_initial', 'plan_code' => 'starter', 'amount_cents' => $amount,
            'currency' => 'usd', 'period_start' => $subscription->current_period_start, 'expires_at' => $subscription->current_period_end,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $subscription;
    }

    private function reply(int $input = 200, int $output = 50, int $cached = 0, string $format = 'reel'): array
    {
        $plan = ['title' => 'The quiet tour', 'summary' => 'A sound-led visit', 'accent' => '#284ACE'];
        if ($format === 'reel') {
            $plan['shots'] = array_fill(0, 3, ['assetIndex' => 0, 'title' => 'Step inside', 'caption' => 'Start at the entry',
                'duration' => 2.5, 'motion' => 'Slow dolly forward', 'transition' => 'cut', 'audio' => 'Footsteps']);
        } else {
            $plan['pages'] = array_fill(0, match ($format) {
                'book' => 6, 'presentation' => 5, default => 1,
            }, ['assetIndex' => 0, 'title' => 'An open door', 'caption' => 'Come in', 'body' => 'See it for yourself',
                'notes' => 'Introduce the listing', 'layout' => 'cover']);
        }

        return [
            'id' => 'chatcmpl-'.Str::random(), 'model' => 'gpt-4o-2024-08-06', 'service_tier' => 'default',
            'usage' => ['prompt_tokens' => $input, 'prompt_tokens_details' => ['cached_tokens' => $cached],
                'completion_tokens' => $output, 'total_tokens' => $input + $output],
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($plan)]]],
        ];
    }

    private function provider(array ...$replies): void
    {
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->times(count($replies))->withArgs(
            fn ($messages, $tools, $stream, $options) => ! $stream && ! $tools
                && $options['private_media'] && $options['usage_feature'] === 'studio_design'
                && $options['response_format']['json_schema']['strict'] && $messages[0]['role'] === 'system'
        )->andReturn(...$replies);
    }

    private function prompt(string $format = 'reel', int $version = 0): array
    {
        return ['project_id' => $this->id, 'version' => $version, 'format' => $format, 'request_id' => (string) Str::uuid(),
            'brief' => 'Make an inviting tour.', 'context' => ['assets' => ['Front door']]];
    }

    private function review(array $edits = [], int $version = 0): array
    {
        return ['project_id' => $this->id, 'version' => $version, 'edit_ids' => $edits];
    }

    private function proposal(string $format = 'reel', int $version = 0): string
    {
        return $this->postJson(self::API.'plan', $this->prompt($format, $version))->assertOk()->json('edit_id');
    }

    private function save(array $review, string $format = 'reel'): array
    {
        $quote = $this->postJson(self::API.'quote', $review)->assertOk()->json();

        return $review + ['quote_id' => $quote['quote_id'], 'idempotency_key' => (string) Str::uuid(), 'mode' => 'draft',
            'format' => $format, 'title' => 'The quiet tour', 'document' => ['headline' => '  Space  ', 'caption' => '', 'layers' => []]];
    }

    public function test_only_beat_tour_saves_nineteen_cuts_with_its_music_and_framing(): void
    {
        $shots = array_fill(0, 19, ['clip' => 7, 'sec' => 0.5, 'photo' => true,
            'focus' => ['x' => 0.4, 'y' => 0.6, 'w' => 0.3, 'h' => 0.2, 'label' => 'chair']]);
        $save = $this->save($this->review());
        $recipe = ['id' => 9001, 'shots' => $shots, 'beat' => ['kind' => 'neural', 'seed' => 714]];
        $save['document'] = ['recipe' => $recipe];
        $this->postJson(self::API.'save', $save)->assertOk();
        $this->getJson(self::API.'projects/'.$this->id)->assertOk()->assertJsonPath('document.recipe', $recipe);
        foreach ([[9001, 20], [1005, 13]] as [$id, $count]) {
            $next = $this->save($this->review([], 1));
            $next['document'] = ['recipe' => ['id' => $id, 'shots' => array_fill(0, $count, $shots[0])]];
            $this->postJson(self::API.'save', $next)->assertStatus(422);
        }
    }

    public function test_reel_revisions_restore_the_selected_film_and_leave_legacy_recipes_unchanged(): void
    {
        $uri = self::API.'projects/'.$this->id;
        $legacy = ['id' => 1005, 'shots' => [['clip' => 0, 'line' => 'The original route']]];
        $save = $this->save($this->review());
        $save['document'] = ['recipe' => $legacy];
        $this->postJson(self::API.'save', $save)->assertOk();
        $this->getJson($uri)->assertOk()->assertJsonPath('document.recipe', $legacy);

        $selected = $legacy + ['film' => hash('sha256', 'alternate tour')];
        $next = $this->save($this->review([], 1));
        $next['document'] = ['recipe' => $selected];
        $this->postJson(self::API.'save', $next)->assertOk();
        $this->getJson($uri)->assertOk()->assertJsonPath('document.recipe', $selected);
        $this->getJson($uri.'?version=1')->assertOk()->assertJsonPath('document.recipe', $legacy)
            ->assertJsonMissingPath('document.recipe.film');
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_simultaneous_retries_behind_a_busy_writer_share_one_receipt(): void
    {
        $this->subscription();
        $this->provider($this->reply());
        $this->raceSaves($this->save($this->review([$this->proposal()])));
    }

    public function test_a_plan_that_finishes_after_a_concurrent_save_never_returns_stale_layers(): void
    {
        $save = $this->save($this->review());
        $prompt = $this->prompt();
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->once()->andReturnUsing(function () use ($save) {
            $this->postJson(self::API.'save', $save)->assertOk();

            return $this->reply();
        });
        $this->postJson(self::API.'plan', $prompt)->assertStatus(409)->assertJsonPath('code', 'stale_design');
        $this->postJson(self::API.'plan', $prompt)->assertStatus(409)->assertJsonPath('code', 'stale_design');
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_recent_previews_follow_private_listing_access_and_clear_on_replacement(): void
    {
        Storage::fake('public');
        $shoot = Shoot::factory()->create([
            'client_id' => $this->client->id, 'status' => 'completed', 'workflow_status' => 'delivered',
            'address' => 'Maple Street', 'admin_verified_at' => now(), 'completed_at' => now(),
            'total_quote' => 0, 'payment_status' => 'paid',
        ]);
        $file = ShootFile::create([
            'shoot_id' => $shoot->id, 'filename' => 'front.png', 'stored_filename' => 'front.png',
            'path' => 'social/front.png', 'file_type' => 'image/png', 'mime_type' => 'image/png', 'file_size' => 67,
            'media_type' => 'photo', 'uploaded_by' => $this->client->id, 'workflow_stage' => ShootFile::STAGE_VERIFIED,
            'scan_status' => 'clean', 'is_hidden' => false,
        ]);
        Storage::disk('public')->put('social/front.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII='));
        $listing = $this->getJson('/api/social-studio/listings')->assertOk()->json('data.listings.0');
        $asset = $listing['assets'][0]['id'];
        $save = $this->save($this->review(), 'print');
        $save['document'] = ['art' => ['hero' => 'asset:'.$asset, 'second' => '', 'website' => 'https://example.org/visit']];
        $this->postJson(self::API.'save', $save)->assertOk();
        $list = self::API.'projects';
        $this->getJson($list)->assertJsonPath('projects.0.preview_asset_id', $asset)
            ->assertJsonPath('projects.0.preview_mime', 'image/png')->assertDontSee('social/front.png');
        $file->update(['is_hidden' => true]);
        $this->getJson($list)->assertOk()->assertJsonMissingPath('projects.0.preview_asset_id')->assertJsonMissingPath('projects.0.preview_mime');
        $replace = $this->save($this->review([], 1), 'print');
        $replace['document'] = ['art' => ['hero' => '/studio-assets/hero-after.webp']];
        $this->postJson(self::API.'save', $replace)->assertOk();
        $file->update(['is_hidden' => false]);
        $this->getJson($list)->assertJsonMissingPath('projects.0.preview_asset_id');
    }

    public function test_recent_previews_only_return_owned_uploaded_covers_and_video_ids(): void
    {
        $asset = (string) Str::uuid();
        $video = (string) Str::uuid();
        foreach ([$asset => 'image/jpeg', $video => 'video/mp4'] as $id => $mime) {
            DB::table('social_assets')->insert([
                'id' => $id, 'client_id' => $this->client->id, 'mime' => $mime, 'name' => 'Private media',
                'size' => 500, 'checksum' => hash('sha256', $id), 'created_at' => now(),
            ]);
        }
        $save = $this->save($this->review(), 'reel');
        $save['document'] = ['recipe' => ['shots' => [
            ['clip' => 1], ['source' => ['kind' => 'social', 'id' => $video, 'name' => 'Private media', 'duration' => 8.2]],
        ]]];
        $this->postJson(self::API.'save', $save)->assertOk();
        $this->id = (string) Str::uuid();
        $save = $this->save($this->review(), 'presentation');
        $save['document'] = ['edition' => 'book', 'assets' => [['id' => $asset]],
            'sections' => [['title' => 'Intro', 'photos' => [['assetId' => $asset, 'alt' => 'Private caption']]]]];
        $this->postJson(self::API.'save', $save)->assertOk();
        $this->getJson(self::API.'projects?format=reel')->assertJsonPath('projects.0.preview_asset_id', $video)
            ->assertJsonPath('projects.0.preview_mime', 'video/mp4')->assertDontSee('Private media');
        $this->getJson(self::API.'projects?format=presentation')->assertJsonPath('projects.0.preview_asset_id', $asset)
            ->assertJsonPath('projects.0.preview_mime', 'image/jpeg')->assertDontSee('Private caption');
        DB::table('social_assets')->where('id', $asset)->update(['client_id' => User::factory()->create()->id]);
        $this->getJson(self::API.'projects?format=presentation')->assertJsonMissingPath('projects.0.preview_asset_id');
        $this->getJson(self::API.'projects?format=reel')->assertJsonPath('projects.0.preview_asset_id', $video);
    }

    public function test_continuous_photo_tour_asks_for_six_editable_beats_in_a_single_take(): void
    {
        $reply = $this->reply();
        $content = json_decode($reply['choices'][0]['message']['content'], true);
        $content['shots'] = array_fill(0, 6, ['duration' => 5] + $content['shots'][0]);
        $reply['choices'][0]['message']['content'] = json_encode($content);
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->once()->withArgs(
            function ($messages, $tools, $stream, $options) {
                $schema = $options['response_format']['json_schema']['schema']['properties']['shots'];

                return str_contains($messages[0]['content'], 'one uninterrupted vertical')
                    && $schema['minItems'] === 6 && $schema['maxItems'] === 6
                    && $schema['items']['properties']['duration']['enum'] === [5]
                    && $schema['items']['properties']['transition']['enum'] === ['cut'];
            }
        )->andReturn($reply);
        $data = $this->prompt();
        $data['context'] = ['assets' => ['Exterior', 'Foyer', 'Kitchen', 'Deck'], 'seconds' => 30, 'continuousReel' => true];
        $result = $this->postJson(self::API.'plan', $data)->assertOk()->assertJsonCount(6, 'plan.shots')->json('plan.shots');
        $this->assertEquals(30, array_sum(array_column($result, 'duration')));
    }

    public function test_timing_fits_even_if_the_initial_rough_cut_is_shorter_than_five_seconds(): void
    {
        $reply = $this->reply();
        $reply['choices'][0]['message']['content'] = str_replace('"duration":2.5', '"duration":1.5', $reply['choices'][0]['message']['content']);
        $this->provider($reply);
        $data = $this->prompt();
        $data['context'] = ['assets' => ['Front door', 'Kitchen'], 'score' => 'pulse', 'seconds' => 9,
            'listing' => 'Maple Street', 'hook' => 'Step inside', 'closing' => 'Come see it', 'current' => ['Open house']];
        $result = $this->postJson(self::API.'plan', $data)->assertOk()->json('plan.shots');
        $this->assertEquals(9, array_sum(array_column($result, 'duration')));
    }

    public function test_no_stored_signed_links_or_embedded_credentials(): void
    {
        $save = $this->save($this->review(), 'print');
        $save['document'] = ['art' => ['hero' => 'https://media.example/path?expires=123&signature=private-data']];
        $this->postJson(self::API.'save', $save)->assertUnprocessable();
        $save['document'] = ['art' => ['hero' => 'https://media.example/path']];
        $this->postJson(self::API.'save', $save)->assertUnprocessable();
        $save['document'] = ['art' => ['hero' => ''], 'meta' => ['notes' => 'https://example.org/a?X-Amz-Signature=private']];
        $this->postJson(self::API.'save', $save)->assertUnprocessable();
        $this->assertDatabaseCount('marketing_project_versions', 0);
    }

    public function test_private_data_urls_are_rejected_before_contacting_the_planner(): void
    {
        $prompt = $this->prompt('print');
        $prompt['brief'] = 'data:image/jpeg;base64,abc';
        $this->postJson(self::API.'plan', $prompt)->assertUnprocessable();
    }

    public function test_proposals_require_a_confirmed_tier(): void
    {
        $response = $this->reply(format: 'print');
        unset($response['service_tier']);
        $this->provider($response);
        $this->postJson(self::API.'plan', $this->prompt('print'))->assertStatus(503);
        $this->assertDatabaseCount('marketing_project_versions', 0);
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_print_brief_uses_private_standard_tier_without_prompt_or_cost_leaks(): void
    {
        $reply = $this->reply(format: 'print');
        $client = new LlmClient;
        $provider = new MockHandler([new Response(200, ['x-request-id' => 'test-only'], json_encode($reply, JSON_THROW_ON_ERROR))]);
        (new \ReflectionProperty($client, 'client'))->setValue($client, new Client([
            'base_uri' => 'https://fixture.invalid/', 'handler' => HandlerStack::create($provider),
        ]));
        $this->instance(LlmClient::class, $client);
        $data = $this->prompt('print');
        $data['context'] = [
            'format' => 'Brochure', 'address' => 'Maple Street', 'details' => 'Two rooms',
            'price' => '$550,000', 'title' => 'Listing preview', 'description' => 'Near the park',
            'ink' => '#173432', 'assets' => ['Front door', 'Kitchen'],
        ];
        $this->postJson(self::API.'plan', $data)->assertOk()->assertJsonCount(1, 'plan.pages')
            ->assertDontSee($reply['id'])->assertDontSee('direct_nanos')->assertDontSee('meter');
        $wire = json_decode((string) $provider->getLastRequest()->getBody(), true, 64, JSON_THROW_ON_ERROR);
        $this->assertSame('default', $wire['service_tier']);
        $this->assertFalse($wire['store']);
        $this->assertSame($data['context'], json_decode($wire['messages'][1]['content'], true)['context']);
        $this->assertArrayNotHasKey('tools', $wire);
        $row = DB::table('ai_provider_usage')->where('feature', 'studio_design')->first();
        $this->assertSame('success', $row->status);
        $this->assertStringNotContainsString('Maple Street', json_encode($row, JSON_THROW_ON_ERROR));
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_duplicate_provider_receipt_cannot_fund_another_proposal_or_charge(): void
    {
        $this->subscription();
        $reply = $this->reply();
        $this->provider($reply, $reply);
        $accepted = $this->proposal();
        $this->postJson(self::API.'plan', $this->prompt())->assertStatus(503)->assertDontSee($reply['id']);
        $this->postJson(self::API.'save', $this->save($this->review([$accepted])))->assertOk()->assertJsonPath('amount_cents', 100);
        $this->assertSame(1, DB::table('marketing_design_edits')->whereNotNull('receipt_id')->count());
        $this->assertSame(1, DB::table('listing_studio_credit_entries')->where('source_type', 'usage')->count());
    }

    public function test_free_manual_saves_keep_original_text_versions_and_owner_only_access(): void
    {
        $first = $this->save($this->review(), 'print');
        $this->postJson(self::API.'save', $first)->assertOk()->assertJsonPath('amount_cents', 0)->assertJsonPath('version', 1);
        $next = $this->save($this->review([], 1), 'print');
        $next['document']['caption'] = 'New';
        $next['mode'] = 'save';
        $this->postJson(self::API.'save', $next)->assertOk()->assertJsonPath('version', 2);
        $this->getJson(self::API.'projects?format=print')->assertOk()->assertJsonCount(1, 'projects')->assertJsonMissingPath('projects.0.document');
        $this->getJson(self::API.'projects?format=book')->assertOk()->assertJsonCount(0, 'projects');
        $this->getJson(self::API.'projects/'.$this->id)->assertOk()->assertJsonPath('document.caption', 'New');
        $this->getJson(self::API.'projects/'.$this->id.'?version=1')->assertOk()->assertJsonPath('document.caption', '')
            ->assertJsonPath('document.headline', '  Space  ')->assertJsonPath('mode', 'draft');
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);

        Sanctum::actingAs(User::factory()->create(['role' => 'client', 'account_status' => 'active']));
        $this->getJson(self::API.'projects')->assertOk()->assertJsonCount(0, 'projects');
        $this->getJson(self::API.'projects/'.$this->id)->assertNotFound();
        $this->postJson(self::API.'quote', $this->review())->assertNotFound();
        $this->postJson(self::API.'save', $next)->assertNotFound();
        $this->postJson(self::API.'plan', $this->prompt('print'))->assertNotFound();
    }

    public function test_one_grouped_charge_paid_once_even_if_retried_or_saved_again(): void
    {
        $subscription = $this->subscription();
        $this->provider($this->reply(40000, 2000), $this->reply(6000, 1000), $this->reply(10000, 1000), $this->reply());
        $ids = [$this->proposal(), $this->proposal(), $this->proposal()];
        $discarded = $this->proposal();
        $review = $this->review($ids);
        $quote = $this->postJson(self::API.'quote', $review + ['amount_cents' => 1])->assertOk()
            ->assertJsonPath('amount_cents', 180)->assertJsonPath('remaining_cents', 820)->json();
        $this->assertEqualsCanonicalizing(['quote_id', 'amount_cents', 'remaining_cents', 'available_cents', 'can_save'], array_keys($quote));
        $this->assertDatabaseCount('listing_studio_credit_entries', 1);
        $save = $this->save($review);
        $receipt = $this->postJson(self::API.'save', $save)->assertOk()->assertJsonPath('amount_cents', 180)->json();
        $this->postJson(self::API.'save', $save)->assertOk()->assertExactJson($receipt);
        $this->postJson(self::API.'save', array_replace($save, ['title' => 'Reused key']))->assertStatus(409);
        $this->postJson(self::API.'save', array_replace($save, ['idempotency_key' => (string) Str::uuid()]))->assertStatus(409);
        $this->assertDatabaseHas('marketing_design_edits', ['id' => $discarded, 'receipt_id' => null]);
        $this->assertSame(3, DB::table('marketing_design_edits')->where('receipt_id', $receipt['receipt_id'])->count());
        $this->assertDatabaseHas('listing_studio_credit_entries', ['source_type' => 'usage', 'amount_cents' => -180]);
        $again = $this->save($this->review($ids, 1));
        $again['mode'] = 'save';
        $this->postJson(self::API.'save', $again)->assertOk()->assertJsonPath('amount_cents', 0)->assertJsonPath('version', 2);
        $this->assertSame(820, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);
        $this->assertDatabaseCount('listing_studio_orders', 0);
    }

    public function test_small_edit_uses_a_single_minimum_and_plan_retry_reuses_the_original_response(): void
    {
        $this->subscription();
        $this->provider($this->reply());
        $data = $this->prompt();
        $data['context']['seconds'] = 12;
        $plan = $this->postJson(self::API.'plan', $data)->assertOk()->assertJsonCount(3, 'plan.shots')->assertJsonCount(0, 'plan.pages')->json();
        $this->assertSame(['edit_id', 'plan'], array_keys($plan));
        $this->assertEquals(12, array_sum(array_column($plan['plan']['shots'], 'duration')));
        $this->postJson(self::API.'plan', $data)->assertExactJson($plan);
        $this->postJson(self::API.'plan', array_replace($data, ['brief' => 'Different']))->assertStatus(409);
        $this->assertDatabaseHas('marketing_design_edits', ['id' => $plan['edit_id'], 'direct_nanos' => 1000000]);
        $save = $this->save($this->review([$plan['edit_id']]));
        $save['mode'] = 'save';
        $this->postJson(self::API.'save', $save)->assertOk()->assertJsonPath('amount_cents', 100);
        $this->assertDatabaseCount('listing_studio_credit_entries', 2);
    }

    public function test_credit_and_quote_are_checked_again_on_confirmation(): void
    {
        $subscription = $this->subscription(99);
        $this->provider($this->reply());
        $edit = $this->proposal();
        $review = $this->review([$edit]);
        $this->postJson(self::API.'quote', $review)->assertOk()->assertJsonPath('can_save', false);
        $save = $this->save($review);
        $this->postJson(self::API.'save', $save)->assertStatus(409)->assertJsonPath('code', 'insufficient_credits');
        DB::table('listing_studio_credit_entries')->where('subscription_id', $subscription->id)->update(['amount_cents' => 100]);
        $this->postJson(self::API.'save', $save)->assertStatus(409)->assertJsonPath('code', 'quote_stale');
        $save = $this->save($review);
        $this->postJson(self::API.'save', array_replace($save, ['edit_ids' => []]))->assertStatus(409);
        $this->postJson(self::API.'quote', $this->review([$edit, $edit]))->assertUnprocessable();
        $this->postJson(self::API.'quote', array_replace($review, ['project_id' => (string) Str::uuid()]))->assertStatus(409);
        $this->travel(16)->minutes();
        $this->postJson(self::API.'save', $save)->assertStatus(409);
        $this->assertDatabaseCount('marketing_project_versions', 0);
        $this->assertDatabaseCount('listing_studio_credit_entries', 1);
        $this->postJson(self::API.'save', $this->save($review))->assertOk()->assertJsonPath('remaining_cents', 0);
    }

    public function test_invalid_or_unmetered_output_is_never_usable_or_charged(): void
    {
        $bad = $this->reply();
        unset($bad['usage']['prompt_tokens_details']);
        $invalid = $this->reply();
        $invalid['choices'][0]['message']['content'] = str_replace('"assetIndex":0', '"assetIndex":42', $invalid['choices'][0]['message']['content']);
        $this->provider($bad, $invalid);
        $this->postJson(self::API.'plan', $this->prompt())->assertStatus(503)->assertDontSee('usage');
        $this->postJson(self::API.'plan', $this->prompt())->assertStatus(503);
        config(['marketing-studio.confirmed_rate_version' => null]);
        $this->postJson(self::API.'plan', $this->prompt())->assertStatus(503)->assertJsonPath('code', 'planner_unavailable');
        $this->postJson(self::API.'quote', $this->review(DB::table('marketing_design_edits')->pluck('id')->all()))->assertStatus(409);
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_publication_plans_are_structured_and_the_cached_rate_is_used(): void
    {
        $this->provider($this->reply(40000, 1000, 2000, 'presentation'), $this->reply(format: 'book'), $this->reply(format: 'print'));
        foreach (['presentation' => 5, 'book' => 6, 'print' => 1] as $format => $pages) {
            $this->id = (string) Str::uuid();
            $this->postJson(self::API.'plan', $this->prompt($format))->assertOk()
                ->assertJsonCount($pages, 'plan.pages')->assertJsonPath('plan.pages.0.layout', 'cover')->assertJsonCount(0, 'plan.shots');
        }
        $this->assertDatabaseHas('marketing_design_edits', ['direct_nanos' => 107500000]);
    }

    public function test_social_design_and_receipt_commit_together_and_conflicts_roll_back(): void
    {
        $this->subscription();
        $changes = ['title' => 'Walkthrough', 'format' => 'carousel', 'assetIds' => [], 'listingId' => null, 'document' => ['scenes' => []]];
        $this->id = $this->postJson('/api/social-studio/designs', $changes)->assertCreated()->json('data.id');
        $this->provider($this->reply(format: 'social'), $this->reply(format: 'social'));
        $first = $this->save($this->review([$this->proposal('social')]), 'social');
        $changes['document']['scenes'] = [['headline' => 'An open door']];
        $first['document'] = ['socialVersion' => 1, 'changes' => $changes];
        $this->postJson(self::API.'save', $first)->assertOk()->assertJsonPath('social_version', 2);
        $this->postJson(self::API.'save', $first)->assertOk()->assertJsonPath('social_version', 2);
        $this->getJson('/api/social-studio/designs/'.$this->id)->assertOk()->assertJsonPath('data.document.scenes.0.headline', 'An open door');
        $stale = $this->save($this->review([$this->proposal('social', 1)], 1), 'social');
        $stale['document'] = $first['document'];
        $this->postJson(self::API.'save', $stale)->assertStatus(409)->assertJsonPath('code', 'stale_design');
        $this->assertDatabaseCount('social_design_versions', 2);
        $this->assertDatabaseCount('marketing_project_versions', 1);
        $this->assertDatabaseCount('listing_studio_credit_entries', 2);
    }

    public function test_rejects_unsafe_documents_and_ineligible_accounts(): void
    {
        $save = $this->save($this->review());
        $save['document'] = ['media' => 'blob:https://example.org/a'];
        $this->postJson(self::API.'save', $save)->assertUnprocessable();
        $this->postJson(self::API.'plan', array_replace($this->prompt(), ['context' => ['assets' => ['https://example.org/private']]]))->assertUnprocessable();
        $this->postJson(self::API.'plan', array_replace($this->prompt(), ['context' => ['access_token' => 'private']]))->assertUnprocessable();
        $this->postJson(self::API.'plan', $this->prompt('social'))->assertNotFound();
        $this->withHeader('X-Impersonate-User-Id', (string) $this->client->id)->getJson(self::API.'projects')->assertForbidden();
        $this->flushHeaders();
        Sanctum::actingAs(User::factory()->create(['role' => 'editor']));
        $this->postJson(self::API.'quote', $this->review())->assertForbidden();
    }

    public function test_marketing_staff_save_own_projects_without_access_to_client_projects_or_credit(): void
    {
        $this->subscription();
        $this->postJson(self::API.'save', $this->save($this->review()))->assertOk();
        $private = $this->id;
        foreach (['admin', 'superadmin', 'editing_manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson(self::API.'projects')->assertOk()->assertJsonCount(0, 'projects');
            $this->getJson(self::API.'projects/'.$private)->assertNotFound();
            $this->id = $private;
            $this->postJson(self::API.'quote', $this->review())->assertNotFound();
            $this->id = (string) Str::uuid();
            $this->postJson(self::API.'save', $this->save($this->review(), 'print'))->assertOk()
                ->assertJsonPath('amount_cents', 0)->assertJsonPath('remaining_cents', 0);
            $this->getJson(self::API.'projects/'.$this->id)->assertOk()->assertJsonPath('version', 1);
        }
        Sanctum::actingAs($this->client);
        $this->getJson(self::API.'projects/'.$this->id)->assertNotFound();
        $this->assertDatabaseCount('listing_studio_credit_entries', 1);
    }

    public function test_rewriting_one_book_page_preserves_context_and_the_remaining_document(): void
    {
        $this->subscription();
        $this->provider($this->reply(format: 'print'));
        $prompt = $this->prompt('book');
        $prompt['context'] += ['singlePage' => true, 'pageCount' => 1, 'outline' => ['Introduction']];
        $id = $this->postJson(self::API.'plan', $prompt)->assertOk()->assertJsonCount(1, 'plan.pages')->json('edit_id');
        $save = $this->save($this->review([$id]), 'book');
        $save['document'] = [
            'edition' => 'book', 'listing' => null, 'assets' => [], 'sections' => [
                ['title' => 'An open door', 'body' => '', 'notes' => '', 'photos' => []],
                ['title' => 'Next', 'body' => '  keep space  ', 'notes' => '', 'photos' => []],
            ],
        ];
        $this->postJson(self::API.'save', $save)->assertOk()->assertJsonPath('version', 1);
        $this->getJson(self::API.'projects/'.$this->id)->assertJsonPath('document', $save['document']);
    }

    public function test_private_references_must_be_owned_and_generated_takes_must_exist(): void
    {
        $mine = (string) Str::uuid();
        $other = (string) Str::uuid();
        foreach ([$mine => $this->client->id, $other => User::factory()->create()->id] as $asset => $owner) {
            DB::table('social_assets')->insert([
                'id' => $asset, 'client_id' => $owner, 'name' => 'Entry', 'mime' => 'video/mp4',
                'size' => 30, 'checksum' => hash('sha256', $asset), 'created_at' => now(),
            ]);
        }
        $save = $this->save($this->review());
        $save['document'] = ['recipe' => ['shots' => [
            ['clip' => 0], ['clip' => 1, 'source' => ['kind' => 'social', 'id' => $other]],
        ]]];
        $this->postJson(self::API.'save', $save)->assertNotFound();
        $source = &$save['document']['recipe']['shots'][1]['source'];
        $source = ['kind' => 'generated', 'workspace' => (string) Str::uuid(), 'id' => 'shot-1'];
        $this->postJson(self::API.'save', $save)->assertNotFound();
        $source = ['kind' => 'social', 'id' => $mine, 'duration' => 5, 'name' => 'Entry'];
        $this->postJson(self::API.'save', $save)->assertOk();
        $this->id = (string) Str::uuid();
        $print = $this->save($this->review(), 'print');
        $print['document'] = ['art' => ['hero' => 'asset:'.$other, 'second' => '/studio-assets/hero-after.webp', 'logo' => '']];
        $this->postJson(self::API.'save', $print)->assertNotFound();
        $print['document']['art']['hero'] = 'asset:'.$mine;
        $this->postJson(self::API.'save', $print)->assertOk();
        $this->id = (string) Str::uuid();
        $slides = $this->save($this->review(), 'presentation');
        $slides['document'] = ['assets' => [['id' => $other]], 'sections' => [['photos' => [['assetId' => $other]]]]];
        $this->postJson(self::API.'save', $slides)->assertNotFound();
        $this->assertDatabaseCount('marketing_project_versions', 2);
    }

    public function test_internal_billing_and_failed_response_details_are_never_returned(): void
    {
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->once()
            ->andThrow(new \RuntimeException('provider-secret-12345'));
        $this->postJson(self::API.'plan', $this->prompt())->assertStatus(503)
            ->assertDontSee('provider-secret-12345')->assertDontSee('direct_nanos')->assertDontSee('OpenAI');
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_book_view_can_use_a_presentation_project_with_private_video_references(): void
    {
        $save = $this->save($this->review(), 'presentation');
        $id = (string) Str::uuid();
        DB::table('social_assets')->insert([
            'id' => $id, 'client_id' => $this->client->id, 'mime' => 'video/mp4', 'name' => 'Walkthrough',
            'size' => 500, 'checksum' => hash('sha256', $id), 'created_at' => now(),
        ]);
        $save['document'] = ['edition' => 'book', 'assets' => [['id' => $id]],
            'sections' => [['title' => 'Introduction', 'photos' => [], 'clipId' => (string) Str::uuid()]]];
        $this->postJson(self::API.'save', $save)->assertNotFound();
        $save['document']['sections'][0]['clipId'] = $id;
        $this->postJson(self::API.'save', $save)->assertOk();
    }

    public function test_an_interrupted_commit_rolls_back_credit_and_social_revision_then_retries_once(): void
    {
        $this->subscription();
        $this->provider($this->reply(format: 'social'));
        $changes = ['title' => 'Walkthrough', 'format' => 'carousel', 'document' => ['scenes' => []]];
        $this->id = $this->postJson('/api/social-studio/designs', $changes)->assertCreated()->json('data.id');
        $id = $this->proposal('social');
        $save = $this->save($this->review([$id]), 'social');
        $save['document'] = ['socialVersion' => 1, 'changes' => $changes];
        DB::statement("CREATE TEMP TRIGGER interrupt_save BEFORE INSERT ON marketing_project_versions BEGIN SELECT RAISE(ABORT, 'Simulated interruption'); END");
        try {
            $this->postJson(self::API.'save', $save)->assertServerError();
        } finally {
            DB::statement('DROP TRIGGER interrupt_save');
        }
        $this->assertDatabaseCount('social_design_versions', 1);
        $this->assertDatabaseCount('marketing_project_versions', 0);
        $this->assertDatabaseHas('marketing_design_edits', ['id' => $id, 'receipt_id' => null]);
        $this->assertDatabaseCount('listing_studio_credit_entries', 1);
        $this->postJson(self::API.'save', $save)->assertOk()->assertJsonPath('social_version', 2);
        $this->assertDatabaseCount('listing_studio_credit_entries', 2);
    }
}
