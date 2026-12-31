<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageChannel;
use App\Models\User;
use App\Services\Messaging\MessagingService;
use App\Services\Messaging\OutboundDeliveryGuard;
use App\Services\Messaging\Providers\LocalSmtpProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class LockedPhotographerEmailTest extends TestCase
{
    use RefreshDatabase;

    private const DRAFT = ['subject' => 'Happy holidays', 'body_text' => 'Hi {{recipient_first_name}},'];

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        OutboundDeliveryGuard::allowFakeProviderPipelineForTesting();
        MessageChannel::create([
            'type' => 'EMAIL', 'provider' => 'LOCAL_SMTP', 'display_name' => 'Test mail',
            'from_email' => 'team@example.test', 'is_default' => true, 'owner_scope' => 'GLOBAL',
        ]);
        $provider = Mockery::mock(LocalSmtpProvider::class);
        $provider->shouldReceive('send')->andReturnUsing(function (MessageChannel $channel, array $payload): string {
            $this->sent[] = $payload;

            return 'photographer-fixture-'.count($this->sent);
        });
        $this->app->instance(LocalSmtpProvider::class, $provider);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    }

    public function test_immediate_and_scheduled_mail_reject_locked_to_cc_and_bcc_before_delivery(): void
    {
        $locked = User::factory()->create([
            'role' => 'photographer', 'email' => 'Locked.Photo@example.test', 'account_status' => 'locked',
        ]);
        foreach (['compose', 'schedule'] as $action) {
            foreach (['to', 'cc', 'bcc'] as $field) {
                $address = strtoupper($locked->email);
                $recipients = $field === 'to' ? ['to' => $address] : ['to' => 'team@example.test', $field => [$address]];
                $response = $this->postJson('/api/messaging/email/'.$action, $recipients + self::DRAFT + [
                    'scheduled_at' => now()->addHour()->toIso8601String(),
                ])->assertUnprocessable();
                $this->assertStringContainsStringIgnoringCase('locked', $response->json('message'));
            }
        }
        $this->assertSame([], $this->sent);
        $this->assertDatabaseMissing('messages', ['status' => 'SCHEDULED']);
    }

    public function test_bulk_mail_reports_a_locked_secondary_photographer_and_keeps_other_recipients(): void
    {
        $locked = User::factory()->create([
            'role' => 'editor', 'secondary_roles' => ['photographer'], 'account_status' => 'locked',
            'email' => 'secondary@example.test',
        ]);
        $active = User::factory()->create(['role' => 'photographer', 'name' => 'Alex Rivera']);
        $client = User::factory()->create(['role' => 'client', 'account_status' => 'locked']);
        $draft = ['to' => [$active->email, strtoupper($locked->email), $client->email]] + self::DRAFT;

        $this->postJson('/api/messaging/email/compose', $draft)
            ->assertOk()->assertJsonPath('sent', 2)->assertJsonPath('failed', 1)
            ->assertJsonPath('failures.0.to', $locked->email);
        $this->assertSame([$active->email, $client->email], array_column($this->sent, 'to'));
        $this->assertSame('Hi Alex,', $this->sent[0]['text']);

        $this->postJson('/api/messaging/email/schedule', $draft + [
            'scheduled_at' => now()->addHour()->toIso8601String(),
        ])->assertOk()->assertJsonPath('scheduled', 2)->assertJsonPath('failed', 1)
            ->assertJsonPath('failures.0.to', $locked->email);
        $this->assertDatabaseMissing('messages', ['to_address' => $locked->email, 'status' => 'SCHEDULED']);
        $this->assertCount(2, $this->sent);
    }

    public function test_lock_after_scheduling_cancels_each_affected_message_at_dispatch(): void
    {
        $person = User::factory()->create(['role' => 'photographer']);
        foreach (['to', 'cc', 'bcc'] as $field) {
            $recipients = $field === 'to' ? ['to' => $person->email] : ['to' => 'other@example.test', $field => [$person->email]];
            $this->postJson('/api/messaging/email/schedule', $recipients + self::DRAFT + [
                'scheduled_at' => now()->addHour()->toIso8601String(),
            ])->assertOk()->assertJsonPath('status', 'SCHEDULED');
        }
        $person->update(['account_status' => 'locked', 'locked_at' => now()]);
        $this->travel(2)->hours();
        $messages = Message::query()->where('status', 'SCHEDULED')->get();
        $this->assertCount(3, $messages);
        foreach ($messages as $message) {
            app(MessagingService::class)->dispatchScheduledMessage($message);
            $this->assertSame('CANCELLED', $message->fresh()->status);
        }
        $this->assertSame([], $this->sent);
    }

    public function test_lock_excludes_recent_contact_and_directory_matches_and_prevents_a_retry(): void
    {
        $recent = User::factory()->create(['role' => 'photographer']);
        $contact = User::factory()->create(['role' => 'photographer', 'account_status' => 'locked']);
        Contact::create(['email' => strtoupper($contact->email), 'name' => 'Saved photographer', 'type' => 'other']);
        $active = User::factory()->create(['role' => 'photographer']);
        $this->postJson('/api/messaging/email/compose', ['to' => $recent->email] + self::DRAFT)->assertOk();
        $message = Message::query()->sole();
        $recent->update(['account_status' => 'locked']);

        $this->getJson('/api/messaging/email/recipients')->assertOk()
            ->assertJsonFragment(['email' => $active->email])
            ->assertJsonMissing(['email' => $recent->email])
            ->assertJsonMissing(['email' => $contact->email]);
        $this->postJson('/api/messaging/email/messages/'.$message->id.'/retry')->assertUnprocessable();
        $this->assertCount(1, $this->sent);
    }
}
