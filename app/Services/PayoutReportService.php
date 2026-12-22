<?php

namespace App\Services;

use App\Models\EditorPayout;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Shoot;
use App\Models\ShootCompensation;
use App\Models\User;
use App\Services\Shoots\ShootMutationSupportService;
use App\Support\ReportingWeek;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class PayoutReportService
{
    private const SALES_REP_ROLES = ['salesRep', 'sales_rep', 'salesrep'];

    public function __construct(
        private readonly EditorPayoutService $editorPayoutService,
    ) {
    }

    public function lastCompletedWeekRange(): array
    {
        return ReportingWeek::lastCompleted();
    }

    /**
     * Build photographer summaries using SERVICE-LEVEL grouping
     * 
     * NEW LOGIC: Groups by resolved photographer per service, not per shoot
     * Fallback: shoot_service.photographer_id ?? shoot.photographer_id
     */
    public function buildPhotographerSummaries(Carbon $start, Carbon $end): Collection
    {
        $rows = app(\App\Services\Invoices\PhotographerPayoutReconciliation::class)->rows($start, $end);
        $compensations = ShootCompensation::where('recipient_type', ShootCompensation::RECIPIENT_PHOTOGRAPHER)
            ->whereDoesntHave('shoot', fn ($q) => $q->where('shoot_type', Shoot::SHOOT_TYPE_INTERNAL_TEST))
            ->whereNull('voided_at')->where('mode', '!=', ShootCompensation::MODE_NONE)
            ->whereBetween('earned_at', [$start, $end])->where('amount', '!=', 0)->get();
        $invoices = \App\Models\Invoice::with('items')
            ->where('role', \App\Models\Invoice::ROLE_PHOTOGRAPHER)
            ->whereDate('billing_period_start', '>=', $start->toDateString())
            ->whereDate('billing_period_end', '<=', $end->toDateString())
            ->whereNotIn('status', ['cancelled', 'void'])->get();
        $recipientIds = $rows->pluck('resolved_photographer_id')->merge($invoices->pluck('photographer_id'))->merge($compensations->pluck('recipient_user_id'))->unique();
        return $recipientIds->map(function ($id) use ($rows, $invoices, $compensations) {
            $user = User::find($id);
            if (!$user) return null;
            $recipientRows = $rows->where('resolved_photographer_id', $id);
            $recipientInvoices = $invoices->where('photographer_id', $id);
            $eligible = $recipientRows->where('eligible', true);
            $pending = $recipientRows->where('eligible', false)->whereNull('owner_invoice_id');
            $unallocated = $eligible->whereNull('owner_invoice_id');
            $items = $recipientInvoices->flatMap->items;
            $recipientCompensations = $compensations->where('recipient_user_id', $id);
            // Reviewed invoice lines (including corrections/reimbursements) win.
            // An unsaved dashboard preview is labelled as a calculation only.
            $gross = $recipientInvoices->isNotEmpty() ? $recipientInvoices->sum('total_amount') : $eligible->sum('photographer_pay') + $recipientCompensations->sum('amount');
            $count = $recipientInvoices->isNotEmpty() ? $items->where('type', 'charge')->pluck('shoot_id')->filter()->unique()->count() : $eligible->pluck('shoot_id')->merge($recipientCompensations->pluck('shoot_id'))->unique()->count();
            $public = fn ($r) => ['shoot_id'=>$r['shoot_id'], 'address'=>$r['address'], 'service_name'=>$r['service_name'], 'work_date'=>$r['scheduled_date']->toDateString(), 'amount'=>$r['photographer_pay'], 'reason'=>$r['pending_reason']];
            return [
                'id'=>$user->id, 'name'=>$user->name, 'email'=>$user->email, 'role'=>'photographer',
                'shoot_count'=>$count, 'service_count'=>$recipientInvoices->isNotEmpty() ? $items->where('type','charge')->count() : $eligible->count(),
                'gross_total'=>round($gross,2), 'average_value'=>round($gross/max($count,1),2),
                'commission_rate'=>null, 'commission_total'=>null,
                'compensation_total'=>round($recipientInvoices->isNotEmpty() ? $items->sum(fn($i)=>(float)data_get($i->meta,'compensation_amount',0)) : $recipientCompensations->sum('amount'),2),
                'payout_total'=>round($gross,2), 'invoice_ids'=>$recipientInvoices->pluck('id')->all(),
                'invoice_basis'=>$recipientInvoices->isNotEmpty() ? 'reconciled_invoices' : 'calculated_preview',
                'pending_count'=>$pending->pluck('shoot_id')->unique()->count(), 'pending_total'=>round($pending->sum('photographer_pay'),2),
                'pending_lines'=>$pending->map($public)->values()->all(),
                'unallocated_count'=>$recipientInvoices->isNotEmpty() ? $unallocated->count() : 0,
                'unallocated_total'=>$recipientInvoices->isNotEmpty() ? round($unallocated->sum('photographer_pay'),2) : 0,
                'late_count'=>$items->filter(fn($i)=>data_get($i->meta,'late_work',false))->count(),
                'invoice_lines'=>$items->filter(fn($i)=>$i->type!=='payment')->map(fn($i)=>['description'=>$i->description,'amount'=>(float)$i->total_amount,'work_date'=>$i->recorded_at?->toDateString()])->values()->all(),
            ];
        })->filter(fn($row)=>$row && ($row['shoot_count'] || $row['pending_count'] || abs($row['gross_total'])>=0.005))->values();
    }

    public function buildSalesRepSummaries(Carbon $start, Carbon $end): Collection
    {
        $shoots = Shoot::with([
                'service.sqftRanges',
                'client:id,name',
                'services' => fn ($query) => $query->withPivot(['price', 'quantity']),
            ])
            ->excludeHistoricalImportsFromNewBilling()
            ->where(function ($query) {
                $query->whereNull('shoot_type')
                    ->orWhereNotIn('shoot_type', [Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT, Shoot::SHOOT_TYPE_INTERNAL_TEST]);
            })
            ->whereBetween('scheduled_date', [
                $start->copy()->startOfDay()->toDateTimeString(),
                $end->copy()->endOfDay()->toDateTimeString(),
            ])
            ->where('sales_rep_pay_enabled', true)
            ->whereNotIn('workflow_status', [
                Shoot::STATUS_ON_HOLD,
                Shoot::STATUS_CANCELLED,
                Shoot::STATUS_DECLINED,
            ])
            ->get();
        $shoots = $this->resolveMissingSalesReps($shoots);

        $compensations = ShootCompensation::query()
            ->whereDoesntHave('shoot', fn ($query) => $query->where('shoot_type', Shoot::SHOOT_TYPE_INTERNAL_TEST))
            ->where('recipient_type', ShootCompensation::RECIPIENT_SALES_REP)
            ->where('mode', '!=', ShootCompensation::MODE_NONE)
            ->whereNull('voided_at')
            ->whereNotNull('recipient_user_id')
            ->where('amount', '!=', 0)
            ->whereBetween('earned_at', [$start, $end])
            ->get();

        // Existing payouts own their periods. In particular never reprice a reviewed
        // line at today's rate or apply a newly introduced discount to a legacy invoice.
        $invoices = Invoice::with(['items.shoot:id,shoot_type,scheduled_date'])
            ->where('role', Invoice::ROLE_SALES_REP)
            ->whereNotNull('sales_rep_id')
            ->whereNotIn('status', ['cancelled', 'void'])
            ->whereDate('billing_period_start', '<=', $end->toDateString())
            ->whereDate('billing_period_end', '>=', $start->toDateString())
            ->get();
        $repIds = $shoots->pluck('rep_id')
            ->merge($compensations->pluck('recipient_user_id'))
            ->merge($invoices->pluck('sales_rep_id'))
            ->filter()->unique()->values();
        $reps = User::whereIn('id', $repIds)->get()->keyBy('id');
        $calculator = app(InvoiceService::class);
        $from = $start->toDateString();
        $through = $end->toDateString();

        return $repIds->map(function ($repId) use ($shoots, $compensations, $invoices, $reps, $calculator, $from, $through) {
            $rep = $reps->get($repId);
            if (! $this->isActiveSalesRep($rep)) {
                return null;
            }

            $group = $shoots->where('rep_id', $repId);
            $documents = $invoices->where('sales_rep_id', $repId);
            $items = $documents->flatMap(function (Invoice $invoice) use ($from, $through) {
                $wholePeriod = $invoice->billing_period_start->toDateString() >= $from
                    && $invoice->billing_period_end->toDateString() <= $through;

                return $invoice->items->filter(function (InvoiceItem $item) use ($from, $through, $wholePeriod) {
                    if ($item->isPayment() || $item->shoot?->shoot_type === Shoot::SHOOT_TYPE_INTERNAL_TEST) {
                        return false;
                    }
                    $day = ($item->recorded_at ?? $item->shoot?->scheduled_date)?->toDateString();

                    return $wholePeriod || ($day && $day >= $from && $day <= $through);
                });
            });
            $pending = $group->reject(function (Shoot $shoot) use ($documents) {
                $day = $shoot->scheduled_date->toDateString();

                return $documents->contains(fn (Invoice $invoice) =>
                    $day >= $invoice->billing_period_start->toDateString() && $day <= $invoice->billing_period_end->toDateString());
            });
            $pendingComp = $compensations->where('recipient_user_id', $repId)
                ->whereNotIn('id', $documents->flatMap->items->pluck('shoot_compensation_id')->filter()->all());
            if ($items->isEmpty() && $pending->isEmpty() && $pendingComp->isEmpty()) {
                return null;
            }

            $rate = $calculator->resolveSalesCommissionRate($rep);
            $saved = $items->filter(fn (InvoiceItem $item) => $item->isCharge() && ! $item->shoot_compensation_id
                && is_numeric(data_get($item->meta, 'commissionable_gross')))->keyBy('id');
            $lines = $saved->map(fn (InvoiceItem $item) => [
                'commissionable_gross' => (float) $item->meta['commissionable_gross'],
                'commission_discount_amount' => (float) ($item->meta['commission_discount_amount'] ?? 0),
                'commission_amount' => (float) $item->total_amount,
                'rate' => $item->meta['commission_rate'] ?? null,
            ])->concat($pending->map(fn (Shoot $shoot) => $calculator->buildSalesRepCommissionRow($shoot, $rate) + ['rate' => $rate]));
            $rates = $lines->pluck('rate')->filter(fn ($r) => is_numeric($r))->unique();
            $gross = round($lines->sum('commissionable_gross'), 2);
            $discount = round($lines->sum('commission_discount_amount'), 2);
            $commission = round($lines->sum('commission_amount'), 2);
            $savedComp = $items->whereNotNull('shoot_compensation_id');
            $compensation = round($savedComp->sum('total_amount') + $pendingComp->sum('amount'), 2);
            $adjustments = $items->reject(fn ($item) => $item->shoot_compensation_id || $saved->has($item->id)
                || (data_get($item->meta, 'source') === 'admin_misc' && ! data_get($item->meta, 'bills_client')));
            $adjustment = round($adjustments->sum('total_amount'), 2);
            $count = $items->pluck('shoot_id')->merge($pending->pluck('id'))->merge($pendingComp->pluck('shoot_id'))
                ->filter()->unique()->count();

            return [
                'id' => $rep->id,
                'name' => $rep->name,
                'email' => $rep->email,
                'role' => 'salesRep',
                'shoot_count' => $count,
                'gross_total' => $gross,
                'commission_discount_amount' => $discount,
                'commissionable_net' => round($gross - $discount, 2),
                'average_value' => round($group->avg('total_quote') ?? 0, 2),
                'commission_rate' => $rates->count() === 1 ? (float) $rates->first() : null,
                'commission_total' => $commission,
                'compensation_total' => $compensation,
                'adjustment_total' => $adjustment,
                'payout_total' => round($commission + $compensation + $adjustment, 2),
                'categories' => data_get($rep->metadata, 'repDetails.salesCategories', []),
            ];
        })->filter()->values();
    }

    /**
     * Finance-facing complimentary-reshoot rollup. Nominal value is an audit
     * measure, never revenue or receivables; staff/editor rows are company
     * costs and remain outside the standard revenue/commission aggregates.
     */
    public function buildComplimentaryReshootSummary(Carbon $start, Carbon $end): array
    {
        $shoots = Shoot::query()
            ->with([
                'serviceItems.compReshootItem',
            ])
            ->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)
            ->where(function ($query) use ($start, $end) {
                $query->whereBetween('scheduled_at', [$start, $end])
                    ->orWhere(function ($scheduledDateQuery) use ($start, $end) {
                        $scheduledDateQuery->whereNull('scheduled_at')
                            ->whereNotNull('scheduled_date')
                            ->whereBetween('scheduled_date', [
                                $start->toDateString(),
                                $end->toDateString(),
                            ]);
                    })
                    ->orWhere(function ($createdQuery) use ($start, $end) {
                        $createdQuery->whereNull('scheduled_at')
                            ->whereNull('scheduled_date')
                            ->whereBetween('created_at', [$start, $end]);
                    });
            })
            ->get();

        $nominalValue = round((float) $shoots->sum(function (Shoot $shoot) {
            return $shoot->serviceItems->sum(function ($serviceItem) {
                return (float) ($serviceItem->nominal_value_snapshot
                    ?? $serviceItem->compReshootItem?->nominal_total_snapshot
                    ?? 0);
            });
        }), 2);

        // Payout costs use the same earning-date basis as the recipient payout
        // sections. This keeps late corrections for old shoots in the current
        // payout report instead of silently rewriting the old scheduled period.
        $activeCompensations = ShootCompensation::query()
            ->whereHas('shoot', fn ($query) => $query
                ->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT))
            ->where('mode', '!=', ShootCompensation::MODE_NONE)
            ->whereNull('voided_at')
            ->where('amount', '!=', 0)
            ->whereBetween('earned_at', [$start, $end])
            ->get();
        $photographerCompensation = round((float) $activeCompensations
            ->where('recipient_type', ShootCompensation::RECIPIENT_PHOTOGRAPHER)
            ->sum('amount'), 2);
        $salesRepCompensation = round((float) $activeCompensations
            ->where('recipient_type', ShootCompensation::RECIPIENT_SALES_REP)
            ->sum('amount'), 2);
        $actualEditorCost = round((float) EditorPayout::query()
            ->whereHas('shoot', fn ($query) => $query
                ->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT))
            ->whereBetween('completed_at', [$start, $end])
            ->sum('payout_amount'), 2);
        $totalCompanyCost = round(
            $photographerCompensation + $salesRepCompensation + $actualEditorCost,
            2
        );

        return [
            'shoot_count' => $shoots->count(),
            'nominal_value_comped' => $nominalValue,
            'photographer_compensation' => $photographerCompensation,
            'sales_rep_compensation' => $salesRepCompensation,
            'actual_editor_cost' => $actualEditorCost,
            'total_company_comp_cost' => $totalCompanyCost,
            'revenue' => 0.0,
            'cash_collected' => 0.0,
            'accounts_receivable' => 0.0,
            'margin' => null,
            'margin_status' => 'not_applicable',
            'margin_display' => 'N/A',
            'nominal_period_basis' => 'shoot_schedule',
            'cost_period_basis' => 'earned_or_completed',
        ];
    }

    private function resolveMissingSalesReps(Collection $shoots): Collection
    {
        $support = app(ShootMutationSupportService::class);

        return $shoots->map(function (Shoot $shoot) use ($support) {
            if ($shoot->rep_id) {
                return $shoot;
            }

            $clientId = (int) ($shoot->client_id ?? 0);
            if ($clientId <= 0) {
                return $shoot;
            }

            $resolvedRepId = $support->getClientRep($clientId);
            if ($resolvedRepId) {
                $shoot->setAttribute('rep_id', $resolvedRepId);
            }

            return $shoot;
        });
    }

    private function isActiveSalesRep(?User $user): bool
    {
        if (! $user || ($user->account_status ?? 'active') !== 'active') {
            return false;
        }

        $normalizedRoles = array_map('strtolower', self::SALES_REP_ROLES);
        if (in_array(strtolower((string) $user->role), $normalizedRoles, true)) {
            return true;
        }

        $secondaryRoles = is_array($user->secondary_roles) ? $user->secondary_roles : [];

        return collect($secondaryRoles)
            ->map(fn ($role) => strtolower((string) $role))
            ->intersect($normalizedRoles)
            ->isNotEmpty();
    }

    public function buildEditorSummaries(Carbon $start, Carbon $end): Collection
    {
        return $this->editorPayoutService->buildEmailSummaries($start, $end);
    }

    protected function resolveUserFromIdentifier($identifier): ?User
    {
        if (!$identifier) {
            return null;
        }

        if (is_numeric($identifier)) {
            return User::find((int) $identifier);
        }

        $value = (string) $identifier;

        if (Str::isUuid($value)) {
            return User::where('id', $value)->first();
        }

        return User::where('email', $value)
            ->orWhere('name', $value)
            ->first();
    }
}
