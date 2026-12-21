<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Service;
use App\Models\Shoot;
use App\Models\ShootCompensation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PhotographerAccountingTest extends TestCase
{
    use RefreshDatabase;

    private const BATCH = '/api/admin/invoices/photographer-payments';

    private function invoice(User $person, array $changes = []): Invoice
    {
        return Invoice::factory()->create($changes + [
            'user_id' => $person->id, 'photographer_id' => $person->id,
            'client_id' => null, 'shoot_id' => null, 'role' => 'photographer',
            'status' => 'draft', 'approval_status' => 'accounts_approved',
            'billing_period_start' => '2026-09-27', 'billing_period_end' => '2026-10-03',
            'period_start' => '2026-09-27', 'period_end' => '2026-10-03',
            'total_amount' => 100, 'amount_paid' => 0, 'is_paid' => false,
            'subtotal' => 100, 'tax' => 0, 'total' => 100, 'payment_required' => true,
        ]);
    }

    private function payload(Invoice ...$invoices): array
    {
        return ['paid_at' => '2026-01-01', 'payment_method' => 'ach', 'reference' => 'Transfer 123',
            'invoices' => array_map(fn ($i) => [
                'id' => $i->id, 'photographer_id' => $i->photographer_id,
                'revision' => (int) $i->payout_revision, 'amount_cents' => 10000,
            ], $invoices)];
    }

    private function line(Invoice $invoice, string $date, float $amount, ?Shoot $shoot = null): void
    {
        $invoice->items()->create([
            'type' => 'charge', 'quantity' => 1, 'description' => 'Shoot', 'shoot_id' => $shoot?->id,
            'unit_amount' => $amount, 'total_amount' => $amount, 'recorded_at' => $date,
        ]);
    }

    public function test_approved_only_settlement_is_idempotent_and_does_not_touch_clients(): void
    {
        $admin = User::factory()->admin()->create();
        $person = User::factory()->photographer()->create();
        $shoot = Shoot::factory()->create(['photographer_id' => $person->id]);
        $first = $this->invoice($person);
        $first->shoots()->attach($shoot);
        $other = $this->invoice(User::factory()->photographer()->create(), ['approval_status' => 'approved']);
        $unapproved = $this->invoice($person, ['approval_status' => 'pending_approval']);
        $partial = $this->invoice($person, ['amount_paid' => 10]);
        $client = $this->invoice($person, ['role' => 'client']);
        $stale = $this->invoice($person);
        $payload = $this->payload($first, $other, $unapproved, $partial, $client, $stale);
        $stale->increment('payout_revision');

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/invoices/review-queue?role=photographer&approval_status=approved_unpaid')
            ->assertOk()->assertJsonPath('total', 3)->assertJsonPath('data.0.bulk_payable', true);
        $this->postJson(self::BATCH, $payload + ['amount_paid' => 1])
            ->assertOk()->assertJsonPath('results.0.status', 'paid')->assertJsonPath('results.1.status', 'paid')
            ->assertJsonPath('results.2.status', 'skipped')->assertJsonPath('results.3.status', 'skipped')
            ->assertJsonPath('results.4.status', 'skipped')->assertJsonPath('results.5.status', 'skipped');
        $this->assertSame('100.00', $first->fresh()->amount_paid);
        $this->assertSame('2026-01-01', $first->fresh()->paid_at->setTimezone('America/New_York')->toDateString());
        $this->assertSame('Transfer 123', $first->fresh()->payment_details['notes']);
        $this->assertSame($first->id, $shoot->fresh()->photographer_paid_invoice_id);
        $this->assertSame(0, $shoot->payments()->count());
        $this->assertFalse($client->fresh()->is_paid);
        $this->assertSame('10.00', $partial->fresh()->amount_paid);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson(self::BATCH, $payload)->assertOk()->assertJsonPath('results.0.reason', 'Already paid.');
        $this->postJson("/api/admin/invoices/{$first->id}/mark-paid", ['payment_method' => 'cash'])->assertConflict();
        $this->assertSame(1, $first->auditEvents()->where('event', 'paid')->where('actor_id', $admin->id)->count());
        $this->assertSame(1, $first->auditEvents()->where('event', 'paid')->count());
        $this->getJson('/api/admin/invoices/review-queue?approval_status=approved_unpaid')->assertJsonPath('total', 1);
    }

    public function test_batch_validation_and_scope(): void
    {
        $person = User::factory()->photographer()->create();
        $invoice = $this->invoice($person);
        Sanctum::actingAs($person);
        $this->postJson(self::BATCH, $this->payload($invoice))->assertForbidden();
        $this->getJson('/api/admin/invoices/photographer-earnings')->assertForbidden();
        Sanctum::actingAs(User::factory()->admin()->create([
            'permission_overrides' => ['allow' => [], 'deny' => ['payments-mark-paid']],
        ]));
        $this->postJson(self::BATCH, $this->payload($invoice))->assertForbidden();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson(self::BATCH, $this->payload($invoice, $invoice))->assertUnprocessable();
        $this->postJson(self::BATCH, ['paid_at' => '2099-12-31'] + $this->payload($invoice))->assertUnprocessable();
        $this->postJson(self::BATCH, ['payment_method' => 'check', 'reference' => ''] + $this->payload($invoice))->assertUnprocessable();
        $payload = $this->payload($invoice);
        $payload['invoices'][0]['amount_cents']++;
        $this->postJson(self::BATCH, $payload)->assertJsonPath('results.0.status', 'skipped');
        $this->assertFalse($invoice->fresh()->is_paid);
    }

    public function test_stale_payee_and_prior_payment_evidence_cannot_be_overwritten(): void
    {
        $person = User::factory()->photographer()->create();
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $moved = $this->invoice($person);
        $legacy = $this->invoice($person);
        $history = $this->invoice($person);
        $header = $this->invoice($person);
        $negative = $this->invoice($person, ['total' => -100, 'total_amount' => -100]);
        $partial = $this->invoice($person);
        $payload = $this->payload($moved, $legacy, $history, $header, $negative, $partial);
        $moved->update(['photographer_id' => User::factory()->photographer()->create()->id]);
        $legacy->items()->create(['type' => 'payment', 'quantity' => 1, 'description' => 'Earlier payment',
            'unit_amount' => 40, 'total_amount' => 40, 'recorded_at' => '2026-01-01']);
        $history->recordAuditEvent('paid', $admin, 'Imported paid marker.');
        $header->forceFill(['payments_total' => 40])->save();
        $this->postJson("/api/admin/invoices/{$partial->id}/mark-paid", [
            'amount_paid' => 40, 'payment_method' => 'cash', 'paid_at' => '2026-01-01',
        ])->assertOk();
        $response = $this->postJson(self::BATCH, $payload)->assertOk()->assertJsonCount(6, 'results');
        $this->assertSame(['skipped'], collect($response->json('results'))->pluck('status')->unique()->values()->all());
        $this->assertSame('40.00', $partial->fresh()->amount_paid);
        $this->getJson('/api/admin/invoices/review-queue?approval_status=approved_unpaid')->assertJsonPath('total', 1);
        $this->assertSame(0, Invoice::where('is_paid', true)->count());
    }

    public function test_date_only_work_and_utc_adjustments_cross_local_year_without_duplication(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 07:00:00 UTC'));
        $person = User::factory()->photographer()->create();
        Sanctum::actingAs($person);
        $invoice = $this->invoice($person);
        $this->line($invoice, '2027-01-01', 60);
        $this->line($invoice, '2026-12-31', 40);
        $shoot = Shoot::factory()->create(['shoot_type' => Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT]);
        $compensation = fn ($scope, $timestamp, $value) => ShootCompensation::create([
            'scope_key' => $scope, 'shoot_id' => $shoot->id, 'recipient_user_id' => $person->id,
            'recipient_type' => 'photographer', 'mode' => 'custom', 'policy_version' => 'test',
            'reason_code' => 'test', 'amount' => $value, 'earned_at' => $timestamp,
        ]);
        $evening = $compensation('evening', '2027-01-01 04:59:59', 30);
        $compensation('midnight', '2027-01-01 05:00:00', -5);
        $removed = $compensation('removed', '2027-01-01 05:30:00', 1000);
        DB::table('payout_work_allocations')->insert([
            'role' => 'photographer', 'recipient_id' => $person->id, 'invoice_id' => $invoice->id,
            'work_key' => 'compensation:'.$removed->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $path = '/api/photographer/invoices/earnings';
        $this->getJson($path)->assertOk()->assertJsonPath('starts.week', '2026-12-27')
            ->assertJsonPath('periods.week.total_cents', 12500)->assertJsonPath('periods.year.total_cents', 5500)
            ->assertJsonPath('periods.week.provisional_cents', 2500);
        $invoice->items()->create(['type' => 'charge', 'quantity' => 1, 'description' => 'Reviewed adjustment',
            'shoot_id' => $shoot->id, 'shoot_compensation_id' => $evening->id, 'recorded_at' => $evening->earned_at,
            'unit_amount' => 32, 'total_amount' => 32]);
        $this->getJson($path)->assertOk()->assertJsonPath('periods.week.total_cents', 12700)
            ->assertJsonPath('periods.year.total_cents', 5500)->assertJsonPath('periods.week.provisional_cents', -500);
    }

    public function test_work_dates_cross_calendar_boundaries_and_self_cannot_choose_another_payee(): void
    {
        $this->travelTo(Carbon::parse('2026-10-05 02:00:00 UTC')); // Sunday in New York.
        $person = User::factory()->photographer()->create();
        $other = User::factory()->photographer()->create();
        $invoice = $this->invoice($person);
        $this->line($invoice, '2026-09-30', 35);
        $this->line($invoice, '2026-10-01', 65);
        $this->line($invoice, '2026-10-05', 900);
        $this->line($this->invoice($person, ['status' => 'paid', 'is_paid' => true]), '2026-10-04', 100);
        $this->line($this->invoice($other), '2026-10-04', 100);
        $service = Service::factory()->create(['photographer_pay' => 25, 'photographer_pay_type' => Service::PAY_TYPE_FIXED]);
        $shoot = Shoot::factory()->create([
            'photographer_id' => $person->id, 'scheduled_date' => '2026-10-03',
            'completed_at' => '2026-10-04 09:00:00', 'workflow_status' => Shoot::WORKFLOW_COMPLETED,
        ]);
        $shoot->services()->attach($service, ['photographer_id' => $person->id, 'price' => 50, 'quantity' => 1, 'photographer_pay' => 25]);

        Sanctum::actingAs($person);
        $this->getJson('/api/photographer/invoices/earnings?photographer_id='.$other->id)
            ->assertOk()->assertJsonPath('through', '2026-10-04')->assertJsonPath('photographers', [])
            ->assertJsonPath('periods.week.total_cents', 10000)->assertJsonPath('periods.week.paid_cents', 10000)
            ->assertJsonPath('periods.month.total_cents', 19000)->assertJsonPath('periods.quarter.total_cents', 19000)
            ->assertJsonPath('periods.year.total_cents', 22500)->assertJsonPath('periods.year.provisional_cents', 2500);
        $this->line($invoice, '2026-10-03', 30, $shoot);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->getJson('/api/admin/invoices/photographer-earnings')->assertOk()
            ->assertJsonCount(2, 'photographers')->assertJsonPath('periods.year.total_cents', 33000)
            ->assertJsonPath('periods.year.provisional_cents', 0);
        $this->assertDatabaseCount('invoices', 3);
    }
}
