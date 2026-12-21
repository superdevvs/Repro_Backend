<?php

namespace Tests\Feature;

use App\Events\SmsMessageReceived;
use App\Events\SmsMessageSent;
use App\Events\SmsThreadUpdated;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\SmsGroup;
use App\Models\SmsNumber;
use App\Models\User;
use App\Services\Messaging\OutboundDeliveryGuard;
use App\Services\Messaging\Providers\TelnyxSmsProvider;
use App\Services\Messaging\SmsInboxPolicy;
use App\Services\Messaging\UnreadCountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class SmsInboxSeparationTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = '+12025550112';

    private const BUSINESS = '+12025550100';

    public function test_business_line_keeps_unanswered_state_independent_of_the_last_automated_text(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($actor);
        $thread = $this->thread();
        $this->message($thread, 'Please call', 'INBOUND');
        $this->message($thread, 'Appointment reminder', 'OUTBOUND', ['from_address' => '202-555-0100']);
        $this->message($this->thread(), 'Other question', 'INBOUND', ['to_address' => '+12025550199']);

        $url = '/api/messaging/sms/threads?filter=unanswered&line=%2B12025550100';
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonCount(2, 'lines')
            ->assertJsonPath('data.0.lastDirection', 'OUTBOUND')->assertJsonPath('data.0.needsReply', true);
        $this->message($thread, 'Calling now', 'OUTBOUND', ['send_source' => 'MANUAL', 'created_by' => $actor->id]);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0)->assertJsonCount(2, 'lines');
    }

    public function test_line_options_deduplicate_default_labels_in_two_queries_for_many_threads(): void
    {
        SmsNumber::create(['phone_number' => self::BUSINESS, 'label' => 'Main', 'provider' => 'TELNYX', 'is_default' => true]);
        SmsNumber::create(['phone_number' => '(202) 555-0100', 'label' => 'Duplicate', 'provider' => 'TELNYX', 'is_default' => false]);
        SmsNumber::create(['phone_number' => '+442079460123', 'label' => 'Support', 'provider' => 'TELNYX']);
        foreach (range(1, 12) as $index) {
            $this->message($this->thread(), 'Question', 'INBOUND', ['to_address' => $index % 2 ? '202 555 0100' : '+44 20 7946 0123']);
        }
        $this->message($this->thread(), 'Invalid', 'INBOUND', ['to_address' => 'unknown']);
        $policy = app(SmsInboxPolicy::class);
        $threads = $policy->scope(MessageThread::query()->where('channel', 'SMS')->with('contact'));
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $lines = $policy->lineOptions($threads);
            $this->assertCount(2, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
        $this->assertSame([
            ['number' => self::BUSINESS, 'label' => 'Main'],
            ['number' => '+442079460123', 'label' => 'Support'],
        ], $lines);
        $this->assertSame(13, $threads->count());
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/messaging/sms/threads?line=%2B442079460123')->assertOk()->assertJsonPath('meta.total', 6);
    }

    public function test_superadmin_sees_unanswered_counts_per_line_before_search_and_pagination(): void
    {
        Sanctum::actingAs($admin = User::factory()->create(['role' => 'superadmin']));
        $first = $this->thread();
        $this->message($first, 'Hello', 'INBOUND');
        $this->message($this->thread(), 'Second', 'INBOUND', ['to_address' => '+12025550199']);
        $this->message($first, 'Reminder', 'OUTBOUND');
        $url = '/api/messaging/sms/threads?include_line_counts=1&filter=unanswered&per_page=1&line=%2B12025550100';
        $this->getJson($url)->assertOk()->assertJsonPath('lines.0.unanswered', 1)->assertJsonPath('lines.1.unanswered', 1);
        $this->message($first, 'Reply', 'OUTBOUND', ['send_source' => 'MANUAL', 'created_by' => $admin->id]);
        $this->getJson($url.'&search=absent')->assertOk()->assertJsonPath('meta.total', 0)
            ->assertJsonPath('lines.0.unanswered', 0)->assertJsonPath('lines.1.unanswered', 1);
    }

    public function test_undated_legacy_text_without_a_latest_message_does_not_supply_a_line(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $message = $this->message($this->thread(), 'Undated', 'INBOUND');
        DB::table('messages')->where('id', $message->id)->update(['created_at' => null]);
        $this->getJson('/api/messaging/sms/threads')->assertOk()->assertJsonPath('data.0.businessNumber', null)
            ->assertJsonPath('lines', []);
        $this->getJson('/api/messaging/sms/threads?line=%2B12025550100')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/messaging/sms/threads?incoming=1')->assertOk()
            ->assertJsonPath('incoming', true)->assertJsonPath('meta.total', 0);
    }

    public function test_system_only_sms_and_reactions_are_hidden_until_a_real_reply(): void
    {
        $manager = User::factory()->create(['role' => 'editing_manager']);
        Sanctum::actingAs($manager);
        $thread = $this->thread();
        $reminder = $this->message($thread, 'Reminder tomorrow');
        $this->message($thread, 'Liked "Reminder tomorrow"', 'INBOUND');

        $this->getJson('/api/messaging/sms/threads')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/messaging/sms/threads?scope=system')->assertForbidden();
        $this->getJson('/api/messaging/sms/threads/'.$thread->id)->assertForbidden();
        $this->postJson('/api/messaging/sms/threads/'.$thread->id.'/mark-read')->assertForbidden();
        $this->postJson('/api/messaging/sms/threads/'.$thread->id.'/resume-ai')->assertForbidden();
        $this->postJson('/api/messaging/sms/threads/'.$thread->id.'/messages', ['body' => 'Hi'])->assertForbidden();

        $reply = $this->message($thread, 'Running late', 'INBOUND');
        $this->getJson('/api/messaging/sms/threads')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.inboxScope', 'inbox')->assertJsonPath('data.0.needsReply', true);
        $this->getJson('/api/messaging/sms/threads/'.$thread->id)->assertOk()->assertJsonCount(3, 'messages')
            ->assertJsonPath('messages.0.id', (string) $reminder->id)->assertJsonPath('messages.2.id', (string) $reply->id);
    }

    public function test_admin_can_view_system_sms_but_default_inbox_is_clean(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $thread = $this->thread();
        $this->message($thread, 'Shoot reminder');
        $this->getJson('/api/messaging/sms/threads')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/messaging/sms/threads?scope=system')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.inboxScope', 'system')->assertJsonPath('data.0.needsReply', false);
        $this->getJson('/api/messaging/sms/threads/'.$thread->id)->assertOk();
        $this->getJson('/api/messaging/sms/threads?scope=anything')->assertStatus(422);
    }

    public function test_manual_notifications_are_system_but_a_manual_conversation_promotes(): void
    {
        $actor = User::factory()->create(['role' => 'editing_manager']);
        $thread = $this->thread();
        $template = \App\Models\MessageTemplate::create(['channel' => 'SMS', 'name' => 'Reminder', 'body_text' => 'Hi', 'is_active' => true]);
        $this->message($thread, 'One click reminder', 'OUTBOUND', ['send_source' => 'MANUAL', 'created_by' => $actor->id, 'template_id' => $template->id]);
        $this->assertFalse($thread->fresh()->sms_inbox_active);
        $this->message($thread, 'Can you check the photos?', 'OUTBOUND', ['send_source' => 'MANUAL', 'created_by' => $actor->id]);
        $this->assertTrue($thread->fresh()->sms_inbox_active);
        $this->assertFalse($thread->fresh()->sms_needs_reply);
    }

    public function test_automation_and_reactions_do_not_clear_a_human_question_or_create_unread(): void
    {
        $manager = User::factory()->create(['role' => 'editing_manager']);
        Sanctum::actingAs($manager);
        $thread = $this->thread();
        $this->message($thread, 'Where is my delivery?', 'INBOUND');
        $thread->update(['unread_for_user_ids_json' => [$manager->id]]);
        $this->message($thread, 'Payment reminder');
        $this->message($thread, 'Liked "Payment reminder"', 'INBOUND');
        $this->getJson('/api/messaging/sms/threads?filter=unanswered')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(1, app(UnreadCountService::class)->forUser($manager->id, false)['sms']);
        $this->message($thread, 'We will deliver today.', 'OUTBOUND', ['send_source' => 'MANUAL', 'created_by' => $manager->id]);
        $this->getJson('/api/messaging/sms/threads?filter=unanswered')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_broadcasts_and_badges_do_not_leak_system_only_sms(): void
    {
        $manager = User::factory()->create(['role' => 'editing_manager']);
        $thread = $this->thread();
        $system = $this->message($thread, 'Reminder');
        $reaction = $this->message($thread, 'Liked "Reminder"', 'INBOUND');
        $thread->update(['unread_for_user_ids_json' => [$manager->id]]);
        $channels = fn ($event) => array_map(fn ($channel) => $channel->name, $event->broadcastOn());
        $this->assertContains('private-sms.system-thread-list', $channels(new SmsMessageSent($system)));
        $this->assertNotContains('private-sms.thread-list', $channels(new SmsMessageReceived($reaction)));
        $this->assertSame(0, app(UnreadCountService::class)->forUser($manager->id, false)['sms']);
        $this->assertFalse(app(SmsInboxPolicy::class)->canView($manager, $thread->fresh()));
        $hidden = $this->message($thread, 'Private verification code', 'OUTBOUND', ['hidden_from_inbox' => true]);
        $this->assertSame([], $channels(new SmsMessageSent($hidden)));

        $reply = $this->message($thread, 'Hello', 'INBOUND');
        $this->assertContains('private-sms.thread-list', $channels(new SmsMessageReceived($reply)));
        $this->assertContains('private-sms.thread-list', $channels(new SmsThreadUpdated($thread->fresh())));
        $this->assertTrue(app(SmsInboxPolicy::class)->canView($manager, $thread->fresh()));
    }

    public function test_search_finds_historical_body_names_formatted_phones_and_groups(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'editing_manager']));
        $thread = $this->thread('Clara Client', '(202) 555-0112');
        $this->message($thread, 'Kitchen revision ABC%_42', 'INBOUND');
        $this->message($thread, 'Latest unrelated message');
        $group = SmsGroup::create(['name' => 'Weekend crew']);
        $groupThread = $this->thread('Crew', 'group:1');
        $groupThread->update(['sms_group_id' => $group->id]);
        $this->message($groupThread, 'Group message', 'OUTBOUND', ['metadata' => ['sms_inbox' => ['kind' => 'manual']]]);
        $hidden = $this->thread('Hidden contact');
        $this->message($hidden, 'Kitchen revision', 'OUTBOUND', ['hidden_from_inbox' => true]);
        foreach (['kItChEn', 'clara', '2025550112', '(202) 555-0112', 'ABC%_42'] as $search) {
            $this->getJson('/api/messaging/sms/threads?search='.urlencode($search))->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', (string) $thread->id);
        }
        $this->getJson('/api/messaging/sms/threads?search=weekend')->assertOk()->assertJsonPath('data.0.id', (string) $groupThread->id);
        $this->getJson('/api/messaging/sms/threads?search=%25')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/messaging/sms/threads?per_page=1')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.per_page', 1);
    }

    public function test_hidden_messages_do_not_leak_through_search_or_history_on_active_threads(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'editing_manager']));
        $thread = $this->thread();
        $this->message($thread, 'Human message', 'INBOUND');
        $this->message($thread, 'Secret group fanout', 'OUTBOUND', ['hidden_from_inbox' => true]);
        $thread->update(['last_snippet' => 'Secret group fanout', 'last_direction' => 'OUTBOUND', 'last_message_at' => now()->addDay()]);
        $this->getJson('/api/messaging/sms/threads')->assertOk()->assertJsonPath('data.0.lastMessageSnippet', 'Human message')
            ->assertJsonPath('data.0.lastDirection', 'INBOUND');
        $this->getJson('/api/messaging/sms/threads?search=secret')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/messaging/sms/threads/'.$thread->id)->assertOk()->assertJsonCount(1, 'messages');
    }

    public function test_historical_backfill_uses_latest_human_event_not_later_automation(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        $active = $this->thread();
        $system = $this->thread();
        $this->message($active, 'Question', 'INBOUND');
        $this->message($active, 'Reminder');
        $this->message($system, 'Automated reminder');
        $this->message($system, 'Liked "Automated reminder"', 'INBOUND');
        DB::table('message_threads')->update(['sms_inbox_active' => false, 'sms_needs_reply' => false]);
        app(SmsInboxPolicy::class)->backfill();
        $this->assertTrue($active->fresh()->sms_inbox_active);
        $this->assertTrue($active->fresh()->sms_needs_reply);
        $this->assertFalse($system->fresh()->sms_inbox_active);
        $this->message($active, 'Human answer', 'OUTBOUND', ['created_by' => $actor->id, 'send_source' => 'MANUAL']);
        $this->message($active, 'Another reminder');
        app(SmsInboxPolicy::class)->backfill();
        $this->assertFalse($active->fresh()->sms_needs_reply);
    }

    public function test_legacy_duplicate_context_is_exact_pair_only_and_excludes_hidden_and_groups(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'editing_manager']));
        $original = $this->thread();
        $reminder = $this->message($original, 'Original appointment');
        $this->message($original, 'Other business secret', 'OUTBOUND', ['from_address' => '+12025550101']);
        $this->message($original, 'Other person secret', 'OUTBOUND', ['to_address' => '+12025550113']);
        $this->message($original, 'Hidden group fanout', 'OUTBOUND', ['hidden_from_inbox' => true]);
        $group = $this->thread();
        $group->update(['sms_group_id' => SmsGroup::create(['name' => 'Group'])->id]);
        $this->message($group, 'Private group message');
        $replyThread = $this->thread();
        $reply = $this->message($replyThread, 'I will be late', 'INBOUND');
        $this->getJson('/api/messaging/sms/threads/'.$replyThread->id)->assertOk()->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.id', (string) $reminder->id)->assertJsonPath('messages.1.id', (string) $reply->id);
        $this->getJson('/api/messaging/sms/threads?search=appointment')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $replyThread->id);
        foreach (['business secret', 'person secret', 'group fanout', 'group message'] as $private) {
            $this->getJson('/api/messaging/sms/threads?search='.urlencode($private))->assertOk()->assertJsonCount(0, 'data');
        }
        $this->assertDatabaseCount('messages', 6);
    }

    public function test_future_sms_uses_the_existing_exact_pair_even_when_contact_email_differs(): void
    {
        $actor = User::factory()->create(['role' => 'editing_manager']);
        Sanctum::actingAs($actor);
        OutboundDeliveryGuard::allowFakeProviderPipelineForTesting();
        $provider = Mockery::mock(TelnyxSmsProvider::class);
        $provider->shouldReceive('send')->once()->andReturn('test-manual');
        $this->app->instance(TelnyxSmsProvider::class, $provider);
        SmsNumber::create(['phone_number' => self::BUSINESS, 'provider' => 'TELNYX', 'owner_type' => 'GLOBAL', 'is_default' => true]);
        $thread = $this->thread();
        $this->message($thread, 'Reminder');
        $this->postJson('/api/messaging/sms/send', ['to' => self::PERSON, 'body_text' => 'Human follow up'])
            ->assertOk()->assertJsonPath('thread.id', (string) $thread->id)->assertJsonPath('thread.inboxScope', 'inbox');
        $this->assertDatabaseCount('message_threads', 1);
    }

    public function test_photographers_only_see_their_own_active_direct_conversations(): void
    {
        $photographer = User::factory()->create(['role' => 'photographer', 'phone' => null, 'phonenumber' => '(202) 555-0112',
            'permission_overrides' => ['allow' => ['messaging-sms-view'], 'deny' => []]]);
        $own = $this->thread();
        $own->update(['unread_for_user_ids_json' => [$photographer->id]]);
        $ownMessage = $this->message($own, 'Photographer direct question', 'INBOUND');
        $other = $this->thread('Other client', '+12025550113');
        $other->update(['unread_for_user_ids_json' => [$photographer->id]]);
        $otherMessage = $this->message($other, 'Private client question', 'INBOUND');
        $group = SmsGroup::create(['name' => 'Private group']);
        $groupThread = $this->thread();
        $groupThread->update(['sms_group_id' => $group->id]);
        $this->message($groupThread, 'Private group note', 'INBOUND');
        Sanctum::actingAs($photographer);
        $this->getJson('/api/messaging/sms/threads')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $own->id);
        $this->getJson('/api/messaging/sms/threads/'.$own->id)->assertOk();
        $this->getJson('/api/messaging/sms/threads/'.$other->id)->assertForbidden();
        $this->getJson('/api/messaging/sms/threads/'.$groupThread->id)->assertForbidden();
        $this->getJson('/api/messaging/sms/threads?scope=system')->assertForbidden();
        $this->getJson('/api/messaging/sms/groups')->assertOk()->assertExactJson([]);
        $this->postJson('/api/messaging/sms/groups', ['name' => 'No access', 'members' => [['phone' => self::PERSON]]])->assertForbidden();
        $this->postJson('/api/messaging/sms/send', ['to' => '+12025550113', 'body_text' => 'No access'])->assertForbidden();
        $this->assertSame(0, app(UnreadCountService::class)->forUser($photographer->id, false)['sms']); // own was opened above
        $channels = \Illuminate\Support\Facades\Broadcast::getChannels();
        $this->assertFalse($channels['sms.thread-list']($photographer));
        $this->assertFalse($channels['sms.system-thread-list']($photographer));
        $this->assertTrue($channels['sms.user.{userId}']($photographer, $photographer->id));
        $this->assertFalse($channels['sms.user.{userId}']($photographer, $photographer->id + 100));
        $this->assertTrue($channels['sms.thread.{threadId}']($photographer, $own->id));
        $this->assertFalse($channels['sms.thread.{threadId}']($photographer, $other->id));
        $ownChannels = array_map(fn ($channel) => $channel->name, (new SmsMessageReceived($ownMessage))->broadcastOn());
        $otherChannels = array_map(fn ($channel) => $channel->name, (new SmsMessageReceived($otherMessage))->broadcastOn());
        $this->assertContains('private-sms.user.'.$photographer->id, $ownChannels);
        $this->assertNotContains('private-sms.user.'.$photographer->id, $otherChannels);
    }

    public function test_webhook_reuses_matching_business_pair_and_skips_ai_for_reactions(): void
    {
        config(['services.telnyx.public_key' => '', 'services.telnyx.ai_sms_enabled' => true]);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\ProcessInboundSmsAiJob::class]);
        $thread = $this->thread();
        $this->message($thread, 'Reminder tomorrow');
        $payload = fn ($id, $text, $business = self::BUSINESS) => ['data' => ['id' => 'event-'.$id, 'event_type' => 'message.received',
            'payload' => ['id' => $id, 'from' => ['phone_number' => self::PERSON], 'to' => [['phone_number' => $business]], 'text' => $text]]];
        $this->postJson('/api/webhooks/telnyx/messaging', $payload('reaction', 'Liked "Reminder tomorrow"'))->assertOk();
        $this->assertSame($thread->id, Message::where('provider_message_id', 'reaction')->value('thread_id'));
        $this->assertFalse($thread->fresh()->sms_inbox_active);
        \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\ProcessInboundSmsAiJob::class);
        $this->postJson('/api/webhooks/telnyx/messaging', $payload('reply', 'Running late'))->assertOk();
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\ProcessInboundSmsAiJob::class,
            fn ($job) => $job->messageId === Message::where('provider_message_id', 'reply')->value('id'));
        $this->assertSame($thread->id, Message::where('provider_message_id', 'reply')->value('thread_id'));
        $this->assertTrue($thread->fresh()->sms_inbox_active);
        $this->postJson('/api/webhooks/telnyx/messaging', $payload('other-line', 'Different line', '+12025550101'))->assertOk();
        $this->assertNotSame($thread->id, Message::where('provider_message_id', 'other-line')->value('thread_id'));
        $this->assertDatabaseCount('message_threads', 2);
    }

    public function test_explicit_sms_permission_denies_and_default_photographer_permissions_are_enforced(): void
    {
        $manager = User::factory()->create(['role' => 'editing_manager',
            'permission_overrides' => ['allow' => [], 'deny' => ['messaging-sms-view']]]);
        $photographer = User::factory()->create(['role' => 'photographer']);
        $thread = $this->thread();
        $this->message($thread, 'Private reply', 'INBOUND');
        foreach ([$manager, $photographer] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/messaging/sms/threads')->assertForbidden();
            $this->getJson('/api/messaging/sms/threads/'.$thread->id)->assertForbidden();
            $channels = \Illuminate\Support\Facades\Broadcast::getChannels();
            $this->assertFalse($channels['sms.thread-list']($user));
            $this->assertFalse($channels['sms.thread.{threadId}']($user, $thread->id));
            $this->assertSame(0, app(UnreadCountService::class)->forUser($user->id, false)['sms']);
        }
    }

    public function test_line_picker_and_incoming_filter_apply_before_pagination(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($actor);
        $this->message($this->thread(), 'Question', 'INBOUND', ['to_address' => '(202) 555-0100']);
        $this->message($this->thread(), 'Answer', 'OUTBOUND', ['from_address' => '+12025550199', 'send_source' => 'MANUAL', 'created_by' => $actor->id]);
        $url = '/api/messaging/sms/threads?per_page=1';
        $this->getJson($url.'&line=%2B12025550100')->assertOk()->assertJsonCount(2, 'lines')
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.businessNumber', self::BUSINESS);
        $this->getJson($url.'&line=%2B12025550100&incoming=1')->assertOk()->assertJsonCount(2, 'lines')
            ->assertJsonPath('incoming', true)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.businessNumber', self::BUSINESS);
        $this->getJson($url.'&line=%2B12025550199&incoming=1')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('incoming', true);
        $this->getJson($url.'&line=%2B12025550199')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($url.'&line=invalid')->assertStatus(422);
        $this->getJson($url.'&incoming=unknown')->assertStatus(422);
        $this->getJson($url.'&incoming[]=1')->assertStatus(422);
    }

    public function test_incoming_is_independent_of_unanswered_and_reflects_the_applied_flag_on_every_page(): void
    {
        $actor = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($actor);
        $this->freezeTime();
        $open = $this->thread();
        $this->message($open, 'Still waiting', 'INBOUND');
        $reminded = $this->thread();
        $this->message($reminded, 'Please reply', 'INBOUND');
        $this->message($reminded, 'Automated reminder');
        $reacted = $this->thread();
        $this->message($reacted, 'All set', 'OUTBOUND', ['send_source' => 'MANUAL', 'created_by' => $actor->id]);
        $this->message($reacted, 'Liked "All set"', 'INBOUND');
        $this->message($reacted, 'Hidden notification', 'OUTBOUND', ['hidden_from_inbox' => true]);
        $this->message($reacted, 'Other channel', 'OUTBOUND', ['channel' => 'EMAIL']);
        foreach ([$open, $reminded, $reacted] as $index => $thread) {
            $thread->update(['last_message_at' => now()->subMinutes($index)]);
        }

        $url = '/api/messaging/sms/threads?per_page=1';
        $this->getJson($url)->assertOk()->assertJsonPath('incoming', false)
            ->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.lastDirection', 'INBOUND');
        $this->getJson($url.'&filter=unanswered&incoming=0')->assertOk()->assertJsonPath('incoming', false)
            ->assertJsonPath('meta.total', 2);
        $this->getJson($url.'&incoming=1')->assertOk()->assertJsonPath('incoming', true)
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.id', (string) $open->id);
        $this->getJson($url.'&incoming=1&page=2')->assertOk()->assertJsonPath('incoming', true)
            ->assertJsonPath('data.0.id', (string) $reacted->id)->assertJsonPath('data.0.needsReply', false);
        $this->getJson($url.'&incoming=1&filter=unanswered&line=%2B12025550100')->assertOk()
            ->assertJsonPath('incoming', true)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', (string) $open->id);
        $this->getJson($url.'&incoming=1&filter=unanswered&search=reminder')->assertOk()
            ->assertJsonPath('incoming', true)->assertJsonPath('meta.total', 0);
    }

    public function test_incoming_system_scope_keeps_legacy_reactions_separate_from_the_inbox(): void
    {
        $this->freezeTime();
        $thread = $this->thread();
        $this->message($thread, 'Reminder');
        $this->message($thread, 'Liked "Reminder"', 'INBOUND');
        $this->message($this->thread(), 'Other notification');
        $this->message($this->thread(), 'Inbox reply', 'INBOUND');
        $url = '/api/messaging/sms/threads?incoming=1&scope=system';
        Sanctum::actingAs(User::factory()->create(['role' => 'editing_manager']));
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson($url)->assertOk()->assertJsonPath('incoming', true)->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', (string) $thread->id)->assertJsonPath('data.0.needsReply', false);
        $this->getJson($url.'&filter=unanswered')->assertOk()->assertJsonPath('incoming', true)->assertJsonCount(0, 'data');
    }

    public function test_picker_labels_only_visible_lines_and_keeps_them_available_during_search(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'editing_manager']));
        SmsNumber::create(['phone_number' => '(202) 555-0100', 'label' => 'Editing', 'provider' => 'TELNYX']);
        SmsNumber::create(['phone_number' => self::BUSINESS, 'label' => 'Retired provider', 'provider' => 'TWILIO']);
        SmsNumber::create(['phone_number' => '+12025550190', 'label' => 'System only', 'provider' => 'TELNYX']);
        SmsNumber::create(['phone_number' => '+12025550191', 'label' => 'Unused', 'provider' => 'TELNYX']);
        $this->message($this->thread(), 'Question', 'INBOUND');
        $this->message($this->thread(), 'Second question', 'INBOUND', ['to_address' => '202.555.0100']);
        $this->message($this->thread(), 'Support', 'INBOUND', ['to_address' => '+12025550199']);
        $this->message($this->thread(), 'Reminder', 'OUTBOUND', ['from_address' => '+12025550190']);

        $this->getJson('/api/messaging/sms/threads?search=support&line=%2B12025550199')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('lines', [
                ['number' => self::BUSINESS, 'label' => 'Editing'],
                ['number' => '+12025550199', 'label' => null],
            ]);
        $this->getJson('/api/messaging/sms/senders')->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/messaging/sms/threads?scope=system')->assertOk()->assertJsonPath('lines', [
            ['number' => '+12025550190', 'label' => 'System only'],
        ]);
    }

    public function test_line_and_direction_follow_only_the_latest_visible_text_even_when_timestamps_tie(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->freezeTime();
        $thread = $this->thread();
        $this->message($thread, 'Question', 'INBOUND');
        $this->message($thread, 'Response', 'OUTBOUND', ['from_address' => '(202) 555-0199']);
        $this->message($thread, 'Hidden reply', 'INBOUND', ['to_address' => '+12025550188', 'hidden_from_inbox' => true]);

        $url = '/api/messaging/sms/threads?';
        $this->getJson($url.'line=%2B12025550199&incoming=0')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.lastDirection', 'OUTBOUND')
            ->assertJsonPath('lines', [['number' => '+12025550199', 'label' => null]]);
        foreach (['incoming=1', 'incoming=1&line=%2B12025550199', 'line=%2B12025550100', 'line=%2B12025550188'] as $filter) {
            $this->getJson($url.$filter)->assertOk()->assertJsonPath('meta.total', 0);
        }
    }

    public function test_photographer_picker_does_not_reveal_other_contacts_or_group_lines(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'photographer', 'phone' => self::PERSON,
            'permission_overrides' => ['allow' => ['messaging-sms-view'], 'deny' => []]]));
        $this->message($this->thread(), 'Mine', 'INBOUND');
        $this->message($this->thread('Other', '+12025550113'), 'Private', 'INBOUND', ['to_address' => '+12025550177']);
        $group = $this->thread();
        $group->update(['sms_group_id' => SmsGroup::create(['name' => 'Crew'])->id]);
        $this->message($group, 'Group only', 'INBOUND', ['to_address' => '+12025550188']);

        $url = '/api/messaging/sms/threads';
        $lines = [['number' => self::BUSINESS, 'label' => null]];
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('lines', $lines);
        $this->getJson($url.'?line=%2B12025550177')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('lines', $lines);
        $this->getJson($url.'?incoming=1&line=%2B12025550177')->assertOk()->assertJsonPath('incoming', true)
            ->assertJsonPath('meta.total', 0)->assertJsonPath('lines', $lines);
    }

    private function thread(string $name = 'Test Client', string $phone = self::PERSON): MessageThread
    {
        $contact = Contact::create(['name' => $name, 'phone' => $phone, 'email' => uniqid().'@example.com', 'type' => 'client']);

        return MessageThread::create(['channel' => 'SMS', 'contact_id' => $contact->id]);
    }

    private function message(MessageThread $thread, string $body, string $direction = 'OUTBOUND', array $extra = []): Message
    {
        return Message::create(array_merge([
            'thread_id' => $thread->id, 'channel' => 'SMS', 'direction' => $direction,
            'provider' => 'TEST', 'from_address' => $direction === 'INBOUND' ? self::PERSON : self::BUSINESS,
            'to_address' => $direction === 'INBOUND' ? self::BUSINESS : self::PERSON,
            'body_text' => $body, 'send_source' => $direction === 'INBOUND' ? 'MANUAL' : 'AUTOMATION', 'status' => 'DELIVERED',
        ], $extra));
    }
}
