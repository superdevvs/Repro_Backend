<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use App\Models\Shoot;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\PayoutReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SalesRepNetReportTest extends TestCase
{
    use RefreshDatabase;

    private function shoot(User $rep, string $date): Shoot
    {
        $shoot = Shoot::factory()->create([
            'client_id' => User::factory()->create(['role' => 'client'])->id,
            'rep_id' => $rep->id, 'scheduled_date' => $date, 'sales_rep_pay_enabled' => true,
            'workflow_status' => Shoot::WORKFLOW_COMPLETED, 'discount_amount' => 13.50,
            'base_quote' => 256.50, 'total_quote' => 271.89, 'tax_amount' => 15.39,
        ]);
        $service = Service::factory()->create(['name' => 'Photo service', 'price' => 270, 'financial_only' => false, 'exclude_from_sales_commission' => false]);
        $shoot->services()->attach($service->id, ['price' => 270, 'quantity' => 1]);

        return $shoot;
    }

    public function test_report_and_csv_sum_each_rounded_commission_and_honor_saved_lines_and_adjustments(): void
    {
        $rep = User::factory()->create(['role' => 'salesRep', 'metadata' => ['repDetails' => ['commissionPercentage' => 15]]]);
        $first = $this->shoot($rep, '2026-12-14');
        $this->shoot($rep, '2026-12-15');
        $start = Carbon::parse('2026-12-13');
        $end = Carbon::parse('2026-12-19')->endOfDay();
        $reports = app(PayoutReportService::class);
        $forecast = $reports->buildSalesRepSummaries($start, $end)->sole();
        $this->assertSame(76.96, $forecast['commission_total']);
        $this->assertSame(27.0, $forecast['commission_discount_amount']);
        $this->assertSame(513.0, $forecast['commissionable_net']);

        $invoice = app(InvoiceService::class)->generateSalesRepInvoicesForPeriod($start, $end)->sole();
        $invoice->items()->create(['type' => InvoiceItem::TYPE_EXPENSE, 'quantity' => 1, 'unit_amount' => 8,
            'total_amount' => 8, 'description' => 'Adjustment', 'recorded_at' => $end]);
        $invoice->refreshTotals();
        $invoice->update(['approval_status' => Invoice::APPROVAL_STATUS_APPROVED]);
        $rep->update(['metadata' => ['repDetails' => ['commissionPercentage' => 25]]]);
        $first->update(['discount_amount' => 0, 'base_quote' => 270]);

        $saved = $reports->buildSalesRepSummaries($start, $end)->sole();
        $this->assertSame(540.0, $saved['gross_total']);
        $this->assertSame(513.0, $saved['commissionable_net']);
        $this->assertSame(15.0, $saved['commission_rate']);
        $this->assertSame(76.96, $saved['commission_total']);
        $this->assertSame(8.0, $saved['adjustment_total']);
        $this->assertSame(84.96, $saved['payout_total']);
        $this->assertSame(38.48, $reports->buildSalesRepSummaries(Carbon::parse('2026-12-14'), Carbon::parse('2026-12-14')->endOfDay())->sole()['payout_total']);
        Sanctum::actingAs(User::factory()->admin()->create());
        $csv = $this->get('/api/admin/payout-report/download?role=salesRep&start=2026-12-13&end=2026-12-19')->assertOk()->streamedContent();
        $this->assertStringContainsString('540.00,27.00,513.00,15%,76.96,0.00,8.00,84.96', $csv);
    }

    public function test_mixed_period_keeps_approved_gross_invoice_and_forecasts_new_uninvoiced_week_net(): void
    {
        $rep = User::factory()->create(['role' => 'salesRep', 'metadata' => ['repDetails' => ['commissionPercentage' => 15]]]);
        $old = $this->shoot($rep, '2026-12-08');
        $this->shoot($rep, '2026-12-15');
        $invoice = Invoice::create([
            'sales_rep_id' => $rep->id, 'user_id' => $rep->id, 'role' => Invoice::ROLE_SALES_REP,
            'billing_period_start' => '2026-12-06', 'billing_period_end' => '2026-12-12',
            'period_start' => '2026-12-06', 'period_end' => '2026-12-12',
            'approval_status' => Invoice::APPROVAL_STATUS_APPROVED, 'total_amount' => 40.50,
        ]);
        $invoice->items()->create(['shoot_id' => $old->id, 'type' => InvoiceItem::TYPE_CHARGE,
            'recorded_at' => $old->scheduled_date, 'description' => 'Original commission', 'quantity' => 1,
            'unit_amount' => 40.50, 'total_amount' => 40.50, 'meta' => ['commission_rate' => 15, 'commissionable_gross' => 270]]);
        $summary = app(PayoutReportService::class)->buildSalesRepSummaries(Carbon::parse('2026-12-06'), Carbon::parse('2026-12-19'))->sole();
        $this->assertSame(2, $summary['shoot_count']);
        $this->assertSame(13.50, $summary['commission_discount_amount']);
        $this->assertSame(526.50, $summary['commissionable_net']);
        $this->assertSame(78.98, $summary['commission_total']);
        $this->assertSame(40.50, (float) $invoice->fresh()->total_amount);
    }
}
