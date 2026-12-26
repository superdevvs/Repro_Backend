<?php

namespace Tests\Feature;

use App\Jobs\SendStudioVideoOffer;
use App\Models\Message;
use App\Models\StudioVideoInterest as Interest;
use App\Models\User;
use App\Services\Crm\Email\CrmSuppression;
use App\Services\MarketingStudio\VideoInterestOffer;
use App\Services\Messaging\ClientNotificationDeliveryWindow;
use App\Services\Messaging\MessagingService;
use App\Services\Messaging\OutboundDeliveryGuard;
use App\Services\Messaging\Providers\FakeEmailProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class StudioVideoInterestTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/marketing-studio/video-interest';

    private const SIGNUP = ['source' => 'reels', 'consent' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-26 12:00:00 UTC'));
        Queue::fake();
        Mail::fake();
        Http::preventStrayRequests();
        config(['app.url' => 'https://reprodashboard.com', 'studio_videos.launch_offer.email_enabled' => false]);
    }

    private function actor(string $role = 'client'): User
    {
        $actor = User::factory()->create(['role' => $role, 'email_status' => 'verified']);
        Sanctum::actingAs($actor);

        return $actor;
    }

    private function ready(): void
    {
        config([
            'studio_videos.launch_offer.email_enabled' => true,
            'studio_videos.launch_offer.bonus_grants_ready' => true,
            'studio_videos.launch_offer.annual_billing_ready' => true,
        ]);
    }

    public function test_consent_is_one_per_account_preserves_first_source_and_is_private(): void
    {
        $user = $this->actor('editor');
        $this->getJson(self::URL)->assertOk()->assertExactJson(['interested' => false]);
        $this->postJson(self::URL, self::SIGNUP)->assertCreated()
            ->assertExactJson(['interested' => true, 'created' => true, 'emailStatus' => 'pending']);
        $this->postJson(self::URL, ['source' => 'studio'] + self::SIGNUP)->assertOk()
            ->assertExactJson(['interested' => true, 'created' => false, 'emailStatus' => 'pending']);
        $this->getJson(self::URL)->assertOk()->assertExactJson(['interested' => true, 'emailStatus' => 'pending']);
        $record = Interest::sole();
        $this->assertSame($user->id, $record->user_id);
        $this->assertSame('reels', $record->source);
        $this->assertNotSame($user->email, $record->email_fingerprint);
        $this->actor('salesRep');
        $this->getJson(self::URL)->assertExactJson(['interested' => false]);
        $this->getJson(self::URL.'/insights')->assertForbidden();
        $this->postJson(self::URL, ['source' => 'holiday'] + self::SIGNUP)->assertCreated();
        Queue::assertNotPushed(SendStudioVideoOffer::class);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('listing_studio_subscriptions', 0);
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_rejects_nonconsent_address_overrides_and_excessive_attempts(): void
    {
        $this->postJson(self::URL, self::SIGNUP)->assertUnauthorized();
        $this->actor();
        $this->postJson(self::URL, ['source' => 'reels'])->assertUnprocessable();
        foreach ([['consent' => false], ['consent' => 1], ['consent' => 'true'],
            ['source' => 'other'], ['email' => 'different@example.org']] as $bad) {
            $this->postJson(self::URL, $bad + self::SIGNUP)->assertUnprocessable();
        }
        $this->postJson(self::URL, self::SIGNUP)->assertTooManyRequests();
        $this->assertDatabaseCount('studio_video_interests', 0);
    }

    public function test_own_account_required_for_signup_status_and_insights(): void
    {
        $user = $this->actor();
        $admin = $this->actor('superadmin');
        $headers = ['X-Impersonate-User-Id' => (string) $user->id];
        $this->postJson(self::URL, self::SIGNUP, $headers)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->getJson(self::URL, $headers)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->getJson(self::URL.'/insights', $headers)->assertForbidden();
        $this->assertDatabaseCount('studio_video_interests', 0);
    }

    public function test_staff_analytics_group_only_unique_consent_within_the_selected_window(): void
    {
        $first = $this->actor();
        $this->postJson(self::URL, self::SIGNUP)->assertCreated();
        $this->postJson(self::URL, self::SIGNUP)->assertOk();
        $this->getJson(self::URL.'/insights')->assertForbidden();
        $this->travel(8)->days();
        $this->getJson(self::URL)->assertJsonPath('interested', true);
        $this->postJson(self::URL, self::SIGNUP)->assertOk()->assertJsonPath('created', false);
        $this->actor();
        $this->postJson(self::URL, self::SIGNUP)->assertConflict()->assertJsonPath('code', 'video_interest_closed');
        foreach (['editing_manager', 'admin', 'superadmin'] as $staff) {
            $this->actor($staff);
            $this->getJson(self::URL.'/insights?days=7')->assertOk()->assertJsonPath('total', 0);
            $this->getJson(self::URL.'/insights')->assertOk()->assertDontSee($first->email)->assertExactJson([
                'days' => 30, 'total' => 1,
                'bySource' => ['reels' => 1, 'video_editor' => 0, 'studio' => 0, 'holiday' => 0],
                'byStatus' => ['pending' => 1, 'queued' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0],
            ]);
            $this->getJson(self::URL.'/insights?days=91')->assertUnprocessable();
        }
    }

    public function test_exact_launch_cutoff_and_independent_readiness_gates(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 04:59:59 UTC'));
        config(['studio_videos.launch_offer.email_enabled' => true]);
        $this->actor();
        $this->postJson(self::URL, self::SIGNUP)->assertCreated()->assertJsonPath('emailStatus', 'pending');
        $this->travel(1)->second();
        $this->actor();
        $this->postJson(self::URL, self::SIGNUP)->assertConflict();
        config(['studio_videos.launch_offer.bonus_grants_ready' => true]);
        $this->artisan('studio:queue-video-offers')->assertFailed();
        Queue::assertNotPushed(SendStudioVideoOffer::class);
        $this->ready();
        $this->artisan('studio:queue-video-offers')->assertSuccessful();
        $this->artisan('studio:queue-video-offers')->assertSuccessful();
        Queue::assertPushed(SendStudioVideoOffer::class, 1);
    }

    public function test_delivery_is_single_recipient_and_single_use_without_any_billing_actions(): void
    {
        $this->ready();
        $user = $this->actor();
        $this->postJson(self::URL, ['source' => 'video_editor'] + self::SIGNUP)->assertCreated()->assertJsonPath('emailStatus', 'queued');
        $this->postJson(self::URL, self::SIGNUP)->assertOk()->assertJsonPath('created', false);
        Queue::assertPushed(SendStudioVideoOffer::class, 1);
        $job = Queue::pushed(SendStudioVideoOffer::class)->sole();
        $this->mock(MessagingService::class)->shouldReceive('sendEmail')->once()->withArgs(function (array $payload) use ($user) {
            $this->assertSame($user->email, $payload['to']);
            $this->assertSame($user->id, $payload['related_account_id']);
            foreach (['Starter monthly', 'Pro monthly', 'Studio monthly', '+20%', '+30%', '+50%', '+100%',
                'month two', 'annual bonus replaces', '/marketing-studio/listing?tab=billing', 'Unsubscribe'] as $fragment) {
                $this->assertStringContainsString($fragment, $payload['body_html']);
            }
            $this->assertStringContainsString('Starter +20%, Pro +30%, Studio +50%', $payload['body_text']);
            $this->assertStringContainsString('100% instead', $payload['body_text']);

            return true;
        })->andReturn(new Message(['status' => 'SENT']));
        $job->handle(app(VideoInterestOffer::class));
        $job->handle(app(VideoInterestOffer::class));
        $this->getJson(self::URL)->assertExactJson(['interested' => true, 'emailStatus' => 'sent']);
        $this->assertDatabaseCount('listing_studio_subscriptions', 0);
        $this->assertDatabaseCount('listing_studio_credit_entries', 0);
    }

    public function test_account_changes_suppression_and_a_paused_switch_prevent_delivery(): void
    {
        $this->ready();
        $this->mock(MessagingService::class)->shouldNotReceive('sendEmail');
        foreach (['changed', 'bounced', 'suppressed', 'paused'] as $state) {
            $user = $this->actor();
            $this->postJson(self::URL, self::SIGNUP)->assertCreated();
            $row = Interest::whereUserId($user->id)->sole();
            match ($state) {
                'changed' => $user->update(['email' => 'different@example.org']),
                'bounced' => $user->update(['email_status' => 'bounced']),
                'suppressed' => app(CrmSuppression::class)->suppress($user->email, 'unsubscribe', 'test'),
                'paused' => config(['studio_videos.launch_offer.email_enabled' => false]),
            };
            app(VideoInterestOffer::class)->deliver($row->id);
            $this->assertSame($state === 'paused' ? 'pending' : 'skipped', $row->refresh()->email_status);
        }
    }

    public function test_deferred_delivery_changes_own_status_and_aggregate_without_another_send(): void
    {
        $this->ready();
        $user = $this->actor();
        $this->postJson(self::URL, self::SIGNUP)->assertCreated();
        $message = Message::withoutEvents(fn () => Message::create([
            'channel' => 'EMAIL', 'direction' => 'OUTBOUND', 'status' => 'SCHEDULED',
            'related_account_id' => $user->id, 'to_address' => $user->email,
        ]));
        $this->mock(MessagingService::class)->shouldReceive('sendEmail')->once()->andReturn($message);
        $job = Queue::pushed(SendStudioVideoOffer::class)->sole();
        $job->handle(app(VideoInterestOffer::class));
        $this->getJson(self::URL)->assertJsonPath('emailStatus', 'queued');
        $message->updateQuietly(['status' => 'SENT']);
        $this->getJson(self::URL)->assertJsonPath('emailStatus', 'sent');
        $job->handle(app(VideoInterestOffer::class));
        $this->actor('admin');
        $this->getJson(self::URL.'/insights')->assertJsonPath('byStatus.sent', 1)->assertJsonPath('byStatus.queued', 0);
    }

    public static function deferredOfferCases(): array
    {
        return [
            'still eligible' => ['eligible'],
            'delivery paused' => ['email_enabled'],
            'bonus grants paused' => ['bonus_grants_ready'],
            'annual billing paused' => ['annual_billing_ready'],
            'account locked' => ['locked'],
            'address changed' => ['changed'],
            'address bounced' => ['bounced'],
            'address unsubscribed' => ['suppressed'],
            'consent removed' => ['removed'],
            'different recipient on message' => ['other'],
            'additional recipient on message' => ['copy'],
        ];
    }

    #[DataProvider('deferredOfferCases')]
    public function test_stored_offer_rechecks_consent_and_delivery_gates_before_dispatch(string $state): void
    {
        $this->ready();
        OutboundDeliveryGuard::allowFakeProviderPipelineForTesting();
        FakeEmailProvider::reset();
        // Email normally goes immediately. Force a single deferral through the real message store.
        $this->partialMock(ClientNotificationDeliveryWindow::class)->shouldReceive('nextAllowedAt')
            ->andReturn(now()->addMinute()->toImmutable(), null);
        $user = $this->actor();
        $this->postJson(self::URL, self::SIGNUP)->assertCreated();
        $job = Queue::pushed(SendStudioVideoOffer::class)->sole();
        $job->handle(app(VideoInterestOffer::class));
        $interest = Interest::sole();
        $message = Message::findOrFail($interest->message_id);
        $this->assertSame('SCHEDULED', $message->status);
        $this->assertEmpty(FakeEmailProvider::sent());

        match ($state) {
            'eligible' => null,
            'locked' => $user->update(['locked_at' => now()]),
            'changed' => $user->update(['email' => 'different@example.org']),
            'bounced' => $user->update(['email_status' => 'bounced']),
            'suppressed' => app(CrmSuppression::class)->suppress($user->email, 'unsubscribe', 'test'),
            'removed' => $interest->delete(),
            'other' => $message->update(['to_address' => 'other@example.org']),
            'copy' => $message->update(['bcc_addresses_json' => ['other@example.org']]),
            default => config(['studio_videos.launch_offer.'.$state => false]),
        };

        $this->travel(2)->minutes();
        $mail = app(MessagingService::class);
        $mail->dispatchScheduledMessage($message);
        $mail->dispatchScheduledMessage($message);
        $job->handle(app(VideoInterestOffer::class));
        $eligible = $state === 'eligible';
        $this->assertSame($eligible ? 'SENT' : 'CANCELLED', $message->refresh()->status);
        $this->assertCount($eligible ? 1 : 0, FakeEmailProvider::sent());
        if ($state !== 'removed' && $state !== 'locked') {
            $this->getJson(self::URL)->assertJsonPath('emailStatus', $eligible ? 'sent' : 'skipped');
        }
        Http::assertNothingSent();
    }

    public function test_uncertain_submission_is_never_replayed_on_a_retry_or_backfill(): void
    {
        $this->ready();
        $this->actor();
        $this->postJson(self::URL, self::SIGNUP)->assertCreated();
        $this->mock(MessagingService::class)->shouldReceive('sendEmail')->once()->andThrow(new \RuntimeException('timeout'));
        $job = Queue::pushed(SendStudioVideoOffer::class)->sole();
        try {
            $job->handle(app(VideoInterestOffer::class));
            $this->fail('Expected the simulated provider timeout.');
        } catch (\RuntimeException $failure) {
            $job->failed($failure);
        }
        $job->handle(app(VideoInterestOffer::class));
        $this->postJson(self::URL, self::SIGNUP)->assertOk()->assertJsonPath('emailStatus', 'failed');
        $this->artisan('studio:queue-video-offers')->assertSuccessful();
        Queue::assertPushed(SendStudioVideoOffer::class, 1);
    }
}
