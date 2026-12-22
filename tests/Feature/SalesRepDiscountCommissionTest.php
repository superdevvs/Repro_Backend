<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Shoot;
use App\Models\User;
use App\Services\InvoiceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SalesRepDiscountCommissionTest extends TestCase
{
    use RefreshDatabase;

    private function shoot(float $price, float $discount, ?User $rep = null): Shoot
    {
        $rep ??= User::factory()->create([
            'role' => 'salesRep',
            'account_status' => 'active',
            'metadata' => ['repDetails' => ['commissionPercentage' => 15]],
        ]);
        $shoot = Shoot::factory()->create([
            'rep_id' => $rep->id,
            'scheduled_date' => '2026-12-15',
            'discount_type' => 'fixed',
            'discount_value' => $discount,
            'discount_amount' => $discount,
            'base_quote' => max($price - $discount, 0),
            'sales_rep_pay_enabled' => true,
            'tax_amount' => 10,
            'total_quote' => max($price - $discount, 0) + 10,
        ]);
        $this->line($shoot, 'Photo package', $price);

        return $shoot;
    }

    private function line(Shoot $shoot, string $name, float $price, int $quantity = 1, bool $excluded = false, bool $financial = false): void
    {
        $service = Service::factory()->create([
            'name' => $name, 'exclude_from_sales_commission' => $excluded, 'financial_only' => $financial,
        ]);
        $shoot->services()->attach($service->id, ['price' => $price, 'quantity' => $quantity]);
    }

    private function generate(): Invoice
    {
        return app(InvoiceService::class)->generateSalesRepInvoicesForPeriod(
            Carbon::parse('2026-12-13'), Carbon::parse('2026-12-19')
        )->sole();
    }

    public function test_generation_applies_saved_discount_once_before_tax_and_rounds_each_shoot(): void
    {
        $photo = $this->shoot(175, 8.75);
        $this->line($photo, 'Travel fee', 50, excluded: true);
        $photo->update(['discount_type' => 'percent', 'discount_value' => 5, 'base_quote' => 216.25]);
        $photo->client->update(['client_discount_type' => 'percent', 'client_discount_value' => 95]);
        $package = $this->shoot(270, 13.50, $photo->rep);
        $combined = $this->shoot(199, 50, $photo->rep);
        $this->line($combined, 'Staging', 45, 10);
        // A stored discount may combine an account discount and a coupon.
        $combined->update(['discount_type' => 'percent', 'discount_value' => 5, 'base_quote' => 599]);

        $draft = $this->generate();
        $items = $draft->items->keyBy('shoot_id');
        $this->assertSame([], $draft->unresolved_warnings);
        $this->assertEquals(24.94, $items[$photo->id]->total_amount);
        $this->assertEquals(38.48, $items[$package->id]->total_amount);
        $this->assertEquals(89.85, $items[$combined->id]->total_amount);
        $this->assertEquals(153.27, $draft->total_amount);
        $this->assertStringContainsString('15% on $166.25 after $8.75 discount', $items[$photo->id]->description);
        $meta = $items[$photo->id]->meta;
        $this->assertSame('net_v1', $meta['calculation_version']);
        $this->assertEquals(175, $meta['commissionable_gross']);
        $this->assertEquals(50, $meta['excluded_fees_total']);
        $this->assertEquals(8.75, $meta['commission_discount_amount']);
        $this->assertEquals(166.25, $meta['commissionable_net']);
        $this->assertEquals(24.94, $meta['commission_amount']);
        $snapshot = $draft->buildApprovalSnapshot();
        $this->assertEquals(1094, $snapshot['commissionable_gross']);
        $this->assertEquals(72.25, $snapshot['commission_discount_amount']);
        $this->assertEquals(1021.75, $snapshot['commissionable_net']);
        $this->assertEquals(1021.75, $draft->auditEvents()->where('event', 'generated')->sole()->metadata['commissionable_net']);
    }

    public function test_only_the_discount_share_for_eligible_commissionable_services_is_deducted(): void
    {
        $shoot = $this->shoot(150, 25);
        $this->line($shoot, 'Video', 100, excluded: true);
        $this->line($shoot, 'Travel fee', 50, excluded: true);
        $this->line($shoot, 'Fixed fee', 20, financial: true);
        $shoot->update(['base_quote' => 295]);
        $row = app(InvoiceService::class)->buildSalesRepCommissionRow($shoot->fresh(), 12.5);
        $this->assertSame([], $row['warnings']);
        $this->assertEquals(170, $row['commissionable_gross']);
        $this->assertEquals(25, $row['booked_discount_amount']);
        $this->assertEquals(15, $row['commission_discount_amount']);
        $this->assertEquals(155, $row['commissionable_net']);
        $this->assertEquals(19.38, $row['commission_amount']);
    }

    public function test_full_discount_zeroes_pay_overage_is_capped_and_net_prices_are_not_discounted_twice(): void
    {
        $shoot = $this->shoot(100, 100);
        $service = app(InvoiceService::class);
        $row = $service->buildSalesRepCommissionRow($shoot, 15);
        $this->assertEquals(0, $row['commission_amount']);
        $this->assertSame([], $row['warnings']);

        $shoot->discount_amount = 200;
        $row = $service->buildSalesRepCommissionRow($shoot, 15);
        $this->assertEquals(100, $row['commission_discount_amount']);
        $this->assertEquals(0, $row['commissionable_net']);
        $this->assertSame('commission_discount_mismatch', $row['warnings'][0]['code']);

        $shoot->discount_amount = 10;
        $shoot->base_quote = 100;
        $row = $service->buildSalesRepCommissionRow($shoot, 15);
        $this->assertEquals(0, $row['commission_discount_amount']);
        $this->assertEquals(15, $row['commission_amount']);
        $this->assertSame('commission_discount_mismatch', $row['warnings'][0]['code']);
    }

    public function test_regeneration_uses_the_original_rate_and_increments_revision_only_on_change(): void
    {
        $shoot = $this->shoot(200, 25);
        $invoice = $this->generate();
        $this->assertEquals(26.25, $invoice->total_amount);
        $shoot->rep->update(['metadata' => ['repDetails' => ['commissionPercentage' => 50]]]);
        $shoot->update(['discount_amount' => 40, 'base_quote' => 160]);
        $refreshed = $this->generate();
        $this->assertEquals(24, $refreshed->total_amount);
        $this->assertEquals(15, $refreshed->items->sole()->meta['commission_rate']);
        $this->assertSame(1, $refreshed->payout_revision);
        $again = $this->generate();
        $this->assertSame($invoice->id, $again->id);
        $this->assertSame(1, $again->payout_revision);
        $this->assertEquals(24, $again->total_amount);
    }

    public static function protectedCases(): array
    {
        return [
            ['legacy'], ['submitted'], ['edited'], ['approved'], ['paid'], ['raw_paid'],
            ['partly_paid'], ['payment_item'], ['payment_record'], ['sent'],
        ];
    }

    #[DataProvider('protectedCases')]
    public function test_existing_protected_payouts_are_not_rewritten(string $state): void
    {
        $shoot = $this->shoot(200, 0);
        $invoice = $this->generate();
        match ($state) {
            'legacy' => $invoice->auditEvents()->update(['metadata' => null]),
            'submitted' => $invoice->update(['approval_status' => Invoice::APPROVAL_STATUS_PENDING_APPROVAL]),
            'edited' => $invoice->update(['payout_edited' => true]),
            'approved' => $invoice->update(['approval_status' => Invoice::APPROVAL_STATUS_APPROVED]),
            'paid' => $invoice->update(['status' => Invoice::STATUS_PAID]),
            'raw_paid' => $invoice->update(['is_paid' => true]),
            'partly_paid' => $invoice->update(['amount_paid' => 1]),
            'payment_item' => $invoice->items()->create([
                'type' => InvoiceItem::TYPE_PAYMENT, 'description' => 'Partial payment',
                'quantity' => 1, 'unit_amount' => 4, 'total_amount' => 4,
            ]),
            'payment_record' => Payment::factory()->create(['invoice_id' => $invoice->id, 'shoot_id' => $shoot->id]),
            'sent' => $invoice->update(['status' => Invoice::STATUS_SENT]),
        };
        $before = $invoice->fresh()->getRawOriginal();
        $ids = $invoice->items()->pluck('id')->all();
        $shoot->update(['discount_amount' => 40, 'base_quote' => 160]);
        $again = $this->generate();
        $this->assertSame($invoice->id, $again->id);
        $this->assertSame($before, $again->getRawOriginal());
        $this->assertSame($ids, $again->items()->pluck('id')->all());
    }

    public function test_client_invoice_for_same_rep_and_period_is_never_a_payout_candidate(): void
    {
        $shoot = $this->shoot(175, 8.75);
        $client = Invoice::factory()->create([
            'shoot_id' => $shoot->id, 'client_id' => $shoot->client_id, 'sales_rep_id' => $shoot->rep_id,
            'billing_period_start' => '2026-12-13', 'billing_period_end' => '2026-12-19',
            'status' => Invoice::STATUS_DRAFT,
        ]);
        $before = $client->fresh()->getRawOriginal();
        $draft = $this->generate();
        $this->assertSame(Invoice::ROLE_SALES_REP, $draft->role);
        $this->assertEquals(24.94, $draft->total_amount);
        $this->assertSame($before, $client->fresh()->getRawOriginal());
    }
}
