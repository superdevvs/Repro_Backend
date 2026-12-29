<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioVideo;
use App\Models\ListingStudioCreditReservation;
use App\Models\ListingStudioOrder;
use App\Models\ListingStudioOrderItem;
use App\Models\ListingStudioOutbox;
use App\Models\ListingStudioSubscription;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\ListingStudio\ListingStudioCreditService;
use App\Services\ListingStudio\ListingStudioOrderService;
use App\Services\ListingStudio\ListingStudioPaidFulfillment;
use App\Services\ListingStudio\StudioCheckoutService;
use App\Services\ListingStudio\StudioPaymentException;
use App\Services\ListingStudio\StudioStripeGateway;
use App\Services\Shoots\WalkthroughPhotoClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

/** Clients pay for Create video through Listing Studio credit or card; staff renders stay free. */
class StudioVideoBillingTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027, 1, 2));
        $this->setUpStudioVideos();
        config(['studio.client_access_enabled' => true, 'listing-studio.paid_enabled' => true, 'listing-studio.paid_services.video' => true,
            'listing-studio.video_pricing' => ['name' => 'Listing video', 'base_cents' => 1900, 'extra_version_cents' => 900, 'ai_clip_cents' => 300]]);
    }

    public function test_staff_videos_are_not_charged(): void
    {
        $user = $this->actor();
        $id = $this->workspace($user)->id;
        $this->getJson("/api/studio/workspaces/{$id}/video-price")->assertOk()->assertJsonPath('data.required', false);
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'staff'])->assertAccepted();
        $this->runJob($id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($id)->status);
        $this->assertDatabaseCount('listing_studio_orders', 0);
    }

    public function test_credit_is_reserved_then_captured_when_the_videos_are_delivered(): void
    {
        $client = $this->client();
        $subscription = $this->subscription($client, 6000);
        $id = $this->workspace($client)->id;

        // One version with one effect clip and one linked clip: $19 + 2 x $3.
        $this->getJson("/api/studio/workspaces/{$id}/video-price")->assertOk()
            ->assertJsonPath('data.required', true)->assertJsonPath('data.available', true)
            ->assertJsonPath('data.pricing.totalPriceCents', 2500)->assertJsonPath('data.pricing.aiClips', 2)
            ->assertJsonPath('data.credits.available', true)->assertJsonPath('data.credits.availableCents', 6000);

        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'a'])->assertUnprocessable();
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'a', 'billing' => ['funding' => 'credits', 'expectedCents' => 1900]])
            ->assertStatus(409)->assertJsonPath('code', 'quote_stale');
        $this->assertNotSame('generating', StudioWorkspace::findOrFail($id)->status);
        $this->assertDatabaseCount('listing_studio_orders', 0);

        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'a', 'billing' => ['funding' => 'credits', 'expectedCents' => 2500]])
            ->assertAccepted();
        $order = ListingStudioOrder::firstOrFail();
        $this->assertSame(['video', 'credits', 'reserved', 2500], [$order->kind, $order->funding_method, $order->funding_status, $order->total_cents]);
        $this->assertSame(3500, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);
        Queue::assertPushed(ProcessStudioVideo::class);

        $this->runJob($id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($id)->status);
        $this->assertSame('settled', $order->fresh()->funding_status);
        $this->assertSame('captured', ListingStudioCreditReservation::where('order_id', $order->id)->value('status'));
        $this->assertSame('completed', ListingStudioOrderItem::where('order_id', $order->id)->value('status'));
        $this->assertSame(3500, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);

        // Clips are reused: a re-render after a text edit costs only the base price.
        $this->getJson("/api/studio/workspaces/{$id}/video-price")->assertJsonPath('data.pricing.totalPriceCents', 1900)
            ->assertJsonPath('data.pricing.aiClips', 0)->assertJsonPath('data.pricing.reusedClips', 2);
    }

    public function test_a_failed_or_cancelled_video_releases_the_credit(): void
    {
        $client = $this->client();
        $subscription = $this->subscription($client, 6000);
        $id = $this->workspace($client)->id;
        $billing = ['funding' => 'credits', 'expectedCents' => 2500];
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'a', 'billing' => $billing])->assertAccepted();

        // An unconfirmed provider submission stops the job: nothing delivered, nothing charged.
        $workspace = StudioWorkspace::findOrFail($id);
        $operation = $workspace->operation;
        $fingerprint = array_key_first(app(\App\Services\StudioVideo\ClipPlanner::class)->plan($workspace));
        $operation['providerState']['submitting-clip-'.$fingerprint] = true;
        $workspace->update(['operation' => $operation]);
        $this->runJob($id);
        $this->assertSame('failed', StudioWorkspace::findOrFail($id)->status);
        $first = ListingStudioOrder::firstOrFail();
        $this->assertSame(['released', 'failed'], [$first->fresh()->funding_status, $first->item->status]);
        $this->assertSame(6000, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);

        // Retry charges again (one new order); cancelling releases that one too.
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'a', 'billing' => $billing])->assertAccepted();
        $this->assertDatabaseCount('listing_studio_orders', 2);
        $this->assertSame(3500, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);
        $this->postJson("/api/studio/workspaces/{$id}/cancel")->assertOk();
        $this->assertSame(6000, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);
        $this->assertSame(0, ListingStudioOrderItem::whereIn('status', ['processing', 'queued'])->count());
    }

    public function test_queue_rejection_releases_the_credit_and_late_callbacks_cannot_cancel_the_paid_retry(): void
    {
        $client = $this->client();
        $subscription = $this->subscription($client, 6000);
        $workspace = $this->workspace($client);
        $url = "/api/studio/workspaces/{$workspace->id}/generate";
        $request = ['version' => 1, 'requestId' => 'retry-me', 'billing' => ['funding' => 'credits', 'expectedCents' => 2500]];
        $jobs = [];
        Bus::shouldReceive('dispatch')->twice()->andReturnUsing(function (ProcessStudioVideo $job) use (&$jobs): void {
            $jobs[] = unserialize(serialize($job));
            if (count($jobs) === 1) {
                throw new \RuntimeException('Queue unavailable');
            }
        });

        $this->postJson($url, $request)->assertStatus(503)->assertJsonPath('data.status', 'failed');
        $this->assertSame('released', ListingStudioOrder::firstOrFail()->funding_status);
        $this->assertSame(6000, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);
        $this->postJson($url, $request)->assertAccepted();
        $this->assertSame($jobs[0]->operationId, $jobs[1]->operationId);
        app()->call([$jobs[0], 'handle']);
        $jobs[0]->failed(new \RuntimeException('Late failure'));
        $this->assertSame([], $this->submits);
        $this->assertSame('generating', $workspace->refresh()->status);
        $this->assertSame(3500, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);

        $this->runJob($workspace->id);
        $jobs[1]->failed(null);
        $this->assertSame('completed', $workspace->refresh()->status);
        $this->assertSame(1, ListingStudioOrder::where('funding_status', 'settled')->count());
        $this->assertDatabaseCount('listing_studio_orders', 2);
    }

    public function test_terminal_queue_error_requests_one_refund_only_after_card_funding_is_confirmed(): void
    {
        config(['listing-studio.paid_checkout_enabled' => true, 'listing-studio.stripe_enabled' => true]);
        $workspace = $this->workspace($this->client());
        $this->postJson("/api/studio/workspaces/{$workspace->id}/generate", [
            'version' => 1, 'requestId' => 'card-failure', 'billing' => ['funding' => 'card', 'expectedCents' => 2500],
        ])->assertAccepted();
        $order = ListingStudioOrder::firstOrFail();
        (new ProcessStudioVideo($workspace->id, $workspace->refresh()->operation['id'], 1))->failed(null);
        $this->assertSame('pending', $order->fresh()->funding_status);
        $this->assertTrue($workspace->refresh()->isBusy());
        DB::transaction(function () use ($order) {
            $order->update(['funding_status' => 'settled', 'paid_amount_cents' => 2500]);
            app(ListingStudioOrderService::class)->fundOrder($order->fresh());
        });
        app(ListingStudioPaidFulfillment::class)->dispatch(ListingStudioOutbox::where('type', 'process_item')->firstOrFail());
        $job = Queue::pushed(ProcessStudioVideo::class)->sole();
        $job->failed(new \RuntimeException('Worker exhausted'));
        $job->failed(null);
        $this->assertSame('failed', $workspace->refresh()->status);
        $this->assertSame('refund_pending', $order->fresh()->funding_status);
        $this->assertSame(1, ListingStudioOutbox::where('type', 'refund_order')->count());
        $this->assertSame([], $this->submits);
    }

    public function test_reps_approve_and_pay_for_their_own_video_without_spending_photo_or_client_credit(): void
    {
        config(['listing-studio.paid_checkout_enabled' => true, 'listing-studio.stripe_enabled' => true,
            'listing-studio.stripe_account_id' => 'acct_workspace', 'listing-studio.stripe_mode' => 'test']);
        $rep = User::factory()->create(['role' => 'salesRep', 'account_status' => 'active', 'metadata' => ['team_id' => 100]]);
        $other = User::factory()->create(['role' => 'client', 'metadata' => ['repId' => $rep->id]]);
        $subscription = $this->subscription($other, 6000);
        Sanctum::actingAs($rep);
        $id = $this->workspace($rep)->id;
        $path = "/api/studio/workspaces/{$id}";
        $this->getJson("$path/video-price")->assertOk()->assertJsonPath('data.required', true)
            ->assertJsonPath('data.credits.availableCents', 0)->assertJsonPath('data.pricing.totalPriceCents', 2500);
        $request = ['version' => 1, 'requestId' => 'rep'];
        $this->postJson("$path/generate", $request)->assertUnprocessable();
        $this->assertDatabaseCount('listing_studio_orders', 0);
        $this->postJson("$path/generate", $request + ['billing' => ['funding' => 'card', 'expectedCents' => 2500]])
            ->assertAccepted()->assertJsonPath('data.generation.phase', 'payment');
        $order = ListingStudioOrder::sole();
        $this->assertSame([$rep->id, $rep->id, 'pending'], [$order->client_id, $order->actor_id, $order->funding_status]);
        $this->mock(StudioStripeGateway::class, function ($mock) use ($id, $rep) {
            $mock->shouldReceive('account')->andReturn(['id' => 'acct_workspace']);
            $mock->shouldReceive('createCustomer')->once()->andReturnUsing(function ($details) use ($rep) {
                $this->assertSame($rep->email, $details['email']);
                return ['id' => 'cus_testingrep', 'livemode' => false];
            });
            $mock->shouldReceive('createCheckout')->once()->andReturnUsing(function ($p) use ($id) {
                $this->assertStringContainsString("workspace={$id}&checkout=returned", $p['success_url']);
                $this->assertSame(2500, $p['line_items'][0]['price_data']['unit_amount']);
                return ['id' => 'cs_test_rep', 'mode' => 'payment', 'livemode' => false, 'customer' => 'cus_testingrep',
                    'metadata' => $p['metadata'], 'client_reference_id' => $p['client_reference_id'], 'status' => 'open',
                    'payment_status' => 'unpaid', 'currency' => 'usd', 'amount_total' => 2500,
                    'line_items' => ['has_more' => false, 'data' => [['quantity' => 1, 'amount_total' => 2500]]],
                    'url' => 'https://checkout.stripe.com/c/pay/cs_test_rep', 'expires_at' => $p['expires_at']];
            });
        });
        $this->postJson("$path/video-checkout", [], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.status', 'open');
        Queue::assertNotPushed(ProcessStudioVideo::class);
        $this->assertSame(6000, app(ListingStudioCreditService::class)->summary($subscription)['available_cents']);
        $this->assertDatabaseCount('lightbox_ai_edits', 0);
        $order->item->update(['source_kind' => 'shoot_file']);
        $this->expectException(StudioPaymentException::class);
        $this->expectExceptionMessage('Use an active client account.');
        app(StudioCheckoutService::class)->order($rep, $order->id, (string) Str::uuid());
    }

    public function test_card_payment_waits_for_stripe_before_any_paid_work_starts(): void
    {
        config(['listing-studio.paid_checkout_enabled' => true, 'listing-studio.stripe_enabled' => true]);
        $client = $this->client();
        $id = $this->workspace($client)->id;
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'a', 'billing' => ['funding' => 'card', 'expectedCents' => 2500]])
            ->assertAccepted()->assertJsonPath('data.status', 'generating')->assertJsonPath('data.generation.phase', 'payment');
        Queue::assertNotPushed(ProcessStudioVideo::class);
        $order = ListingStudioOrder::firstOrFail();
        $this->assertSame(['card', 'pending', 'awaiting_funding'], [$order->funding_method, $order->funding_status, $order->item->status]);

        // A pre-existing unfunded order must respect the same beta when opened from order history.
        $this->travelTo(now()->setDate(2026, 12, 26), function () use ($order) {
            $this->postJson("/api/listing-studio/client/orders/{$order->id}/checkout", [],
                ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden()->assertJsonPath('code', 'studio_video_beta');
        });

        // The job itself refuses to run while payment is outstanding.
        $this->runJob($id);
        $this->assertSame([], $this->submits);

        // Stripe confirms: the Listing Studio outbox starts the job.
        DB::transaction(function () use ($order) {
            $order->update(['funding_status' => 'settled', 'paid_amount_cents' => 2500]);
            app(ListingStudioOrderService::class)->fundOrder($order->fresh());
        });
        app(ListingStudioPaidFulfillment::class)->dispatch(ListingStudioOutbox::where('type', 'process_item')->firstOrFail());
        Queue::assertPushed(ProcessStudioVideo::class);
        $this->assertArrayNotHasKey('awaitingPayment', StudioWorkspace::findOrFail($id)->operation);
        $this->runJob($id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($id)->status);
        $this->assertSame('completed', $order->item->fresh()->status);
    }

    public function test_effects_must_suit_the_photo_and_ai_motion_text_is_moderated(): void
    {
        $user = $this->actor();
        $workspace = $this->workspace($user);
        $id = $workspace->id;
        $this->mock(WalkthroughPhotoClassifier::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('cacheVersion')->andReturn('test');
            $mock->shouldReceive('classify')->twice()->andReturn([0 => ['scene' => 'kitchen', 'confidence' => 'high'],
                1 => ['scene' => 'front_exterior', 'confidence' => 'high'], 2 => ['scene' => 'living', 'confidence' => 'medium']]);
        });
        $timeline = $workspace->config['timeline'];
        $timeline['variants'][0]['clips'][0]['effect'] = ['preset' => 'for-sale-drop'];
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 1, 'config' => ['timeline' => $timeline]])->assertOk();
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 2, 'requestId' => 'a'])->assertUnprocessable()
            ->assertJsonFragment(['For Sale Drop needs an outside photo of the home, but clip 1 looks like a room inside. Choose another effect or photo.']);

        $this->postJson("/api/studio/workspaces/{$id}/video-scenes")->assertOk()
            ->assertJsonPath('data.scenes.m2.place', 'exterior')->assertJsonPath('data.scenes.m1.scene', 'kitchen');

        $timeline['variants'][0]['clips'][0]['effect'] = ['prompt' => 'Steam rises gently from a coffee cup on the counter'];
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 2, 'config' => ['timeline' => $timeline]])->assertOk();
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 3, 'requestId' => 'b'])->assertUnprocessable()
            ->assertJsonPath('errors.workspace.0', fn ($message) => str_contains($message, "can't be checked right now"));
        config(['services.openai.api_key' => 'test-key']);
        $this->flagMotion = true;
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 3, 'requestId' => 'b'])->assertUnprocessable()
            ->assertJsonPath('errors.workspace.0', fn ($message) => str_contains($message, "can't be used"));
        $this->assertSame([], $this->submits);
        $this->flagMotion = false;
        \Illuminate\Support\Facades\Cache::flush();
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 3, 'requestId' => 'b'])->assertAccepted();
    }

    private function client(): User
    {
        $client = User::factory()->create(['role' => 'client', 'account_status' => 'active', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($client);

        return $client;
    }

    private function subscription(User $client, int $amount): ListingStudioSubscription
    {
        $subscription = ListingStudioSubscription::create(['stripe_account_id' => config('listing-studio.stripe_account_id'), 'livemode' => true,
            'stripe_subscription_id' => 'sub_'.Str::random(12), 'stripe_customer_id' => 'cus_client', 'client_id' => $client->id,
            'plan_code' => 'starter', 'plan_name' => 'Starter', 'status' => 'active', 'sync_status' => 'synced', 'currency' => 'usd',
            'current_period_start' => now()->startOfMonth(), 'current_period_end' => now()->addMonth()->startOfMonth()]);
        DB::table('listing_studio_credit_entries')->insert(['subscription_id' => $subscription->id, 'stripe_invoice_id' => 'in_initial',
            'source_type' => 'invoice', 'source_key' => 'in_initial', 'plan_code' => 'starter', 'amount_cents' => $amount,
            'currency' => 'usd', 'period_start' => $subscription->current_period_start, 'expires_at' => $subscription->current_period_end,
            'created_at' => now(), 'updated_at' => now()]);

        return $subscription;
    }
}
