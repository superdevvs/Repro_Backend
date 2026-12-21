<?php

namespace Tests\Feature;

use App\Models\ListingStudioSubscription;
use App\Models\User;
use App\Services\ListingStudio\ListingStudioCreditService;
use App\Services\ReproAi\LlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketingStudioTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_rejects_unsafe_documents_and_non_client_accounts(): void
    {
        $save = $this->save($this->review());
        $save['document'] = ['media' => 'blob:https://example.org/a'];
        $this->postJson(self::API.'save', $save)->assertUnprocessable();
        $this->postJson(self::API.'plan', array_replace($this->prompt(), ['context' => ['assets' => ['https://example.org/private']]]))->assertUnprocessable();
        $this->postJson(self::API.'plan', array_replace($this->prompt(), ['context' => ['access_token' => 'private']]))->assertUnprocessable();
        $this->postJson(self::API.'plan', $this->prompt('social'))->assertNotFound();
        $this->withHeader('X-Impersonate-User-Id', (string) $this->client->id)->getJson(self::API.'projects')->assertForbidden();
        $this->flushHeaders();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson(self::API.'quote', $this->review())->assertForbidden();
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
