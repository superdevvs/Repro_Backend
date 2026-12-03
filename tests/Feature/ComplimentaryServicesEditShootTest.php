<?php

namespace Tests\Feature;

use App\Jobs\CreateCubiCasaOrderJob;
use App\Jobs\ProcessCreatedShootSideEffectsJob;
use App\Jobs\SyncShootIguideJob;
use App\Models\CompReshootItem;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentServiceAllocation;
use App\Models\Service;
use App\Models\Shoot;
use App\Models\ShootCompensation;
use App\Models\ShootService;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ComplimentaryServicesEditShootTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $client;

    private User $photographer;

    private User $salesRep;

    private Service $service;

    private Shoot $sourceShoot;

    private ShootService $sourceItem;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $this->admin = User::factory()->admin()->create();
        $this->client = User::factory()->create(['role' => 'client']);
        $this->photographer = User::factory()->photographer()->create();
        $this->salesRep = User::factory()->create([
            'role' => 'salesRep',
            'metadata' => ['repDetails' => ['commissionPercentage' => 10]],
        ]);
        $this->service = Service::factory()->create([
            'name' => 'Photography',
            'price' => 250,
            'pricing_type' => 'fixed',
            'photographer_pay' => 75,
            'photographer_pay_type' => Service::PAY_TYPE_FIXED,
            'exclude_from_sales_commission' => false,
        ]);
        $this->photographer->update(['metadata' => array_replace($this->photographer->metadata ?? [], ['specialties' => [(string) $this->service->id]])]);
        $this->sourceShoot = Shoot::factory()->create([
            'client_id' => $this->client->id,
            'rep_id' => $this->salesRep->id,
            'photographer_id' => $this->photographer->id,
            'service_id' => $this->service->id,
            'base_quote' => 250,
            'tax_amount' => 0,
            'total_quote' => 250,
            'state' => 'FL',
            'tax_region' => 'none',
            'property_details' => ['sqft' => 2400],
            'shoot_type' => Shoot::SHOOT_TYPE_STANDARD,
            'status' => Shoot::STATUS_SCHEDULED,
            'workflow_status' => Shoot::STATUS_SCHEDULED,
            'company_notes' => 'Before edit',
        ]);
        $this->sourceItem = ShootService::create([
            'shoot_id' => $this->sourceShoot->id,
            'service_id' => $this->service->id,
            'photographer_id' => $this->photographer->id,
            'price' => 250,
            'quantity' => 1,
            'photographer_pay' => 75,
            'workflow_status' => ShootService::WORKFLOW_DELIVERED,
            'delivery_status' => ShootService::DELIVERY_DELIVERED,
            'is_deliverable' => true,
        ]);

        Sanctum::actingAs($this->admin);
    }

    public static function payToggleChoices(): array
    {
        return [
            'neither recipient paid' => [false, false, ShootCompensation::MODE_NONE, ShootCompensation::MODE_NONE, 0.0, 0.0],
            'photographer only' => [true, false, ShootCompensation::MODE_STANDARD, ShootCompensation::MODE_NONE, 75.0, 0.0],
            'sales rep only' => [false, true, ShootCompensation::MODE_NONE, ShootCompensation::MODE_STANDARD, 0.0, 25.0],
            'both recipients paid' => [true, true, ShootCompensation::MODE_STANDARD, ShootCompensation::MODE_STANDARD, 75.0, 25.0],
        ];
    }

    public static function paidReturnVisitPayChoices(): array
    {
        return [
            'neither recipient paid' => [false, false, 0.0],
            'photographer only' => [true, false, 75.0],
            'sales rep only' => [false, true, 0.0],
            'both recipients paid' => [true, true, 75.0],
        ];
    }

    #[DataProvider('payToggleChoices')]
    public function test_admin_can_add_comp_services_from_edit_with_independent_pay_toggles(
        bool $payPhotographer,
        bool $paySalesRep,
        string $photographerMode,
        string $salesRepMode,
        float $photographerAmount,
        float $salesRepAmount,
    ): void {
        $response = $this->patchJson(
            "/api/shoots/{$this->sourceShoot->id}",
            $this->payload($payPhotographer, $paySalesRep, [
                'company_notes' => 'Saved with comp services',
            ])
        );

        $response->assertOk()
            ->assertJsonPath('data.company_notes', 'Saved with comp services')
            ->assertJsonPath('data.created_complimentary_reshoot.shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)
            ->assertJsonPath('data.created_complimentary_reshoot.reshoot_of_shoot_id', $this->sourceShoot->id)
            ->assertJsonPath('data.created_complimentary_reshoot.client_charge_total', 0)
            ->assertJsonPath('data.created_complimentary_reshoot.replayed', false)
            ->assertJsonPath('data.reshoot_summary.complimentary_count', 1);

        $childId = (int) $response->json('data.created_complimentary_reshoot.id');
        $child = Shoot::findOrFail($childId);
        $childItem = $child->serviceItems()->firstOrFail();

        $this->assertSame(Shoot::SHOOT_TYPE_STANDARD, $this->sourceShoot->fresh()->shoot_type);
        $this->assertSame(250.0, (float) $this->sourceShoot->fresh()->total_quote);
        $this->assertSame(1, $this->sourceShoot->serviceItems()->count());
        $this->assertSame(250.0, (float) $this->sourceItem->fresh()->price);
        $this->assertSame(0.0, (float) $child->base_quote);
        $this->assertSame(0.0, (float) $child->tax_amount);
        $this->assertSame(0.0, (float) $child->total_quote);
        $this->assertSame(0.0, (float) $childItem->price);
        $this->assertSame(250.0, (float) $childItem->nominal_value_snapshot);
        $this->assertSame(0.0, (float) $childItem->photographer_pay);
        $this->assertSame($this->service->id, $childItem->service_id);

        $this->assertDatabaseHas('comp_reshoot_items', [
            'shoot_id' => $child->id,
            'shoot_service_id' => $childItem->id,
            'source_shoot_service_id' => $this->sourceItem->id,
            'reason_code' => 'company_error',
            'reason_note' => 'Return visit approved from Edit Shoot.',
        ]);
        $this->assertDatabaseHas('shoot_compensations', [
            'shoot_id' => $child->id,
            'shoot_service_id' => $childItem->id,
            'recipient_type' => ShootCompensation::RECIPIENT_PHOTOGRAPHER,
            'mode' => $photographerMode,
            'amount' => $photographerAmount,
        ]);
        $this->assertDatabaseHas('shoot_compensations', [
            'shoot_id' => $child->id,
            'shoot_service_id' => null,
            'recipient_type' => ShootCompensation::RECIPIENT_SALES_REP,
            'mode' => $salesRepMode,
            'amount' => $salesRepAmount,
        ]);
        $this->assertDatabaseHas('invoices', [
            'shoot_id' => $child->id,
            'document_type' => Invoice::DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT,
            'payment_required' => false,
            'total_amount' => 0,
        ]);
        $this->assertDatabaseHas('user_activity_logs', [
            'actor_user_id' => $this->admin->id,
            'target_id' => $child->id,
            'event_type' => 'complimentary_reshoot.created',
        ]);
    }

    #[DataProvider('paidReturnVisitPayChoices')]
    public function test_client_pay_creates_standard_additional_work_with_independent_staff_pay(
        bool $payPhotographer,
        bool $paySalesRep,
        float $photographerPay,
    ): void {
        $payload = $this->payload($payPhotographer, $paySalesRep);
        $payload['complimentary_service_options']['client_pays'] = true;

        $response = $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload);

        $response->assertOk()
            ->assertJsonPath('data.created_return_visit.shoot_type', Shoot::SHOOT_TYPE_STANDARD)
            ->assertJsonPath('data.created_return_visit.reshoot_classification', 'additional_work')
            ->assertJsonPath('data.created_return_visit.reshoot_of_shoot_id', $this->sourceShoot->id)
            ->assertJsonPath('data.created_return_visit.root_shoot_id', $this->sourceShoot->id)
            ->assertJsonPath('data.created_return_visit.client_charge_total', 250)
            ->assertJsonPath('data.created_return_visit.payment_required', true)
            ->assertJsonPath('data.created_return_visit.replayed', false)
            ->assertJsonPath('data.created_additional_work.client_charge_total', 250)
            ->assertJsonPath('data.reshoot_summary.additional_work_count', 1);

        $childId = (int) $response->json('data.created_return_visit.id');
        $child = Shoot::findOrFail($childId);
        $childItem = $child->serviceItems()->firstOrFail();

        $this->assertSame(Shoot::SHOOT_TYPE_STANDARD, $child->shoot_type);
        $this->assertSame($this->sourceShoot->id, $child->reshoot_of_shoot_id);
        $this->assertSame($this->sourceShoot->id, $child->root_shoot_id);
        $this->assertSame(250.0, (float) $child->base_quote);
        $this->assertSame(0.0, (float) $child->tax_amount);
        $this->assertSame(250.0, (float) $child->total_quote);
        $this->assertSame('unpaid', $child->payment_status);
        $this->assertFalse((bool) $child->bypass_paywall);
        $this->assertSame($paySalesRep, (bool) $child->sales_rep_pay_enabled);
        $this->assertSame($this->salesRep->id, $child->rep_id, 'The inherited rep remains attached even when rep pay is off.');
        $this->assertSame(250.0, (float) $childItem->price);
        $this->assertSame($photographerPay, (float) $childItem->photographer_pay);

        $this->assertDatabaseHas('invoices', [
            'shoot_id' => $child->id,
            'role' => Invoice::ROLE_CLIENT,
            'document_type' => Invoice::DOCUMENT_TYPE_INVOICE,
            'payment_required' => true,
            'total_amount' => 250,
            'amount_paid' => 0,
            'is_paid' => false,
        ]);
        $this->assertDatabaseMissing('shoot_compensations', ['shoot_id' => $child->id]);
        $this->assertDatabaseMissing('comp_reshoot_items', ['shoot_id' => $child->id]);
        $this->assertDatabaseHas('user_activity_logs', [
            'actor_user_id' => $this->admin->id,
            'target_id' => $child->id,
            'event_type' => 'additional_work.created',
        ]);
        Queue::assertPushed(ProcessCreatedShootSideEffectsJob::class, fn ($job) => (int) $job->shootId === $child->id
        );

        $this->assertSame(250.0, (float) $this->sourceShoot->fresh()->total_quote);
        $this->assertSame(250.0, (float) $this->sourceItem->fresh()->price);
    }

    public function test_client_pay_uses_server_catalog_price_and_is_idempotent(): void
    {
        $this->service->update(['price' => 325]);
        $payload = $this->payload(true, true);
        $payload['complimentary_service_options']['client_pays'] = true;
        // Unknown client pricing input is deliberately ignored by the validated
        // Edit Shoot return-visit contract.
        $payload['complimentary_service_options']['service_items'][0]['price'] = 1;

        $first = $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.created_return_visit.client_charge_total', 325)
            ->assertJsonPath('data.created_return_visit.replayed', false);
        $childId = (int) $first->json('data.created_return_visit.id');

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.created_return_visit.id', $childId)
            ->assertJsonPath('data.created_return_visit.client_charge_total', 325)
            ->assertJsonPath('data.created_return_visit.replayed', true);

        $this->assertSame(1, Shoot::query()
            ->where('reshoot_of_shoot_id', $this->sourceShoot->id)
            ->where('shoot_type', Shoot::SHOOT_TYPE_STANDARD)
            ->count());
        $this->assertSame(1, Invoice::query()
            ->where('shoot_id', $childId)
            ->where('role', Invoice::ROLE_CLIENT)
            ->count());
        $this->assertSame(325.0, (float) Shoot::findOrFail($childId)->serviceItems()->firstOrFail()->price);
        $this->assertSame(1, \App\Models\UserActivityLog::query()
            ->where('event_type', 'additional_work.created')
            ->where('target_id', $childId)
            ->count());
    }

    public function test_client_pay_uses_service_item_schedule_as_the_shoot_schedule(): void
    {
        $payload = $this->payload(true, false);
        $payload['complimentary_service_options']['client_pays'] = true;
        unset($payload['complimentary_service_options']['scheduled_at']);
        $payload['complimentary_service_options']['service_items'][0]['scheduled_at'] = '2026-09-16 11:15:00';

        $response = $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.created_return_visit.scheduled_at', '2026-09-16T11:15:00+00:00');

        $child = Shoot::findOrFail((int) $response->json('data.created_return_visit.id'));
        $this->assertSame('2026-09-16 11:15:00', $child->scheduled_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-16 11:15:00', $child->serviceItems()->firstOrFail()->scheduled_at?->format('Y-m-d H:i:s'));
    }

    public function test_client_paid_floor_plan_dispatches_normal_booking_provider_jobs(): void
    {
        $this->service->update(['name' => '2D Floor Plan', 'category_id' => \App\Models\Category::firstOrCreate(['name' => 'Floor Plans'])->id]);
        $payload = $this->payload(true, true);
        $payload['complimentary_service_options']['client_pays'] = true;

        $response = $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)->assertOk();
        $childId = (int) $response->json('data.created_return_visit.id');

        Queue::assertPushed(ProcessCreatedShootSideEffectsJob::class, fn ($job) => (int) $job->shootId === $childId
                && $job->treatAsClientRequest === false
                && $job->isImmediatelyScheduled === true
        );
        Queue::assertPushed(CreateCubiCasaOrderJob::class, fn ($job) => (int) $job->shootId === $childId && $job->source === 'booking'
        );
        Queue::assertPushed(SyncShootIguideJob::class, fn ($job) => (int) $job->shootId === $childId);
    }

    public function test_reusing_a_return_visit_key_with_a_different_client_pay_mode_is_rejected(): void
    {
        $payload = $this->payload(false, false);

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)->assertOk();
        $payload['complimentary_service_options']['client_pays'] = true;

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertStatus(409)
            ->assertJsonPath('message', 'This Idempotency-Key was already used for a different return-visit request.');

        $this->assertSame(1, Shoot::query()->where('reshoot_of_shoot_id', $this->sourceShoot->id)->count());
    }

    public function test_reusing_a_paid_return_visit_key_for_a_free_comp_is_rejected(): void
    {
        $payload = $this->payload(false, false);
        $payload['complimentary_service_options']['client_pays'] = true;

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)->assertOk();
        $payload['complimentary_service_options']['client_pays'] = false;

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertStatus(409)
            ->assertJsonPath('message', 'This Idempotency-Key was already used for a different reshoot request.');

        $this->assertSame(1, Shoot::query()
            ->where('reshoot_of_shoot_id', $this->sourceShoot->id)
            ->where('shoot_type', Shoot::SHOOT_TYPE_STANDARD)
            ->count());
        $this->assertSame(0, Shoot::query()
            ->where('reshoot_of_shoot_id', $this->sourceShoot->id)
            ->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)
            ->count());
    }

    #[DataProvider('paidReturnVisitPayChoices')]
    public function test_paid_return_visit_payout_generation_honors_both_staff_toggles(
        bool $payPhotographer,
        bool $paySalesRep,
        float $photographerPay,
    ): void {
        $payload = $this->payload($payPhotographer, $paySalesRep);
        $payload['complimentary_service_options']['client_pays'] = true;

        $response = $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)->assertOk();
        $child = Shoot::findOrFail((int) $response->json('data.created_return_visit.id'));
        $childItem = $child->serviceItems()->firstOrFail();
        $earnedAt = \Carbon\Carbon::parse('2026-09-15 14:00:00');

        // Keep the original booking outside this focused payout period.
        $this->sourceShoot->update(['scheduled_date' => '2025-01-01']);
        $childItem->update([
            'workflow_status' => ShootService::WORKFLOW_DELIVERED,
            'delivery_status' => ShootService::DELIVERY_DELIVERED,
            'delivered_at' => $earnedAt,
        ]);
        $child->update([
            'status' => Shoot::STATUS_DELIVERED,
            'workflow_status' => Shoot::STATUS_DELIVERED,
            'scheduled_date' => $earnedAt->toDateString(),
            'completed_at' => $earnedAt,
            'admin_verified_at' => $earnedAt,
        ]);

        $invoiceService = app(InvoiceService::class);
        $invoiceService->generateForPeriod($earnedAt->copy()->startOfDay(), $earnedAt->copy()->endOfDay());
        $invoiceService->generateSalesRepInvoicesForPeriod($earnedAt->copy()->startOfDay(), $earnedAt->copy()->endOfDay());
        // Re-running the same payout windows must reuse the existing invoices
        // and line items rather than paying either recipient twice.
        $invoiceService->generateForPeriod($earnedAt->copy()->startOfDay(), $earnedAt->copy()->endOfDay());
        $invoiceService->generateSalesRepInvoicesForPeriod($earnedAt->copy()->startOfDay(), $earnedAt->copy()->endOfDay());

        $photographerInvoice = Invoice::query()
            ->where('photographer_id', $this->photographer->id)
            ->where('role', Invoice::ROLE_PHOTOGRAPHER)
            ->first();
        $repInvoice = Invoice::query()
            ->where('sales_rep_id', $this->salesRep->id)
            ->whereNull('photographer_id')
            ->first();

        $this->assertSame($payPhotographer, $photographerInvoice !== null);
        if ($photographerInvoice) {
            $this->assertSame($photographerPay, (float) $photographerInvoice->total_amount);
            $this->assertSame(1, $photographerInvoice->items()->count());
        }
        $this->assertSame($paySalesRep, $repInvoice !== null);
        if ($repInvoice) {
            $this->assertSame(25.0, (float) $repInvoice->total_amount);
            $this->assertSame(1, $repInvoice->items()->count());
        }
        $this->assertSame($payPhotographer ? 1 : 0, Invoice::query()
            ->where('photographer_id', $this->photographer->id)
            ->where('role', Invoice::ROLE_PHOTOGRAPHER)
            ->count());
        $this->assertSame($paySalesRep ? 1 : 0, Invoice::query()
            ->where('sales_rep_id', $this->salesRep->id)
            ->whereNull('photographer_id')
            ->count());
    }

    public function test_edit_comp_mode_is_admin_only(): void
    {
        $editingManager = User::factory()->create(['role' => 'editing_manager']);
        Sanctum::actingAs($editingManager);

        $this->patchJson(
            "/api/shoots/{$this->sourceShoot->id}",
            $this->payload(false, false)
        )->assertForbidden()
            ->assertJsonPath('message', 'Only Admin and Super Admin can add complimentary services.');

        $this->assertSame(0, Shoot::query()->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)->count());
    }

    public function test_other_reason_requires_a_note(): void
    {
        $payload = $this->payload(false, false);
        $payload['complimentary_service_options']['reason_code'] = 'other';
        unset($payload['complimentary_service_options']['reason_note']);

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('complimentary_service_options.reason_note');

        $this->assertSame(0, Shoot::query()->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)->count());
    }

    public function test_comp_options_reject_post_transaction_status_mutations(): void
    {
        $originalStatus = $this->sourceShoot->status;
        $payload = $this->payload(false, false, [
            'status' => Shoot::STATUS_DELIVERED,
        ]);

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('complimentary_service_options');

        $this->assertSame($originalStatus, $this->sourceShoot->fresh()->status);
        $this->assertSame(0, Shoot::query()->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)->count());
    }

    public function test_foreign_source_item_rejects_and_rolls_back_ordinary_edits(): void
    {
        $otherShoot = Shoot::factory()->create([
            'client_id' => $this->client->id,
            'photographer_id' => $this->photographer->id,
        ]);
        $otherService = Service::factory()->create();
        $foreignItem = ShootService::create([
            'shoot_id' => $otherShoot->id,
            'service_id' => $otherService->id,
            'photographer_id' => $this->photographer->id,
            'price' => 100,
            'quantity' => 1,
        ]);
        $payload = $this->payload(false, false, [
            'company_notes' => 'This must roll back',
        ]);
        $payload['complimentary_service_options']['service_items'][0] = [
            'source_shoot_service_id' => $foreignItem->id,
            'service_id' => $otherService->id,
            'photographer_id' => $this->photographer->id,
        ];

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertSame('Before edit', $this->sourceShoot->fresh()->company_notes);
        $this->assertSame(0, Shoot::query()->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)->count());
        $this->assertSame(0, CompReshootItem::query()->count());
    }

    public function test_unavailable_comp_schedule_rejects_and_rolls_back_ordinary_edits(): void
    {
        $payload = $this->payload(false, false, [
            'company_notes' => 'This must also roll back',
        ]);
        // With no configured slots, the canonical backend fallback window is
        // 09:00-18:00. This must be rejected even for an admin.
        $payload['complimentary_service_options']['scheduled_at'] = '2026-09-15 20:30:00';

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('complimentary_service_options.service_items.0.scheduled_at');

        $this->assertSame('Before edit', $this->sourceShoot->fresh()->company_notes);
        $this->assertSame(0, Shoot::query()->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)->count());
        $this->assertSame(0, CompReshootItem::query()->count());
    }

    public function test_conflicting_comp_schedule_rejects_and_rolls_back_ordinary_edits(): void
    {
        $blockingShoot = Shoot::factory()->create([
            'client_id' => $this->client->id,
            'photographer_id' => $this->photographer->id,
            'service_id' => $this->service->id,
            'scheduled_at' => '2026-09-15 10:30:00',
            'scheduled_date' => '2026-09-15',
            'time' => '10:30',
            'status' => Shoot::STATUS_SCHEDULED,
            'workflow_status' => Shoot::STATUS_SCHEDULED,
        ]);
        ShootService::create([
            'shoot_id' => $blockingShoot->id,
            'service_id' => $this->service->id,
            'photographer_id' => $this->photographer->id,
            'price' => 250,
            'quantity' => 1,
            'scheduled_at' => '2026-09-15 10:30:00',
            'workflow_status' => ShootService::WORKFLOW_SCHEDULED,
        ]);
        $payload = $this->payload(false, false, [
            'company_notes' => 'Conflict must roll this back',
        ]);

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('complimentary_service_options.service_items.0.scheduled_at');

        $this->assertSame('Before edit', $this->sourceShoot->fresh()->company_notes);
        $this->assertSame(0, Shoot::query()->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)->count());
        $this->assertSame(0, CompReshootItem::query()->count());
    }

    public function test_patch_retry_with_same_idempotency_key_does_not_duplicate_child_or_audit(): void
    {
        $payload = $this->payload(true, true);

        $first = $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.created_complimentary_reshoot.replayed', false);
        $childId = (int) $first->json('data.created_complimentary_reshoot.id');

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.created_complimentary_reshoot.id', $childId)
            ->assertJsonPath('data.created_complimentary_reshoot.replayed', true);

        $this->assertSame(1, Shoot::query()->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)->count());
        $this->assertSame(1, Invoice::query()->where('shoot_id', $childId)->count());
        $this->assertSame(1, \App\Models\UserActivityLog::query()
            ->where('event_type', 'complimentary_reshoot.created')
            ->where('target_id', $childId)
            ->count());
    }

    public function test_comp_edit_keeps_the_paid_source_service_invoice_and_allocation_intact(): void
    {
        $sourceInvoice = app(InvoiceService::class)->generateForShoot($this->sourceShoot);
        $payment = Payment::factory()->create([
            'shoot_id' => $this->sourceShoot->id,
            'invoice_id' => $sourceInvoice->id,
            'amount' => 250,
            'status' => Payment::STATUS_COMPLETED,
        ]);
        $allocation = PaymentServiceAllocation::create([
            'payment_id' => $payment->id,
            'shoot_service_id' => $this->sourceItem->id,
            'amount' => 250,
        ]);
        $sourceInvoiceState = $sourceInvoice->fresh()->only([
            'id', 'shoot_id', 'total_amount', 'subtotal', 'tax', 'total',
        ]);

        $payload = $this->payload(false, false, [
            // The editor may still submit unchanged non-service fields. The
            // paid service set itself is deliberately absent in Comp Mode.
            'client_id' => $this->client->id,
            'photographer_id' => $this->photographer->id,
            'state' => $this->sourceShoot->state,
            'property_details' => $this->sourceShoot->property_details,
        ]);

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertOk()
            ->assertJsonPath('data.created_complimentary_reshoot.client_charge_total', 0);

        $this->assertSame(250.0, (float) $this->sourceShoot->fresh()->total_quote);
        $this->assertSame(250.0, (float) $this->sourceItem->fresh()->price);
        $this->assertSame(75.0, (float) $this->sourceItem->fresh()->photographer_pay);
        $this->assertSame($sourceInvoiceState, $sourceInvoice->fresh()->only(array_keys($sourceInvoiceState)));
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'shoot_id' => $this->sourceShoot->id,
            'invoice_id' => $sourceInvoice->id,
            'amount' => 250,
            'status' => Payment::STATUS_COMPLETED,
        ]);
        $this->assertDatabaseHas('payment_service_allocations', [
            'id' => $allocation->id,
            'payment_id' => $payment->id,
            'shoot_service_id' => $this->sourceItem->id,
            'amount' => 250,
        ]);
    }

    public function test_comp_edit_rejects_mixing_standard_service_changes_into_the_same_save(): void
    {
        $payload = $this->payload(false, false);
        $payload['services'] = [[
            'id' => $this->service->id,
            'price' => 250,
        ]];

        $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('complimentary_service_options');

        $this->assertSame(250.0, (float) $this->sourceShoot->fresh()->total_quote);
        $this->assertSame(250.0, (float) $this->sourceItem->fresh()->price);
        $this->assertSame(0, Shoot::query()
            ->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)
            ->count());
    }

    public function test_outer_write_retry_returns_only_the_committed_return_visit(): void
    {
        // Exercise the production outer transaction, not RefreshDatabase's
        // savepoint: Laravel intentionally handles nested deadlocks differently.
        \Illuminate\Support\Facades\DB::commit();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
        $attempts = 0;
        \Illuminate\Support\Facades\Event::listen('eloquent.creating: '.\App\Models\UserActivityLog::class, function ($log) use (&$attempts) {
            if ($log->event_type === 'complimentary_reshoot.created' && ($log->metadata['entry_point'] ?? null) === 'edit_shoot') {
                if (++$attempts === 1) {
                    throw new \RuntimeException('database is locked');
                }
            }
        });
        $payload = $this->payload(false, false, ['company_notes' => 'Survives the entire transaction retry']);
        $response = $this->patchJson('/api/shoots/'.$this->sourceShoot->id, $payload)
            ->assertOk()
            ->assertJsonPath('data.created_complimentary_reshoot.shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)
            ->assertJsonPath('data.created_complimentary_reshoot.replayed', false)
            ->assertJsonPath('data.company_notes', 'Survives the entire transaction retry');

        $this->assertSame(2, $attempts);
        $children = Shoot::query()->where('complimentary_reshoot_idempotency_key', $payload['complimentary_service_options']['idempotency_key'])->get();
        $this->assertCount(1, $children);
        $this->assertSame($children->first()->id, $response->json('data.created_complimentary_reshoot.id'));
        $this->assertSame(1, \App\Models\UserActivityLog::query()->where('event_type', 'complimentary_reshoot.created')->where('target_id', $children->first()->id)->get()->filter(fn ($log) => ($log->metadata['entry_point'] ?? null) === 'edit_shoot')->count());
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(bool $payPhotographer, bool $paySalesRep, array $extra = []): array
    {
        return array_merge($extra, [
            'complimentary_service_options' => [
                'idempotency_key' => (string) Str::uuid(),
                'reason_code' => 'company_error',
                'reason_note' => 'Return visit approved from Edit Shoot.',
                'pay_photographer' => $payPhotographer,
                'pay_sales_rep' => $paySalesRep,
                'scheduled_at' => '2026-09-15 10:30:00',
                'timezone' => 'America/New_York',
                'photographer_id' => $this->photographer->id,
                'service_items' => [[
                    'source_shoot_service_id' => $this->sourceItem->id,
                    'service_id' => $this->service->id,
                    'photographer_id' => $this->photographer->id,
                ]],
            ],
        ]);
    }

    public function test_area_priced_return_visit_uses_the_affected_suite_for_charges_and_percentage_pay(): void
    {
        $template = "/api/admin/shoots/{$this->sourceShoot->id}/complimentary-reshoot-template";
        $this->getJson($template)->assertOk()->assertJsonPath('data.source_service_items.0.sqft', 2400);
        $suite = $this->sourceShoot->units()->create(['client_key' => 'suite', 'label' => 'Suite', 'kind' => 'unit']);
        $this->sourceItem->update(['shoot_unit_id' => $suite->id]);
        $this->getJson($template)->assertOk()->assertJsonPath('data.source_service_items.0.sqft', null);
        $suite->update(['sqft' => 1000]);
        $this->getJson($template)->assertOk()->assertJsonPath('data.source_service_items.0.sqft', 1000);
        $this->service->update(['price' => 0, 'area_unit' => 'sqm', 'area_rate' => 2,
            'photographer_pay_type' => 'percent', 'photographer_pay_percent' => 10]);
        $payload = $this->payload(true, false);
        $payload['complimentary_service_options']['client_pays'] = true;

        $response = $this->patchJson("/api/shoots/{$this->sourceShoot->id}", $payload)->assertOk()
            ->assertJsonPath('data.created_return_visit.client_charge_total', 185.81);
        $line = Shoot::findOrFail($response->json('data.created_return_visit.id'))->serviceItems()->sole();
        $this->assertEquals(18.58, $line->photographer_pay);
    }

    public function test_billable_return_visit_preserves_source_multiples_and_rejects_disabled_quantity_increases(): void
    {
        $this->sourceItem->update(['quantity' => 3]);
        $payload = $this->payload(true, false);
        $payload['complimentary_service_options']['client_pays'] = true;
        $payload['complimentary_service_options']['service_items'][0]['quantity'] = 4;
        $this->patchJson('/api/shoots/'.$this->sourceShoot->id, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('complimentary_service_options.service_items.0.quantity');
        $this->assertSame(0, Shoot::where('reshoot_of_shoot_id', $this->sourceShoot->id)->count());
        $payload['complimentary_service_options']['service_items'][0]['quantity'] = 3;
        $this->patchJson('/api/shoots/'.$this->sourceShoot->id, $payload)->assertOk();
        $child = Shoot::where('reshoot_of_shoot_id', $this->sourceShoot->id)->firstOrFail();
        $line = $child->serviceItems()->firstOrFail();
        $this->assertSame(3, $line->quantity);
        $this->assertSame(750.0, (float) $child->base_quote);
        $this->assertSame(75.0, (float) $line->photographer_pay);
        $this->assertSame(225.0, (float) $child->total_photographer_pay);
    }
}
