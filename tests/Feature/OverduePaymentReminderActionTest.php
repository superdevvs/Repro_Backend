<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Message;
use App\Models\Payment;
use App\Models\PaymentReminder;
use App\Models\Shoot;
use App\Models\User;
use App\Services\Messaging\AutomationService;
use App\Services\Messaging\AutomationWorkflowExecutor;
use App\Services\Messaging\InvoicePaymentReminderSupport;
use App\Services\Messaging\MessagingService;
use App\Jobs\DispatchScheduledMessages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class OverduePaymentReminderActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 1)->setTime(15, 0));
        Bus::fake();
        Http::preventStrayRequests();
    }

    private function fixture(array $invoiceAttributes = [], array $shootAttributes = []): array
    {
        $rep = User::factory()->create(['role' => 'salesRep']);
        $client = User::factory()->create(['role' => 'client', 'metadata' => ['accountRepId' => (string) $rep->id]]);
        $shoot = Shoot::withoutEvents(fn () => Shoot::factory()->create(array_merge([
            'client_id' => $client->id, 'rep_id' => $rep->id, 'status' => 'delivered',
            'workflow_status' => 'delivered', 'delivery_status' => 'delivered',
            'completed_at' => now()->subDays(40), 'shoot_ready_notified_at' => now()->subDays(40),
            'payment_status' => 'unpaid', 'total_quote' => 300, 'bypass_paywall' => false,
        ], $shootAttributes)));
        $invoice = Invoice::factory()->create(array_merge([
            'shoot_id' => $shoot->id, 'client_id' => $client->id, 'user_id' => $client->id,
            'role' => 'client', 'status' => 'sent', 'total' => 300, 'total_amount' => 300,
            'amount_paid' => 0, 'payment_required' => true,
        ], $invoiceAttributes));
        return [$rep, $client, $shoot, $invoice];
    }

    private function sender(): \Mockery\MockInterface
    {
        $sender = Mockery::mock(AutomationService::class);
        $this->app->instance(AutomationService::class, $sender);
        return $sender;
    }

    private function message(Shoot $shoot, string $status = 'SENT'): Message
    {
        return Message::withoutEvents(fn () => Message::create([
            'channel' => 'EMAIL', 'direction' => 'OUTBOUND', 'provider' => 'test',
            'from_address' => 'office@example.test', 'to_address' => 'client@example.test',
            'subject' => 'Reminder fixture', 'body_text' => 'Reminder fixture', 'status' => $status,
            'send_source' => 'AUTOMATION', 'related_shoot_id' => $shoot->id,
        ]));
    }

    public function test_overdue_action_selects_the_outstanding_client_invoice_and_explains_unavailable_rows(): void
    {
        [$rep, $client, $shoot, $invoice] = $this->fixture();
        Invoice::factory()->create(['shoot_id' => $shoot->id, 'client_id' => $client->id, 'status' => 'draft']);
        Invoice::factory()->create(['shoot_id' => $shoot->id, 'client_id' => $client->id, 'role' => 'photographer']);
        $this->actingAs($rep)->getJson('/api/dashboard/overdue-clients')->assertOk()
            ->assertJsonPath('data.0.shoots.0.invoiceId', $invoice->id)
            ->assertJsonPath('data.0.shoots.0.canSendReminder', true);
        $invoice->update(['status' => 'paid']);
        $this->getJson('/api/dashboard/overdue-clients')->assertOk()
            ->assertJsonPath('data.0.shoots.0.canSendReminder', false)
            ->assertJsonPath('data.0.shoots.0.invoiceId', null)
            ->assertJsonPath('data.0.shoots.0.reminderUnavailableReason', 'No outstanding issued client invoice is available.');
    }

    public function test_assigned_rep_sends_once_and_repeat_returns_the_existing_queued_reminder(): void
    {
        [$rep, , $shoot, $invoice] = $this->fixture();
        $message = $this->message($shoot, 'SCHEDULED');
        $this->sender()->shouldReceive('sendPaymentReminder')->once()->with(Mockery::on(fn ($item) => $item->id === $shoot->id))->andReturn($message);
        $url = '/api/salesrep/invoices/'.$invoice->id.'/send-reminder';
        $this->actingAs($rep)->postJson($url, ['shoot_id' => $shoot->id])->assertOk()
            ->assertJsonPath('message', 'Payment reminder queued for delivery.')->assertJsonPath('already_sent', false);
        $this->postJson($url, ['shoot_id' => $shoot->id])->assertOk()->assertJsonPath('already_sent', true);
        $this->assertDatabaseCount('payment_reminders', 1);
        $this->assertDatabaseCount('invoice_audit_events', 1);
        $this->getJson('/api/dashboard/overdue-clients')->assertOk()
            ->assertJsonPath('data.0.shoots.0.canSendReminder', false)
            ->assertJsonPath('data.0.shoots.0.reminderStatus', 'SCHEDULED');
    }

    public function test_rep_cannot_send_for_another_assignment_even_with_account_metadata_or_direct_invoice_url(): void
    {
        [$rep, , $shoot, $invoice] = $this->fixture();
        $other = User::factory()->create(['role' => 'salesRep']);
        $shoot->updateQuietly(['rep_id' => $other->id]);
        $this->sender()->shouldNotReceive('sendPaymentReminder');
        $this->actingAs($rep)->postJson('/api/salesrep/invoices/'.$invoice->id.'/send-reminder')->assertForbidden();
        $this->assertDatabaseCount('payment_reminders', 0);
    }

    public function test_account_assignment_fallback_is_allowed_and_explicit_permission_denial_is_enforced(): void
    {
        [$rep, , $shoot, $invoice] = $this->fixture([], ['rep_id' => null]);
        $this->sender()->shouldReceive('sendPaymentReminder')->once()->andReturn($this->message($shoot));
        $url = '/api/salesrep/invoices/'.$invoice->id.'/send-reminder';
        $this->actingAs($rep)->postJson($url)->assertOk();
        $rep->update(['permission_overrides' => ['allow' => [], 'deny' => ['accounting-view']]]);
        $this->actingAs($rep->fresh())->postJson($url)->assertForbidden();
    }

    public function test_consolidated_invoice_rejects_cross_rep_links_and_unrelated_explicit_targets(): void
    {
        [$rep, $client, $shoot, $invoice] = $this->fixture();
        $otherRep = User::factory()->create(['role' => 'salesRep']);
        $otherShoot = Shoot::withoutEvents(fn () => Shoot::factory()->create(['client_id' => $client->id, 'rep_id' => $otherRep->id]));
        $invoice->shoots()->attach($otherShoot->id);
        $this->sender()->shouldNotReceive('sendPaymentReminder');
        $url = '/api/salesrep/invoices/'.$invoice->id.'/send-reminder';
        $this->actingAs($rep)->postJson($url)->assertForbidden();
        $this->postJson($url, ['shoot_id' => $shoot->id])->assertForbidden();
        $this->postJson($url, ['shoot_id' => 999999])->assertUnprocessable();
    }

    public function test_existing_accounting_call_uses_primary_or_first_linked_shoot_for_same_client_and_rep(): void
    {
        [$rep, $client, $shoot, $invoice] = $this->fixture();
        $other = Shoot::withoutEvents(fn () => Shoot::factory()->create(['client_id' => $client->id, 'rep_id' => $rep->id]));
        $invoice->shoots()->attach([$other->id, $shoot->id]);
        $this->sender()->shouldReceive('sendPaymentReminder')->once()
            ->with(Mockery::on(fn ($item) => $item->id === $shoot->id))->andReturn($this->message($shoot));
        $url = '/api/salesrep/invoices/'.$invoice->id.'/send-reminder';
        $this->actingAs($rep)->postJson($url)->assertOk()->assertJsonPath('shoot_id', $shoot->id);
        // Legacy consolidated invoices may have only pivot links. Their order is stable.
        $invoice->update(['shoot_id' => null]);
        $this->postJson($url)->assertOk()->assertJsonPath('shoot_id', $shoot->id)->assertJsonPath('already_sent', true);
        $other->updateQuietly(['client_id' => User::factory()->create(['role' => 'client'])->id]);
        $this->postJson($url)->assertForbidden();
    }

    public function test_superadmin_can_choose_an_exact_shoot_from_a_consolidated_invoice(): void
    {
        [, $client, $shoot, $invoice] = $this->fixture();
        $other = Shoot::withoutEvents(fn () => Shoot::factory()->create(['client_id' => $client->id]));
        $invoice->shoots()->attach($other->id);
        $this->sender()->shouldReceive('sendPaymentReminder')->once()->with(Mockery::on(fn ($item) => $item->id === $shoot->id))->andReturn($this->message($shoot));
        $this->actingAs(User::factory()->create(['role' => 'superadmin']))
            ->postJson('/api/admin/invoices/'.$invoice->id.'/send-reminder', ['shoot_id' => $shoot->id])->assertOk();
    }

    public function test_paid_draft_void_nocharge_and_payout_invoices_never_dispatch(): void
    {
        $this->sender()->shouldNotReceive('sendPaymentReminder');
        foreach ([['status' => 'paid'], ['status' => 'draft'], ['status' => 'void'], ['payment_required' => false],
            ['document_type' => Invoice::DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT], ['role' => 'photographer']] as $attributes) {
            [$rep, , , $invoice] = $this->fixture($attributes);
            $this->actingAs($rep)->postJson('/api/salesrep/invoices/'.$invoice->id.'/send-reminder')->assertUnprocessable();
        }
        $this->assertDatabaseCount('payment_reminders', 0);
    }

    public function test_a_payment_since_list_load_and_a_delivery_hold_prevent_dispatch(): void
    {
        $this->sender()->shouldNotReceive('sendPaymentReminder');
        [$rep, , $shoot, $invoice] = $this->fixture();
        Payment::withoutEvents(fn () => Payment::factory()->create(['shoot_id' => $shoot->id, 'invoice_id' => $invoice->id, 'amount' => 300, 'status' => 'completed']));
        $this->actingAs($rep)->postJson('/api/salesrep/invoices/'.$invoice->id.'/send-reminder')->assertUnprocessable();
        [$rep, , , $invoice] = $this->fixture([], ['status' => 'hold_on']);
        $this->actingAs($rep)->postJson('/api/salesrep/invoices/'.$invoice->id.'/send-reminder')->assertUnprocessable();
    }

    public function test_in_progress_send_and_failed_provider_do_not_report_success(): void
    {
        [$rep, , $shoot, $invoice] = $this->fixture();
        $this->sender()->shouldReceive('sendPaymentReminder')->once()->andReturn($this->message($shoot, 'FAILED'));
        $lock = Cache::lock(InvoicePaymentReminderSupport::lockName((int) $shoot->id), InvoicePaymentReminderSupport::LOCK_SECONDS);
        $lock->get();
        $url = '/api/salesrep/invoices/'.$invoice->id.'/send-reminder';
        $this->actingAs($rep)->postJson($url)->assertStatus(409);
        $lock->release();
        $this->postJson($url)->assertUnprocessable();
        $this->assertDatabaseCount('payment_reminders', 0);
        $this->assertDatabaseCount('invoice_audit_events', 0);
    }

    public function test_manual_action_and_scheduled_worker_share_the_lock_and_one_daily_delivery(): void
    {
        [$rep, , $shoot, $invoice] = $this->fixture();
        // Yesterday's overdue row is sent today before the operator clicks.
        PaymentReminder::create(['shoot_id' => $shoot->id, 'scheduled_date' => now()->subDay()->toDateString(),
            'scheduled_at' => now()->subDay(), 'status' => PaymentReminder::STATUS_PENDING]);
        $message = $this->message($shoot);
        $sender = $this->sender();
        $sender->shouldReceive('shootPaymentIsComplete')->andReturn(false);
        $sender->shouldReceive('paymentReminderIsCurrent')->andReturn(true);
        $sender->shouldReceive('sendPaymentReminder')->once()->andReturnUsing(function () use ($rep, $invoice, $message) {
            $this->actingAs($rep)->postJson('/api/salesrep/invoices/'.$invoice->id.'/send-reminder')->assertStatus(409);
            return $message;
        });
        $workflow = Mockery::mock(AutomationWorkflowExecutor::class);
        $workflow->shouldReceive('resumeDueSteps')->twice();
        $messaging = Mockery::mock(MessagingService::class);
        (new DispatchScheduledMessages)->handle($messaging, $workflow, $sender);
        $this->postJson('/api/salesrep/invoices/'.$invoice->id.'/send-reminder')->assertOk()->assertJsonPath('already_sent', true);
        $backlog = PaymentReminder::create(['shoot_id' => $shoot->id, 'scheduled_date' => now()->subDays(2)->toDateString(),
            'scheduled_at' => now()->subDays(2), 'status' => PaymentReminder::STATUS_PENDING]);
        (new DispatchScheduledMessages)->handle($messaging, $workflow, $sender);
        $this->assertSame($message->id, $backlog->fresh()->message_id);
        $this->assertDatabaseCount('messages', 1);
    }
}
