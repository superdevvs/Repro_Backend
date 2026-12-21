<?php

namespace App\Services\Invoices;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Shoot;
use App\Models\ShootCompensation;
use App\Support\ReportingWeek;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Read-only payout totals. Billing weeks may straddle every calendar boundary. */
final class PhotographerEarnings
{
    public function __construct(private readonly PhotographerPayoutReconciliation $reconciliation) {}

    public function summary(?int $recipientId = null): array
    {
        $timezone = config('schedule.calendar_timezone', 'America/New_York');
        $today = now($timezone)->startOfDay();
        $starts = [
            'week' => $today->copy()->startOfWeek(ReportingWeek::START_DAY)->toDateString(),
            'month' => $today->copy()->startOfMonth()->toDateString(),
            'quarter' => $today->copy()->startOfQuarter()->toDateString(),
            'year' => $today->copy()->startOfYear()->toDateString(),
        ];
        $from = min($starts);
        $end = $today->toDateString();
        $startUtc = Carbon::parse($from, $timezone)->utc();
        $endUtc = $today->copy()->addDay()->utc();
        $empty = array_fill_keys(array_keys($starts), ['total_cents' => 0, 'provisional_cents' => 0, 'paid_cents' => 0]);
        $totals = $empty;
        $byPayee = [];
        $add = static function (int $id, string $date, float $amount, string $state) use (&$byPayee, &$totals, $empty, $starts, $end) {
            if ($date > $end || $date < min($starts)) {
                return;
            }
            $byPayee[$id] ??= $empty;
            $cents = (int) round($amount * 100);
            foreach ($starts as $period => $start) {
                if ($date < $start) {
                    continue;
                }
                $totals[$period]['total_cents'] += $cents;
                $byPayee[$id][$period]['total_cents'] += $cents;
                if ($state !== 'approved') {
                    $totals[$period][$state.'_cents'] += $cents;
                    $byPayee[$id][$period][$state.'_cents'] += $cents;
                }
            }
        };

        // Reviewed lines take precedence over current catalog pricing. recorded_at
        // is the original work date for generated, linked and external lines.
        $workDate = 'COALESCE(comp.earned_at, line.recorded_at, shoot.scheduled_date, inv.billing_period_start, inv.period_start)';
        $lines = DB::table('invoice_items as line')
            ->join('invoices as inv', 'inv.id', '=', 'line.invoice_id')
            ->leftJoin('shoots as shoot', 'shoot.id', '=', 'line.shoot_id')
            ->leftJoin('shoot_compensations as comp', 'comp.id', '=', 'line.shoot_compensation_id')
            ->where('inv.role', Invoice::ROLE_PHOTOGRAPHER)->whereNotNull('inv.photographer_id')
            ->when($recipientId, fn ($q) => $q->where('inv.photographer_id', $recipientId))
            ->whereNotIn('inv.status', ['void', 'cancelled', 'canceled'])
            ->whereIn('line.type', [InvoiceItem::TYPE_CHARGE, InvoiceItem::TYPE_EXPENSE])
            ->where(fn ($q) => $q->whereNull('shoot.shoot_type')->orWhere('shoot.shoot_type', '!=', Shoot::SHOOT_TYPE_INTERNAL_TEST))
            ->whereRaw($workDate.' >= ? AND '.$workDate.' < ?', [
                min($from, $startUtc->toDateString()), max($today->copy()->addDay()->toDateString(), $endUtc->toDateTimeString()),
            ])
            ->select(['inv.photographer_id', 'inv.status', 'inv.approval_status', 'inv.paid_at', 'inv.is_paid',
                'line.total_amount', 'line.shoot_id', 'line.shoot_compensation_id'])
            ->selectRaw("CASE WHEN line.type = 'expense' THEN line.meta END as expense_meta")
            ->selectRaw($workDate.' as work_date')->cursor();
        foreach ($lines as $line) {
            $meta = $line->expense_meta ? json_decode($line->expense_meta, true) : null;
            if (($meta['source'] ?? '') === 'admin_misc' && ! ($meta['bills_client'] ?? false)) {
                continue;
            }
            // A scheduled or explicitly entered day is a date, not a UTC
            // instant. Compensation earned_at and timestamped manual entries
            // are instants, including work earned near a local midnight.
            $instant = $line->shoot_compensation_id || (! $line->shoot_id && substr($line->work_date, 11, 8) > '00:00:00');
            $date = $instant ? Carbon::parse($line->work_date, 'UTC')->setTimezone($timezone)->toDateString()
                : substr($line->work_date, 0, 10);
            $approved = in_array($line->approval_status, [Invoice::APPROVAL_STATUS_APPROVED, Invoice::APPROVAL_STATUS_LEGACY_APPROVED], true);
            $paid = $line->is_paid || $line->paid_at || $line->status === Invoice::STATUS_PAID;
            $add($line->photographer_id, $date, (float) $line->total_amount,
                $paid ? 'paid' : ($approved ? 'approved' : 'provisional'));
        }

        // The current week may have no invoices yet. Never generate an invoice
        // on read. Bound memory when viewing a full year for every photographer.
        for ($start = Carbon::parse($from, $timezone); $start->lte($today); $start = $last->copy()->addDay()) {
            $last = $start->copy()->addDays(59)->min($today);
            $rows = $this->reconciliation->rows($start, $last, false, $recipientId, unallocatedOnly: true);
            foreach ($rows as $row) {
                if ($row['eligible'] && ! $row['owner_invoice_id']) {
                    $add($row['resolved_photographer_id'], $row['scheduled_date']->toDateString(), $row['photographer_pay'], 'provisional');
                }
            }
            unset($rows);
        }

        $adjustments = ShootCompensation::query()
            ->where('recipient_type', ShootCompensation::RECIPIENT_PHOTOGRAPHER)->whereNotNull('recipient_user_id')
            ->when($recipientId, fn ($q) => $q->where('recipient_user_id', $recipientId))
            ->whereHas('shoot', fn ($q) => $q->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT))
            ->whereNull('voided_at')->where('mode', '!=', ShootCompensation::MODE_NONE)->where('amount', '!=', 0)
            ->whereDoesntHave('invoiceItem')->where('earned_at', '>=', $startUtc)
            ->where('earned_at', '<', $endUtc)->get();
        $reserved = $adjustments->isEmpty() ? collect() : DB::table('payout_work_allocations')
            ->where('role', Invoice::ROLE_PHOTOGRAPHER)
            ->whereIn('work_key', $adjustments->map(fn ($line) => 'compensation:'.$line->id))
            ->get(['recipient_id', 'work_key'])->keyBy(fn ($row) => $row->recipient_id.'|'.$row->work_key);
        foreach ($adjustments as $line) {
            if (! $reserved->has($line->recipient_user_id.'|compensation:'.$line->id)) {
                $add($line->recipient_user_id, $line->earned_at->setTimezone($timezone)->toDateString(), (float) $line->amount, 'provisional');
            }
        }

        $payees = $recipientId ? [] : DB::table('users')->whereIn('id', array_keys($byPayee))->orderBy('name')
            ->get(['id', 'name'])->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'periods' => $byPayee[$user->id]])->all();

        return ['through' => $end, 'timezone' => $timezone, 'starts' => $starts, 'periods' => $totals, 'photographers' => $payees];
    }
}
