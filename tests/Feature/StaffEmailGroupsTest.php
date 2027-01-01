<?php

namespace Tests\Feature;

use App\Models\Crm\EmailSuppression;
use App\Models\Message;
use App\Models\MessageChannel;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Messaging\MessagingService;
use App\Services\Messaging\OutboundDeliveryGuard;
use App\Services\Messaging\Providers\LocalSmtpProvider;
use App\Services\Messaging\StaffEmailGroups;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class StaffEmailGroupsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/messaging/email/account-groups';

    private const SCHEDULE = self::BASE.'/schedule';

    private User $sender;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        OutboundDeliveryGuard::allowFakeProviderPipelineForTesting();
        MessageChannel::create([
            'type' => 'EMAIL', 'provider' => 'LOCAL_SMTP', 'display_name' => 'Mail',
            'from_email' => 'team@example.test', 'is_default' => true, 'owner_scope' => 'GLOBAL',
        ]);
        $provider = Mockery::mock(LocalSmtpProvider::class);
        $provider->shouldReceive('send')->andReturnUsing(function (MessageChannel $channel, array $payload): string {
            $this->sent[] = $payload;

            return 'staff-fixture-'.count($this->sent);
        });
        $this->app->instance(LocalSmtpProvider::class, $provider);
        $this->sender = User::factory()->admin()->create();
        Sanctum::actingAs($this->sender);
    }

    private function staff(string $email, string $role = 'photographer', array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'email' => $email.'@staff-mail.org', 'name' => ucfirst($email).' Rivera', 'role' => $role,
        ]);
    }

    private function draft(): array
    {
        return [
            'request_id' => (string) Str::uuid(),
            'fingerprint' => $this->getJson(self::BASE)->assertOk()->json('fingerprint'),
            'roles' => ['photographer', 'salesRep'],
            'subject' => 'Hello {{recipient_first_name}}',
            'body_html' => '<p>{{recipient_name}}</p>', 'body_text' => 'Hi [recipient_first_name]',
        ];
    }

    public function test_preview_excludes_fixtures_inactive_suppressed_and_duplicate_addresses(): void
    {
        $this->staff('alice', 'photographer', ['email_status' => 'unverified', 'metadata' => ['preferences' => ['notificationEmail' => false]]]);
        $this->staff('bruno', 'salesRep');
        $this->staff('lila', 'client', ['secondary_roles' => ['photographer']]);
        $this->staff('ari', 'salesRep', ['locked_at' => now()]);
        $this->staff('tom', 'salesRep', ['email_status' => 'bounced']);
        $this->staff('john', 'salesRep', ['account_status' => 'inactive']);
        $this->staff('ben', 'salesRep', ['name' => 'Shubham test']);
        $this->staff('pete', 'salesRep', ['email' => 'person@example.com']);
        $this->staff('johnny', 'salesRep', ['email' => 'bad']);
        $this->staff('rachel', 'salesRep', ['metadata' => ['preferences' => ['marketingEmails' => false]]]);
        $this->staff('bert', 'salesRep', ['metadata' => ['preferences' => ['notificationSettings' => ['email' => false]]]]);
        $this->staff('kelly', 'salesRep')->delete();
        $this->staff('Alice');
        $this->staff('bob');
        $this->staff('cindy');
        $this->staff('dave');
        EmailSuppression::create(['email_normalized' => 'bob@staff-mail.org', 'reason' => 'unsubscribed']);
        DB::table('crm_contacts')->insert([
            'name' => 'Cindy', 'name_normalized' => 'cindy', 'email_normalized' => 'cindy@staff-mail.org',
            'segment' => 'residential', 'stage' => 'outreach', 'email_opt_out_at' => now(),
        ]);
        Message::create(['channel' => 'EMAIL', 'direction' => 'OUTBOUND', 'status' => 'COMPLAINED', 'to_address' => 'Dave@staff-mail.org']);
        $this->getJson(self::BASE)->assertOk()
            ->assertJsonPath('groups.0', ['role' => 'photographer', 'eligible' => 1, 'excluded' => 4])
            ->assertJsonPath('groups.1', ['role' => 'salesRep', 'eligible' => 1, 'excluded' => 8])
            ->assertDontSee('staff-mail.org');
        $this->postJson(self::SCHEDULE, ['roles' => ['salesRep']] + $this->draft())->assertOk()->assertJsonPath('scheduled', 1);
        $this->assertSame('bruno@staff-mail.org', Message::query()->where('status', 'SCHEDULED')->sole()->to_address);
        $this->assertSame([], $this->sent);
    }

    public function test_privately_personalized_utc_schedule_replays_once_and_never_blindly_retries(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 1)->setTime(14, 0));
        $this->staff('alice');
        $this->staff('bruno', 'salesRep');
        $data = $this->draft() + ['scheduled_at' => '2027-01-01T15:00:00.000Z'];
        $receipt = $this->postJson(self::SCHEDULE, $data)->assertOk()->assertJsonPath('scheduled', 2)->json();
        $this->postJson(self::SCHEDULE, $data)->assertExactJson($receipt);
        $this->postJson(self::SCHEDULE, ['subject' => 'Other'] + $data)->assertConflict();
        $this->assertDatabaseCount('account_email_batches', 1);
        $messages = Message::query()->orderBy('id')->get();
        $this->assertCount(2, $messages);
        foreach ($messages as $message) {
            $this->assertSame('2027-01-01 15:00:00', $message->scheduled_at->toDateTimeString());
            $this->assertSame(StaffEmailGroups::SOURCE, $message->send_source);
            app(MessagingService::class)->dispatchScheduledMessage($message);
        }
        $this->assertSame([], $this->sent);
        $this->travel(61)->minutes();
        foreach ($messages as $message) {
            app(MessagingService::class)->dispatchScheduledMessage($message);
            app(MessagingService::class)->dispatchScheduledMessage($message);
            $this->postJson('/api/messaging/email/messages/'.$message->id.'/retry')->assertUnprocessable();
        }
        $this->assertSame(['alice@staff-mail.org', 'bruno@staff-mail.org'], array_column($this->sent, 'to'));
        $this->assertSame(['Hello Alice', 'Hello Bruno'], array_column($this->sent, 'subject'));
        $this->assertSame(['<p>Alice Rivera</p>', '<p>Bruno Rivera</p>'], array_column($this->sent, 'html'));
        $this->assertSame(['Hi Alice', 'Hi Bruno'], array_column($this->sent, 'text'));
        $this->assertSame([[], []], array_column($this->sent, 'cc'));
        $this->assertSame([[], []], array_column($this->sent, 'bcc'));
        $this->postJson(self::SCHEDULE, $data)->assertExactJson($receipt);
    }

    public function test_audience_must_match_and_dispatch_rechecks_sender_and_each_recipient(): void
    {
        $alice = $this->staff('alice');
        $stale = $this->draft();
        $bob = $this->staff('bob', 'salesRep');
        $cara = $this->staff('cara');
        $this->staff('dave');
        $this->staff('ellie');
        $this->staff('fred');
        $this->postJson(self::SCHEDULE, $stale)->assertConflict();
        $this->assertDatabaseCount('messages', 0);
        $this->postJson(self::SCHEDULE, $this->draft())->assertOk()->assertJsonPath('scheduled', 6);
        $alice->update(['role' => 'client']);
        $bob->update(['account_status' => 'locked']);
        $cara->update(['email' => 'new@staff-mail.org']);
        EmailSuppression::create(['email_normalized' => 'dave@staff-mail.org', 'reason' => 'bounced']);
        foreach (Message::query()->orderBy('id')->get() as $message) {
            if ($message->to_address === 'fred@staff-mail.org') {
                $this->sender->update(['role' => 'editor']);
            }
            app(MessagingService::class)->dispatchScheduledMessage($message);
        }
        $this->assertSame(['ellie@staff-mail.org'], array_column($this->sent, 'to'));
        $this->assertSame(5, Message::query()->where('status', 'CANCELLED')->count());
    }

    public function test_admin_only_and_rejects_client_roles_extra_addresses_and_past_time(): void
    {
        $this->staff('john');
        $draft = $this->draft();
        foreach ([['roles' => ['client']], ['roles' => []], ['cc' => ['outside@example.com']], ['bcc' => ['outside@example.com']],
            ['related_shoot_id' => 1], ['attachments' => ['file']], ['to' => 'outside@example.com'], ['scheduled_at' => now()->subHour()->toISOString()]] as $changes) {
            $this->postJson(self::SCHEDULE, $changes + $draft)->assertUnprocessable();
        }
        foreach (['editing_manager', 'salesRep', 'client'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));
            $this->getJson(self::BASE)->assertForbidden();
            $this->postJson(self::SCHEDULE, $draft)->assertForbidden();
        }
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('account_email_batches', 0);
    }

    public function test_template_is_rendered_from_the_original_for_each_person(): void
    {
        $this->staff('jane');
        $this->staff('jerry', 'salesRep');
        $template = MessageTemplate::create([
            'name' => 'Staff', 'channel' => 'EMAIL', 'is_active' => true, 'subject' => 'Staff update',
            'editor_document_json' => ['format' => 'html'], 'body_html' => '<p>Heads up</p>',
        ]);
        $this->postJson(self::SCHEDULE, $this->draft() + ['template_id' => $template->id])->assertOk();
        $this->assertSame(['<p>Jane Rivera</p>', '<p>Jerry Rivera</p>'], Message::query()->orderBy('id')->pluck('body_html')->all());
    }

    public function test_manual_compose_and_schedule_enforce_provider_envelope_limit(): void
    {
        $copies = array_map(fn ($i) => "staff{$i}@example.com", range(1, 49));
        $draft = ['to' => 'one@example.com', 'body_text' => 'Private message', 'bcc' => $copies, 'scheduled_at' => now()->addHour()->toISOString()];
        foreach (['compose', 'schedule'] as $action) {
            $this->postJson('/api/messaging/email/'.$action, $draft + ['cc' => ['staff50@example.com']])->assertUnprocessable();
        }
        $this->assertDatabaseCount('messages', 0);
        $this->postJson('/api/messaging/email/schedule', $draft)->assertOk();
        $this->assertDatabaseCount('messages', 1);
    }
}
