<?php

namespace Tests\Feature;

use App\Http\Controllers\API\Messaging\TelnyxWebhookController;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\User;
use App\Services\Messaging\SmsInboxPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SmsFailedReplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeTime();
    }

    public function test_carrier_failure_restores_only_the_correct_lines_unanswered_count(): void
    {
        Sanctum::actingAs($staff = User::factory()->create(['role' => 'superadmin']));
        $thread = $this->thread();
        $thread->update(['unread_for_user_ids_json' => [$staff->id]]);
        $this->text($thread, 'INBOUND');
        $this->text($thread, 'OUTBOUND', ['provider_message_id' => 'msg_staff_reply']);
        $this->text($thread, 'OUTBOUND', ['metadata' => ['sms_inbox' => ['kind' => 'system']]]);
        $this->text($thread, 'INBOUND', ['body_text' => 'Liked "Reminder"']);
        $this->text($this->thread(), 'INBOUND', ['to_address' => '+12025550199']);
        $url = '/api/messaging/sms/threads?filter=unanswered&include_line_counts=1&line=%2B12025550100';
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0)
            ->assertJsonPath('lines.0.unanswered', 0)->assertJsonPath('lines.1.unanswered', 1);

        $response = app(TelnyxWebhookController::class)->replayVerified('status', null, [
            'data' => ['id' => 'evt_failed_reply', 'event_type' => 'message.finalized',
                'payload' => ['id' => 'msg_staff_reply', 'to' => [['phone_number' => '+12025550112', 'status' => 'delivery_failed']]]],
        ], now()->toImmutable());
        $this->assertSame('updated', $response->getData(true)['status']);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', (string) $thread->id)->assertJsonPath('data.0.needsReply', true)
            ->assertJsonPath('lines.0.unanswered', 1)->assertJsonPath('lines.1.unanswered', 1);
        $this->assertSame([$staff->id], $thread->fresh()->unread_for_user_ids_json);

        $this->text($thread, 'OUTBOUND', ['status' => 'DELIVERED']);
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('lines.0.unanswered', 0);
    }

    public function test_unsent_manual_texts_do_not_answer_a_question_or_invent_one(): void
    {
        $staff = User::factory()->create(['role' => 'admin']);
        foreach (['FAILED', 'CANCELLED', 'BLOCKED'] as $status) {
            $thread = $this->thread();
            $this->text($thread, 'OUTBOUND', ['status' => $status]);
            $this->assertTrue($thread->fresh()->sms_inbox_active);
            $this->assertFalse($thread->fresh()->sms_needs_reply);
            $this->text($thread, 'INBOUND');
            $this->text($thread, 'OUTBOUND', ['status' => $status]);
            $this->assertTrue($thread->fresh()->sms_needs_reply);
            $legacy = $this->text($thread, 'OUTBOUND', ['status' => 'QUEUED', 'created_by' => $staff->id, 'metadata' => null]);
            $legacy->update(['status' => $status]);
            $this->assertTrue($thread->fresh()->sms_needs_reply);
            $legacy->update(['status' => 'DELIVERED']);
            $this->assertFalse($thread->fresh()->sms_needs_reply);
        }
    }

    public function test_late_status_changes_respect_same_second_order_and_never_overwrite_a_newer_reply_or_question(): void
    {
        $thread = $this->thread();
        $this->text($thread, 'INBOUND');
        $first = $this->text($thread, 'OUTBOUND');
        $second = $this->text($thread, 'OUTBOUND');
        $first->update(['status' => 'FAILED']);
        $this->assertFalse($thread->fresh()->sms_needs_reply);
        $this->text($thread, 'OUTBOUND', ['hidden_from_inbox' => true]);
        $second->update(['status' => 'FAILED']);
        $this->assertTrue($thread->fresh()->sms_needs_reply);
        $this->text($thread, 'INBOUND');
        $second->update(['status' => 'DELIVERED']);
        $this->assertTrue($thread->fresh()->sms_needs_reply);
    }

    public function test_replayed_question_and_backfill_ignore_later_failed_sends(): void
    {
        $thread = $this->thread();
        $this->text($thread, 'OUTBOUND', ['status' => 'FAILED']);
        $this->travel(-5)->minutes();
        $question = $this->text($thread, 'INBOUND');
        $policy = app(SmsInboxPolicy::class);
        $policy->recordBackdated($question);
        $this->assertTrue($thread->fresh()->sms_needs_reply);
        $thread->update(['sms_needs_reply' => false]);
        $policy->backfill();
        $this->assertTrue($thread->fresh()->sms_needs_reply);
    }

    public function test_routine_delivery_and_automated_failure_do_not_read_conversation_history(): void
    {
        $thread = $this->thread();
        $reply = $this->text($thread, 'OUTBOUND', ['status' => 'QUEUED']);
        $system = $this->text($thread, 'OUTBOUND', ['metadata' => ['sms_inbox' => ['kind' => 'system']]]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $reply->update(['status' => 'SENT']);
            $reply->update(['status' => 'DELIVERED']);
            $system->update(['status' => 'FAILED']);
            $this->assertCount(3, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    private function thread(): MessageThread
    {
        $contact = Contact::create(['name' => 'SMS fixture', 'phone' => '+12025550112', 'email' => uniqid().'@example.test', 'type' => 'client']);

        return MessageThread::create(['channel' => 'SMS', 'contact_id' => $contact->id]);
    }

    private function text(MessageThread $thread, string $direction, array $overrides = []): Message
    {
        $incoming = $direction === 'INBOUND';

        return Message::create($overrides + [
            'channel' => 'SMS', 'thread_id' => $thread->id, 'direction' => $direction, 'provider' => 'TELNYX',
            'from_address' => $incoming ? '+12025550112' : '+12025550100',
            'to_address' => $incoming ? '+12025550100' : '+12025550112',
            'body_text' => $incoming ? 'Can you help?' : 'I can help.', 'send_source' => 'MANUAL',
            'metadata' => ['sms_inbox' => ['kind' => 'manual']], 'status' => $incoming ? 'DELIVERED' : 'SENT',
        ]);
    }
}
