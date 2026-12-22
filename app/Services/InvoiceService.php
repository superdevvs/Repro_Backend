<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Service;
use App\Models\Shoot;
use App\Models\ShootCompensation;
use App\Models\User;
use App\Services\Invoices\InvoiceAdjustmentService;
use App\Services\Invoices\InvoicePricingBreakdown;
use App\Services\Messaging\AutomationService;
use App\Services\Schedule\ScheduleInstantResolver;
use App\Services\Shoots\ShootMutationSupportService;
use App\Support\ReportingWeek;
use App\Support\ServiceDiscountEligibility;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class InvoiceService
{
    private const SALES_REP_ROLES = ['salesRep', 'sales_rep', 'salesrep'];

    private const DEFAULT_SALES_COMMISSION_RATE = 15.0;

    public const NET_COMMISSION_VERSION = 'net_v1';

    protected $mailService;

    public function __construct(?MailService $mailService = null)
    {
        $this->mailService = $mailService ?? app(MailService::class);
    }

    /**
     * Generate invoices for the provided billing period.
     *
     * REFACTORED: Now uses SERVICE-LEVEL grouping for multi-photographer support
     * Fallback: shoot_service.photographer_id ?? shoot.photographer_id
     */
    public function generateForPeriod(Carbon $start, Carbon $end, bool $sendEmails = false, ?int $photographerId = null): Collection
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->endOfDay();

        $serviceRows = app(\App\Services\Invoices\PhotographerPayoutReconciliation::class)
            ->rows($start, $end, true, $photographerId)->where('eligible', true)
            ->when($photographerId !== null, fn ($rows) => $rows->where('resolved_photographer_id', $photographerId))->values();

        // An explicit zero on a standard service line means the photographer is
        // not being paid for that line (for example, a paid return visit where
        // Admin left Photographer off). Do not create empty payout invoices or
        // $0 line items for those decisions.
        $serviceRows = $serviceRows
            ->filter(fn (array $row) => abs((float) ($row['photographer_pay'] ?? 0)) >= 0.005)
            ->values();

        return \App\Support\LockedWrite::run(fn () => DB::transaction(function () use ($serviceRows, $start, $end, $sendEmails, $photographerId) {
            $this->acquirePayoutGenerationLock(Invoice::ROLE_PHOTOGRAPHER, $start, $end);

            // Eligible compensation is selected under the same transaction and
            // deterministic period lock that creates invoice items. A second
            // worker therefore replays against the committed linkage instead of
            // consuming a stale pre-lock collection.
            $compensations = ShootCompensation::query()
                ->with([
                    'shoot',
                    'serviceItem.service',
                    'serviceItem.compReshootItem',
                    'invoiceItem.invoice',
                ])
                ->where('recipient_type', ShootCompensation::RECIPIENT_PHOTOGRAPHER)
                ->whereDoesntHave('shoot', fn ($q) => $q->where('shoot_type', Shoot::SHOOT_TYPE_INTERNAL_TEST))
                ->when($photographerId !== null, fn ($q) => $q->where('recipient_user_id', $photographerId))
                ->where('mode', '!=', ShootCompensation::MODE_NONE)
                ->whereNull('voided_at')
                ->whereNotNull('recipient_user_id')
                ->where('amount', '!=', 0)
                ->whereBetween('earned_at', [$start, $end])
                ->lockForUpdate()
                ->get()
                ->filter(fn (ShootCompensation $compensation) => $this->compensationCanBeGeneratedForPeriod(
                    $compensation,
                    Invoice::ROLE_PHOTOGRAPHER,
                    $start,
                    $end,
                ));

            foreach ($compensations as $compensation) {
                $shoot = $compensation->shoot;
                if (! $shoot || ! $shoot->isComplimentaryReshoot()) {
                    continue;
                }

                $serviceItem = $compensation->serviceItem;
                $reshootItem = $serviceItem?->compReshootItem;
                $serviceName = $reshootItem?->service_name_snapshot
                    ?? $serviceItem?->service?->name
                    ?? 'Service';

                $serviceRows->push([
                    'shoot_id' => $shoot->id,
                    'shoot' => $shoot,
                    'service_id' => $reshootItem?->service_id_snapshot ?? $serviceItem?->service_id,
                    'service_name' => $serviceName,
                    'resolved_photographer_id' => $compensation->recipient_user_id,
                    'photographer_pay' => (float) $compensation->amount,
                    'scheduled_date' => $compensation->earned_at,
                    'address' => $shoot->address ?? 'Location TBD',
                    'shoot_compensation_id' => $compensation->id,
                    'compensation_mode' => $compensation->mode,
                    'compensation_line_type' => $compensation->line_type,
                    'adjusts_compensation_id' => $compensation->adjusts_compensation_id,
                    'payout_invoice_id' => $compensation->invoiceItem?->invoice_id,
                    'basis_amount_snapshot' => $compensation->basis_amount_snapshot,
                    'rate_snapshot' => $compensation->rate_snapshot,
                ]);
            }

            if ($serviceRows->isEmpty()) {
                return collect();
            }

            // Group by resolved photographer after locking/re-reading all
            // compensation rows so recipients cannot change underneath us.
            $grouped = $serviceRows->groupBy('resolved_photographer_id');
            $invoices = collect();

            foreach ($grouped as $photographerId => $photographerServices) {
                $periodInvoices = Invoice::where('photographer_id', $photographerId)
                    ->where('role', Invoice::ROLE_PHOTOGRAPHER)
                    ->whereDate('billing_period_start', $start->toDateString())
                    ->whereDate('billing_period_end', $end->toDateString())
                    ->lockForUpdate()
                    ->get();
                $existingInvoice = $periodInvoices->first(
                    fn (Invoice $invoice) => ! $invoice->preservesPayoutReview()
                );

                foreach ($periodInvoices->filter(fn ($invoice) => $invoice->preservesPayoutReview()) as $frozen) {
                    $invoices->push($frozen->fresh(['photographer', 'items', 'shoots']));
                }

                $photographerServices = $photographerServices->filter(function (array $row) use ($existingInvoice, $photographerId) {
                    $key = isset($row['shoot_compensation_id']) ? 'compensation:'.$row['shoot_compensation_id']
                        : ($row['work_key'] ?? (isset($row['shoot_service_id']) ? 'service:'.$row['shoot_service_id'] : null));
                    $owner = $key ? DB::table('payout_work_allocations')->where('role', Invoice::ROLE_PHOTOGRAPHER)
                        ->where('recipient_id', $photographerId)->where('work_key', $key)->value('invoice_id') : null;
                    if (! $owner && ! isset($row['shoot_compensation_id'])) {
                        $owner = InvoiceItem::where('shoot_id', $row['shoot_id'])->where('type', InvoiceItem::TYPE_CHARGE)
                            ->whereHas('invoice', fn ($q) => $q->where('role', Invoice::ROLE_PHOTOGRAPHER)
                                ->where('photographer_id', $photographerId)
                                ->when($existingInvoice, fn ($i) => $i->where('id', '!=', $existingInvoice->id)))
                            ->where(fn ($q) => $q->where('meta->shoot_service_id', $row['shoot_service_id'] ?? null)
                                ->orWhere(fn ($s) => $s->whereNull('meta->shoot_service_id')->whereNull('shoot_compensation_id')))
                            ->value('invoice_id');
                    }
                    if (! $owner && ! isset($row['shoot_compensation_id'])) {
                        $sourceIds = DB::table('legacy_shoot_imports')->where('shoot_id', $row['shoot_id'])->pluck('source_id');
                        foreach ($sourceIds as $sourceId) {
                            $owner = DB::table('payout_work_allocations')->where('role', Invoice::ROLE_PHOTOGRAPHER)
                                ->where('recipient_id', $photographerId)
                                ->where('work_key', \App\Services\Invoices\PayoutInvoiceWorkflow::externalWorkKey('viewshoot:'.$sourceId))
                                ->value('invoice_id');
                            if ($owner) {
                                break;
                            }
                        }
                    }

                    return ! $owner || ($existingInvoice && (int) $owner === (int) $existingInvoice->id);
                })->values();
                if ($photographerServices->isEmpty()) {
                    continue;
                }

                $shootIds = $photographerServices->pluck('shoot_id')->unique();
                $totalAmount = $photographerServices->sum('photographer_pay');
                // Client Payment rows belong to the client receivables ledger.
                // A payout invoice starts unpaid and is settled only through
                // the staff payout approval/payment lifecycle.
                $amountPaid = 0.0;

                if ($existingInvoice) {
                    $before = [
                        'total_amount' => round((float) $existingInvoice->total_amount, 2),
                        'unresolved_warnings' => $existingInvoice->unresolved_warnings ?? [],
                    ];
                    $existingInvoice->items()
                        ->where('type', InvoiceItem::TYPE_CHARGE)
                        ->delete();

                    foreach ($photographerServices as $serviceRow) {
                        $existingInvoice->items()->create(
                            $this->photographerPayoutItemPayload($serviceRow)
                        );
                    }

                    $existingInvoice->update([
                        'total_amount' => $totalAmount,
                        'amount_paid' => $amountPaid,
                        'is_paid' => $totalAmount > 0 ? $amountPaid >= $totalAmount : false,
                        'warning_override_reason' => null,
                        'warning_override_by' => null,
                        'warning_override_at' => null,
                    ]);
                    $existingInvoice->shoots()->sync($shootIds->all());
                    $existingInvoice->refreshTotals();
                    $this->reservePhotographerRows($existingInvoice, $photographerServices);
                    $existingInvoice->recordAuditEvent('recalculated', null, 'Photographer invoice recalculated.', [
                        'before' => $before,
                        'after' => [
                            'total_amount' => round((float) $existingInvoice->total_amount, 2),
                            'service_count' => $photographerServices->count(),
                        ],
                    ]);
                    $invoices->push($existingInvoice->fresh(['photographer', 'items', 'shoots']));

                    continue;
                }

                // Create invoice
                $invoice = Invoice::create([
                    'user_id' => $photographerId,
                    'role' => Invoice::ROLE_PHOTOGRAPHER,
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'photographer_id' => $photographerId,
                    'billing_period_start' => $start->toDateString(),
                    'billing_period_end' => $end->toDateString(),
                    'status' => Invoice::STATUS_DRAFT,
                    'approval_status' => Invoice::APPROVAL_STATUS_PENDING ?? 'pending',
                ]);

                // Create invoice items for each SERVICE (not shoot)
                // IDEMPOTENCY: Check for existing items to prevent duplicates on regeneration
                foreach ($photographerServices as $serviceRow) {
                    // Check if this service item already exists on the invoice
                    $existingItemQuery = $invoice->items()
                        ->where('shoot_id', $serviceRow['shoot_id']);
                    if (! empty($serviceRow['shoot_compensation_id'])) {
                        $existingItemQuery->where('shoot_compensation_id', $serviceRow['shoot_compensation_id']);
                    } elseif (! empty($serviceRow['shoot_service_id'])) {
                        $existingItemQuery->whereJsonContains('meta->shoot_service_id', $serviceRow['shoot_service_id']);
                    } else {
                        $existingItemQuery->whereJsonContains('meta->service_id', $serviceRow['service_id']);
                    }
                    $existingItem = $existingItemQuery->first();

                    if ($existingItem) {
                        // Update existing item instead of creating duplicate
                        $existingItem->update([
                            'unit_amount' => $serviceRow['photographer_pay'],
                            'total_amount' => $serviceRow['photographer_pay'],
                        ]);

                        continue;
                    }

                    $invoice->items()->create(
                        $this->photographerPayoutItemPayload($serviceRow)
                    );
                }

                $invoice->update([
                    'total_amount' => $totalAmount,
                    'amount_paid' => $amountPaid,
                    'is_paid' => $totalAmount > 0 ? $amountPaid >= $totalAmount : false,
                ]);

                // Sync shoots (use unique shoot IDs from service rows)
                $invoice->shoots()->sync($shootIds->all());

                // Refresh totals
                $invoice->refreshTotals();
                $this->reservePhotographerRows($invoice, $photographerServices);
                $invoice->recordAuditEvent('generated', null, 'Photographer invoice generated.', [
                    'reconciliation_version' => 1,
                    'total_amount' => round((float) $invoice->total_amount, 2),
                    'service_count' => $photographerServices->count(),
                ]);

                $invoice = $invoice->fresh(['photographer', 'items', 'shoots']);

                // Send email notification if requested
                if ($sendEmails && $invoice->photographer) {
                    try {
                        $this->mailService->sendInvoiceGeneratedEmail($invoice);

                        $invoice->loadMissing(['photographer', 'client']);
                        $context = [
                            'invoice' => $invoice,
                            'invoice_id' => $invoice->id,
                            'photographer' => $invoice->photographer,
                            'account_id' => $invoice->photographer_id,
                        ];
                        app(AutomationService::class)->handleEvent('WEEKLY_PHOTOGRAPHER_INVOICE', $context);
                    } catch (\Exception $e) {
                        Log::error('Failed to send invoice email', [
                            'invoice_id' => $invoice->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                $invoices->push($invoice);
            }

            return $invoices;
        }), 'photographer-payout-reconciliation');
    }

    private function reservePhotographerRows(Invoice $invoice, Collection $rows): void
    {
        foreach ($rows as $row) {
            $key = $row['work_key'] ?? (!empty($row['shoot_compensation_id']) ? 'compensation:'.$row['shoot_compensation_id'] : null);
            if (!$key) continue;
            DB::table('payout_work_allocations')->insertOrIgnore([
                'role' => Invoice::ROLE_PHOTOGRAPHER, 'recipient_id' => $invoice->photographer_id,
                'work_key' => $key, 'invoice_id' => $invoice->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $owner = DB::table('payout_work_allocations')->where('role', Invoice::ROLE_PHOTOGRAPHER)
                ->where('recipient_id', $invoice->photographer_id)->where('work_key', $key)->value('invoice_id');
            if ((int)$owner !== (int)$invoice->id) throw new \RuntimeException('Payout work was allocated concurrently. Retry reconciliation.');
        }
        $warnings = collect($invoice->unresolved_warnings ?? [])->reject(fn($w) => ($w['code'] ?? '') === 'payout_basis_changed');
        foreach ($rows as $row) {
            if (data_get($row, 'payout_basis.review_required')) $warnings->push([
                'code'=>'payout_basis_changed', 'shoot_id'=>$row['shoot_id'],
                'message'=>($row['address'] ?? '').': '.(data_get($row, 'payout_basis.warning') ?? 'The booked service / payout basis changed. Verify the agreed package before approval.'),
            ]);
        }
        $invoice->update(['unresolved_warnings'=>$warnings->values()->all()]);
    }

    private function photographerPayoutItemPayload(array $serviceRow): array
    {
        $compensationId = $serviceRow['shoot_compensation_id'] ?? null;
        $isCompensation = $compensationId !== null;
        $amount = round((float) $serviceRow['photographer_pay'], 2);

        return [
            'shoot_id' => $serviceRow['shoot_id'],
            'shoot_compensation_id' => $compensationId,
            'type' => InvoiceItem::TYPE_CHARGE,
            'description' => sprintf(
                $isCompensation
                    ? 'Complimentary reshoot #%d - %s - %s'
                    : 'Shoot #%d - %s - %s',
                $serviceRow['shoot_id'],
                $serviceRow['address'],
                $serviceRow['service_name']
            ),
            'quantity' => 1,
            'unit_amount' => $amount,
            'total_amount' => $amount,
            'recorded_at' => $serviceRow['scheduled_date'],
            'meta' => array_filter([
                'service_id' => $serviceRow['service_id'],
                'shoot_service_id' => $serviceRow['shoot_service_id'] ?? null,
                'shoot_unit_id' => $serviceRow['shoot_unit_id'] ?? null,
                'unit_label' => $serviceRow['unit_label'] ?? null,
                'service_name' => $serviceRow['service_name'],
                'payout_kind' => $isCompensation ? 'complimentary_reshoot_compensation' : 'service_pay',
                'compensation_amount' => $isCompensation ? $amount : null,
                'compensation_mode' => $serviceRow['compensation_mode'] ?? null,
                'compensation_line_type' => $serviceRow['compensation_line_type'] ?? null,
                'adjusts_compensation_id' => $serviceRow['adjusts_compensation_id'] ?? null,
                'basis_amount_snapshot' => $serviceRow['basis_amount_snapshot'] ?? null,
                'rate_snapshot' => $serviceRow['rate_snapshot'] ?? null,
                'payout_basis' => $serviceRow['payout_basis'] ?? null,
                'work_key' => $serviceRow['work_key'] ?? null,
                'late_work' => $serviceRow['late_work'] ?? false,
                'photographer_completed_at' => $serviceRow['completed_date'] ?? null,
            ], fn ($value) => $value !== null),
        ];
    }

    private function compensationCanBeGeneratedForPeriod(
        ShootCompensation $compensation,
        string $role,
        Carbon $start,
        Carbon $end,
    ): bool {
        $item = $compensation->invoiceItem;
        if (! $item) {
            return true;
        }

        $invoice = $item->invoice;
        if (! $invoice || $invoice->role !== $role) {
            return false;
        }

        $periodStart = $invoice->billing_period_start ?? $invoice->period_start;
        $periodEnd = $invoice->billing_period_end ?? $invoice->period_end;

        return $periodStart && $periodEnd
            && Carbon::parse($periodStart)->isSameDay($start)
            && Carbon::parse($periodEnd)->isSameDay($end);
    }

    /**
     * Serialize payout generation for one recipient role and earning period.
     * The row is deliberately durable: insert-or-ignore handles first use and
     * lockForUpdate makes concurrent workers wait for the active transaction.
     */
    private function acquirePayoutGenerationLock(string $role, Carbon $start, Carbon $end): void
    {
        $lockKey = implode(':', [
            'payout',
            strtolower($role),
            $start->toDateString(),
            $end->toDateString(),
        ]);
        $now = now();

        DB::table('payout_generation_locks')->insertOrIgnore([
            'lock_key' => $lockKey,
            'recipient_role' => $role,
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('payout_generation_locks')
            ->where('lock_key', $lockKey)
            ->lockForUpdate()
            ->first();
    }

    private function extractShootSqft(Shoot $shoot): ?int
    {
        $propertyDetails = $shoot->property_details;

        if (is_string($propertyDetails)) {
            $propertyDetails = json_decode($propertyDetails, true);
        }

        if (! is_array($propertyDetails)) {
            return null;
        }

        $sqft = $propertyDetails['sqft'] ?? $propertyDetails['squareFeet'] ?? null;

        return is_numeric($sqft) ? (int) $sqft : null;
    }

    public function generateInvoice(User $user, string $role, Carbon $start, Carbon $end, bool $preserveGeneratedItems = false): Invoice
    {
        $normalizedRole = strtolower($role);

        return match ($normalizedRole) {
            Invoice::ROLE_CLIENT => $this->generateClientInvoice($user, $start, $end, $preserveGeneratedItems),
            Invoice::ROLE_PHOTOGRAPHER => $this->generatePhotographerInvoice($user, $start, $end),
            default => throw new \InvalidArgumentException("Unsupported invoice role [{$role}]"),
        };
    }

    protected function generateClientInvoice(User $user, Carbon $start, Carbon $end, bool $preserveGeneratedItems = false): Invoice
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->endOfDay();

        $shoots = Shoot::with([
            'payments' => function ($query) {
                $query->where('status', Payment::STATUS_COMPLETED)->with('refunds');
            },
            'services',
        ])
            ->where('client_id', $user->id)
            ->excludeHistoricalImportsFromNewBilling()
            ->where(function ($query) {
                $query->whereNull('shoot_type')
                    ->orWhere('shoot_type', '!=', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT);
            })
            ->whereBetween('scheduled_date', [
                $start->copy()->startOfDay()->toDateTimeString(),
                $end->copy()->endOfDay()->toDateTimeString(),
            ])
            ->get();

        if ($shoots->isEmpty()) {
            // Imported settled balances already have their own historical documents.
            $historicalInvoice = Invoice::query()->where('client_id', $user->id)
                ->where('role', Invoice::ROLE_CLIENT)
                ->whereHas('shoot', fn ($query) => $query
                    ->where('external_booking_payload->legacy_migration->historical_payments_only', true)
                    ->whereBetween('scheduled_date', [$start->toDateString(), $end->toDateString()]))
                ->latest('id')->first();
            if ($historicalInvoice) {
                return $historicalInvoice->load(['items', 'user', 'client', 'shoots']);
            }
            $complimentaryReceipt = Invoice::query()
                ->where('user_id', $user->id)
                ->where('role', Invoice::ROLE_CLIENT)
                ->where('document_type', Invoice::DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT)
                ->whereHas('shoot', function ($query) use ($start, $end) {
                    $query->where('shoot_type', Shoot::SHOOT_TYPE_COMPLIMENTARY_RESHOOT)
                        ->whereBetween('scheduled_date', [
                            $start->toDateTimeString(),
                            $end->toDateTimeString(),
                        ]);
                })
                ->latest('id')
                ->first();

            // A period containing only comp work already has its direct $0
            // receipt. Reuse it instead of manufacturing an empty aggregate
            // invoice that could be mistaken for another client document.
            if ($complimentaryReceipt) {
                return $complimentaryReceipt->load(['items', 'user', 'client', 'shoots']);
            }
        }

        return DB::transaction(function () use ($user, $start, $end, $shoots, $preserveGeneratedItems) {
            $invoice = Invoice::query()
                ->where('user_id', $user->id)
                ->where('role', Invoice::ROLE_CLIENT)
                ->whereNull('shoot_id')
                ->where(function ($query) {
                    $query->whereNull('document_type')
                        ->orWhere('document_type', '!=', Invoice::DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT);
                })
                ->whereDate('period_start', $start->toDateString())
                ->whereDate('period_end', $end->toDateString())
                ->lockForUpdate()
                ->first();

            $invoice ??= new Invoice([
                'user_id' => $user->id,
                'role' => Invoice::ROLE_CLIENT,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
            ]);

            $invoiceData = [
                'issue_date' => now(),
                'due_date' => $end->copy()->addDays(30),
                'is_sent' => true,
                'status' => Invoice::STATUS_SENT,
                // Period charge rows are pre-tax. Store the period's tax once
                // on the invoice so refreshTotals includes it exactly once.
                'tax' => round((float) $shoots->sum(fn (Shoot $shoot) => (float) ($shoot->tax_amount ?? 0)), 2),
            ];
            if ($preserveGeneratedItems && $invoice->exists) {
                unset($invoiceData['issue_date'], $invoiceData['due_date']);
            }

            if ($this->invoiceTableHasColumn('client_id')) {
                $invoiceData['client_id'] = $user->id;
            }

            if ($this->invoiceTableHasColumn('billing_period_start')) {
                $invoiceData['billing_period_start'] = $start->toDateString();
            }

            if ($this->invoiceTableHasColumn('billing_period_end')) {
                $invoiceData['billing_period_end'] = $end->toDateString();
            }

            if (! $invoice->exists && $this->invoiceTableHasColumn('invoice_number')) {
                $invoiceData['invoice_number'] = $this->generateNextInvoiceNumber();
            }

            $invoice->fill($invoiceData);
            $invoice->save();

            // Rebuild every generated row. Only explicit admin_misc expenses are
            // authored manual adjustments and survive regeneration; preserving
            // arbitrary expense rows kept stale generated data indefinitely.
            $itemIdsToDelete = $invoice->items()->get()
                ->reject(function (InvoiceItem $item) {
                    $meta = is_array($item->meta) ? $item->meta : [];

                    return $item->type === InvoiceItem::TYPE_EXPENSE
                        && ($meta['source'] ?? null) === 'admin_misc';
                })
                ->pluck('id');

            if (! $preserveGeneratedItems && $itemIdsToDelete->isNotEmpty()) {
                $invoice->items()->whereKey($itemIdsToDelete->all())->delete();
            }
            $existingGeneratedItems = $preserveGeneratedItems
                ? $invoice->items()->whereIn('type', [InvoiceItem::TYPE_CHARGE, InvoiceItem::TYPE_PAYMENT])->get()
                : null;
            $retainedItemIds = [];

            // Only adjustments actually retained on this period invoice may be
            // split out of its generated shoot charges. An adjustment living
            // on a separate direct invoice is already reflected in the shoot's
            // total_quote but is not a row here, so subtracting it would
            // understate this period invoice.
            $periodBillableAdjustments = $invoice->items()
                ->where('type', InvoiceItem::TYPE_EXPENSE)
                ->get()
                ->filter(function (InvoiceItem $item) {
                    $meta = is_array($item->meta) ? $item->meta : [];

                    return ($meta['source'] ?? null) === 'admin_misc'
                        && (bool) ($meta['bills_client'] ?? false);
                });
            $legacyAdjustmentTarget = app(InvoiceAdjustmentService::class)
                ->resolveTargetShoot($invoice, null, false);
            $unattributedAdjustmentRemaining = (float) $periodBillableAdjustments
                ->whereNull('shoot_id')
                ->when(
                    $legacyAdjustmentTarget,
                    fn (Collection $items) => $items->reject(
                        fn (InvoiceItem $item) => $item->shoot_id === null
                    )
                )
                ->sum('total_amount');

            foreach ($shoots->values() as $shoot) {
                $serviceNames = $shoot->services->pluck('name')->filter()->implode(', ');
                $description = trim(sprintf(
                    'Shoot #%d%s%s',
                    $shoot->id,
                    $shoot->address ? ' - '.$shoot->address : '',
                    $serviceNames !== '' ? ' - '.$serviceNames : ''
                ));

                $billableAdjustments = (float) $periodBillableAdjustments
                    ->filter(function (InvoiceItem $item) use ($shoot, $legacyAdjustmentTarget) {
                        if ($item->shoot_id !== null) {
                            return (int) $item->shoot_id === (int) $shoot->id;
                        }

                        return $legacyAdjustmentTarget
                            && (int) $legacyAdjustmentTarget->id === (int) $shoot->id;
                    })
                    ->sum('total_amount');
                $preTaxPayable = max(
                    (float) ($shoot->total_quote ?? 0) - (float) ($shoot->tax_amount ?? 0),
                    0
                );
                $shootBasePayable = max($preTaxPayable - $billableAdjustments, 0);

                if ($unattributedAdjustmentRemaining > 0) {
                    $unattributedApplied = min($shootBasePayable, $unattributedAdjustmentRemaining);
                    $shootBasePayable -= $unattributedApplied;
                    $unattributedAdjustmentRemaining -= $unattributedApplied;
                }
                $shootBasePayable = round($shootBasePayable, 2);

                $this->persistClientInvoiceItem($invoice, [
                    'shoot_id' => $shoot->id,
                    'type' => InvoiceItem::TYPE_CHARGE,
                    'description' => $description,
                    'quantity' => 1,
                    'unit_amount' => $shootBasePayable,
                    'total_amount' => $shootBasePayable,
                    'recorded_at' => $shoot->scheduled_at ?? $shoot->scheduled_date,
                    'meta' => [
                        'shoot_id' => $shoot->id,
                        'pricing_snapshot' => app(InvoicePricingBreakdown::class)->snapshotForShoot($shoot, $shootBasePayable),
                    ],
                ], $existingGeneratedItems, $retainedItemIds);

                foreach ($shoot->payments as $payment) {
                    $netAmount = $payment->netAmount();
                    if ($netAmount <= 0) {
                        continue;
                    }

                    $this->persistClientInvoiceItem($invoice, [
                        'shoot_id' => $shoot->id,
                        'type' => InvoiceItem::TYPE_PAYMENT,
                        'description' => 'Payment received',
                        'quantity' => 1,
                        'unit_amount' => $netAmount,
                        'total_amount' => $netAmount,
                        'recorded_at' => $payment->processed_at ?? $payment->created_at,
                        'meta' => [
                            'payment_id' => $payment->id,
                            'payment_method' => $payment->payment_method,
                        ],
                    ], $existingGeneratedItems, $retainedItemIds);
                }
            }

            if ($existingGeneratedItems !== null) {
                // Service corrections may remove generated charges. Payment
                // rows remain the same ledger entries throughout the edit.
                $staleChargeIds = $existingGeneratedItems
                    ->filter(fn (InvoiceItem $item) => $item->type === InvoiceItem::TYPE_CHARGE && ! isset($retainedItemIds[$item->id]))
                    ->pluck('id');
                if ($staleChargeIds->isNotEmpty()) {
                    $invoice->items()->whereKey($staleChargeIds->all())->delete();
                }
            }

            $invoice->shoots()->sync($shoots->pluck('id')->all());
            $invoice->refreshTotals();

            $invoice->refresh();
            $chargesTotal = (float) ($invoice->charges_total ?? $invoice->subtotal ?? 0);
            $invoiceTotal = (float) ($invoice->total ?? $invoice->total_amount ?? $chargesTotal);
            $paymentsTotal = (float) ($invoice->payments_total ?? 0);
            $balanceDue = max($invoiceTotal - $paymentsTotal, 0);

            $invoiceIsPaid = $invoiceTotal <= 0.01 || $balanceDue <= 0.01;
            $normalizedTotals = [
                'amount_paid' => $paymentsTotal,
                'is_paid' => $invoiceIsPaid,
                'status' => $invoiceIsPaid
                    ? Invoice::STATUS_PAID
                    : Invoice::STATUS_SENT,
                'paid_at' => $invoiceIsPaid && $paymentsTotal > 0
                    ? $invoice->latestEffectivePaymentAt()
                    : null,
            ];

            if ($this->invoiceTableHasColumn('charges_total')) {
                $normalizedTotals['charges_total'] = number_format($chargesTotal, 2, '.', '');
            }

            if ($this->invoiceTableHasColumn('payments_total')) {
                $normalizedTotals['payments_total'] = number_format($paymentsTotal, 2, '.', '');
            }

            if ($this->invoiceTableHasColumn('balance_due')) {
                $normalizedTotals['balance_due'] = number_format($balanceDue, 2, '.', '');
            }

            $invoice->forceFill($normalizedTotals)->save();

            return $invoice->fresh(['items', 'user', 'client', 'shoots']);
        });
    }

    protected function generatePhotographerInvoice(User $user, Carbon $start, Carbon $end): Invoice
    {
        $invoices = $this->generateForPeriod($start, $end, false);
        $invoice = $invoices->first(fn (Invoice $candidate) => (int) $candidate->photographer_id === (int) $user->id);

        if ($invoice instanceof Invoice) {
            return $invoice;
        }

        return Invoice::firstOrCreate(
            [
                'user_id' => $user->id,
                'role' => Invoice::ROLE_PHOTOGRAPHER,
                'period_start' => $start->copy()->startOfDay()->toDateString(),
                'period_end' => $end->copy()->endOfDay()->toDateString(),
            ],
            [
                'photographer_id' => $user->id,
                'billing_period_start' => $start->copy()->startOfDay()->toDateString(),
                'billing_period_end' => $end->copy()->endOfDay()->toDateString(),
                'status' => Invoice::STATUS_DRAFT,
            ]
        );
    }

    /**
     * Generate sales rep invoices for the provided billing period.
     */
    public function generateSalesRepInvoicesForPeriod(Carbon $start, Carbon $end, bool $sendEmails = false): Collection
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->endOfDay();

        $shoots = Shoot::with([
            'service.sqftRanges',
            'services' => fn ($query) => $query->withPivot(['price', 'quantity', 'photographer_pay', 'photographer_id']),
            'client:id,name,created_by_id,metadata,role',
            'rep:id,name,email,role,secondary_roles,metadata,account_status',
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
        $shoots = $this->assignMissingSalesReps($shoots);

        return DB::transaction(function () use ($shoots, $start, $end, $sendEmails) {
            $this->acquirePayoutGenerationLock(Invoice::ROLE_SALES_REP, $start, $end);

            $compensations = ShootCompensation::query()
                ->with(['shoot.client:id,name', 'recipient', 'invoiceItem.invoice'])
                ->whereDoesntHave('shoot', fn ($query) => $query->where('shoot_type', Shoot::SHOOT_TYPE_INTERNAL_TEST))
                ->where('recipient_type', ShootCompensation::RECIPIENT_SALES_REP)
                ->where('mode', '!=', ShootCompensation::MODE_NONE)
                ->whereNull('voided_at')
                ->whereNotNull('recipient_user_id')
                ->where('amount', '!=', 0)
                ->whereBetween('earned_at', [$start, $end])
                ->lockForUpdate()
                ->get()
                ->filter(fn (ShootCompensation $compensation) => $this->compensationCanBeGeneratedForPeriod(
                    $compensation,
                    Invoice::ROLE_SALES_REP,
                    $start,
                    $end,
                ));

            if ($shoots->isEmpty() && $compensations->isEmpty()) {
                return collect();
            }

            $repIds = $shoots->pluck('rep_id')
                ->merge($compensations->pluck('recipient_user_id'))
                ->filter()
                ->unique()
                ->values();
            $invoices = collect();

            foreach ($repIds as $repId) {
                $repShoots = $shoots->where('rep_id', $repId)->values();
                $repCompensations = $compensations->where('recipient_user_id', $repId)->values();
                $rep = $repShoots->first()?->rep
                    ?: $repCompensations->first()?->recipient
                    ?: User::find($repId);
                if (! $this->isActiveSalesRep($rep)) {
                    continue;
                }

                $periodInvoices = Invoice::where('sales_rep_id', $repId)
                    ->where('role', Invoice::ROLE_SALES_REP)
                    ->whereNull('photographer_id')
                    ->whereDate('billing_period_start', $start->toDateString())
                    ->whereDate('billing_period_end', $end->toDateString())
                    ->lockForUpdate()
                    ->get();
                $existingInvoice = $periodInvoices->first(
                    fn (Invoice $invoice) => ! $invoice->isAccountsApproved()
                        && $invoice->status !== Invoice::STATUS_PAID
                        && ! $invoice->paid_at
                );
                $hasSettledInvoice = $periodInvoices->contains(
                    fn (Invoice $invoice) => $invoice->isAccountsApproved()
                        || $invoice->status === Invoice::STATUS_PAID
                        || $invoice->paid_at
                );

                if ($existingInvoice && $this->preserveSalesRepDraft($existingInvoice)) {
                    $invoices->push($existingInvoice->fresh(['salesRep', 'items', 'shoots']));

                    continue;
                }

                if ($hasSettledInvoice) {
                    $repShoots = collect();
                    $repCompensations = $repCompensations
                        ->filter(function (ShootCompensation $compensation) use ($existingInvoice) {
                            $invoiceId = $compensation->invoiceItem?->invoice_id;

                            return $invoiceId === null
                                || ($existingInvoice && (int) $invoiceId === (int) $existingInvoice->id);
                        })
                        ->values();

                    if ($repCompensations->isEmpty()) {
                        $invoices->push($periodInvoices->sortByDesc('id')->first());

                        continue;
                    }
                }

                // Refresh the booked amounts, keeping this draft's original rate.
                $storedRate = $existingInvoice?->items->first(fn (InvoiceItem $item) =>
                    $item->isCharge() && ! $item->shoot_compensation_id
                )?->meta['commission_rate'] ?? null;
                $commissionRate = is_numeric($storedRate) ? (float) $storedRate : $this->resolveSalesCommissionRate($rep);
                $commissionRows = $repShoots
                    ->map(fn (Shoot $shoot) => $this->buildSalesRepCommissionRow($shoot, $commissionRate))
                    ->values();
                $compensationRows = $repCompensations
                    ->map(fn (ShootCompensation $compensation) => $this->buildSalesRepCompensationRow($compensation))
                    ->filter()
                    ->values();
                $grossTotal = round((float) $commissionRows->sum('commissionable_gross'), 2);
                $discountTotal = round((float) $commissionRows->sum('commission_discount_amount'), 2);
                $netTotal = round((float) $commissionRows->sum('commissionable_net'), 2);
                $excludedFeesTotal = round((float) $commissionRows->sum('excluded_fees_total'), 2);
                $commissionTotal = round((float) $commissionRows->sum('commission_amount'), 2);
                $compensationTotal = round((float) $compensationRows->sum('compensation_amount'), 2);
                $invoiceNotes = $this->salesRepCommissionNotes(
                    $commissionRate, $grossTotal, $discountTotal, $excludedFeesTotal, $compensationTotal
                );
                $shootIds = $repShoots->pluck('id')
                    ->merge($repCompensations->pluck('shoot_id'))
                    ->unique()
                    ->values()
                    ->all();
                $warnings = $commissionRows
                    ->flatMap(fn (array $row) => $row['warnings'])
                    ->values()
                    ->all();

                if ($existingInvoice) {
                    $before = [
                        'total_amount' => round((float) $existingInvoice->total_amount, 2),
                        'unresolved_warnings' => $existingInvoice->unresolved_warnings ?? [],
                    ];
                    $existingInvoice->items()
                        ->where('type', InvoiceItem::TYPE_CHARGE)
                        ->delete();

                    foreach ($commissionRows as $row) {
                        $existingInvoice->items()->create($this->salesRepCommissionItemData($row, $commissionRate));
                    }
                    foreach ($compensationRows as $row) {
                        $this->createSalesRepCompensationItem($existingInvoice, $row);
                    }

                    $invoiceUpdateData = [
                        'amount_paid' => 0,
                        'is_paid' => false,
                        'paid_at' => null,
                        'unresolved_warnings' => $warnings,
                        'warning_override_reason' => null,
                        'warning_override_by' => null,
                        'warning_override_at' => null,
                    ];
                    if ($this->invoiceTableHasColumn('notes')) {
                        $invoiceUpdateData['notes'] = $invoiceNotes;
                    } elseif ($this->invoiceTableHasColumn('modification_notes')) {
                        $invoiceUpdateData['modification_notes'] = $invoiceNotes;
                    }

                    $existingInvoice->update($invoiceUpdateData);
                    $existingInvoice->shoots()->sync($shootIds);
                    $existingInvoice->refreshTotals();
                    if ($before['total_amount'] !== round((float) $existingInvoice->total_amount, 2)
                        || $before['unresolved_warnings'] !== $warnings) {
                        $existingInvoice->increment('payout_revision');
                    }
                    $existingInvoice->recordAuditEvent('recalculated', null, 'Sales rep commission invoice recalculated.', [
                        'calculation_version' => self::NET_COMMISSION_VERSION,
                        'before' => $before,
                        'after' => [
                            'total_amount' => round((float) $existingInvoice->total_amount, 2),
                            'commissionable_gross' => $grossTotal,
                            'commission_discount_amount' => $discountTotal,
                            'commissionable_net' => $netTotal,
                            'commission_total' => $commissionTotal,
                            'compensation_total' => $compensationTotal,
                            'unresolved_warnings' => $warnings,
                        ],
                    ]);
                    $invoices->push($existingInvoice->fresh(['salesRep', 'items', 'shoots']));

                    continue;
                }

                // Create invoice
                $invoiceData = [
                    'sales_rep_id' => $repId,
                    'user_id' => $repId,
                    'role' => 'salesRep',
                    'period_start' => $start->toDateString(),
                    'period_end' => $end->toDateString(),
                    'billing_period_start' => $start->toDateString(),
                    'billing_period_end' => $end->toDateString(),
                    'status' => Invoice::STATUS_DRAFT,
                    'approval_status' => Invoice::APPROVAL_STATUS_PENDING,
                    'amount_paid' => 0,
                    'is_paid' => false,
                    'unresolved_warnings' => $warnings,
                ];
                if ($this->invoiceTableHasColumn('notes')) {
                    $invoiceData['notes'] = $invoiceNotes;
                } elseif ($this->invoiceTableHasColumn('modification_notes')) {
                    $invoiceData['modification_notes'] = $invoiceNotes;
                }

                $invoice = Invoice::create($invoiceData);

                // Create invoice items for each shoot
                foreach ($commissionRows as $row) {
                    $invoice->items()->create($this->salesRepCommissionItemData($row, $commissionRate));
                }
                foreach ($compensationRows as $row) {
                    $this->createSalesRepCompensationItem($invoice, $row);
                }

                // Sync shoots
                $invoice->shoots()->sync($shootIds);

                // Refresh totals
                $invoice->refreshTotals();
                $invoice->recordAuditEvent('generated', null, 'Sales rep commission invoice generated.', [
                    'calculation_version' => self::NET_COMMISSION_VERSION,
                    'commissionable_gross' => $grossTotal,
                    'commission_discount_amount' => $discountTotal,
                    'commissionable_net' => $netTotal,
                    'excluded_fees_total' => $excludedFeesTotal,
                    'commission_rate' => $commissionRate,
                    'commission_total' => $commissionTotal,
                    'compensation_total' => $compensationTotal,
                    'warnings' => $warnings,
                ]);

                $invoice = $invoice->fresh(['salesRep', 'items', 'shoots']);

                // Send email notification if requested
                if ($sendEmails && $rep->email) {
                    try {
                        $this->mailService->sendInvoiceGeneratedEmail($invoice);

                        // The weekly client-invoice summary has its own saved
                        // schedule and aggregate context; this is a payee invoice.
                    } catch (\Exception $e) {
                        Log::error('Failed to send sales rep invoice email', [
                            'invoice_id' => $invoice->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                $invoices->push($invoice);
            }

            return $invoices;
        });
    }

    /**
     * Generate invoices for the last completed calendar week.
     * Generates both photographer and sales rep invoices.
     */
    public function generateForLastCompletedWeek(bool $sendEmails = false): Collection
    {
        [$start, $end] = ReportingWeek::lastCompleted();

        $photographerInvoices = $this->generateForPeriod($start, $end, $sendEmails);
        $salesRepInvoices = $this->generateSalesRepInvoicesForPeriod($start, $end, $sendEmails);

        return $photographerInvoices->merge($salesRepInvoices);
    }

    private function preserveSalesRepDraft(Invoice $invoice): bool
    {
        // Only drafts originally generated under this rule can be regenerated.
        // A targeted correction on a legacy draft does not opt the whole draft in.
        return $invoice->preservesPayoutReview()
            || $invoice->status !== Invoice::STATUS_DRAFT
            || $invoice->is_sent || $invoice->sent_at
            || $invoice->approved_at || $invoice->approved_by || $invoice->approval_snapshot
            || $invoice->payout_submission || $invoice->payout_submission_snapshot
            || filter_var($invoice->getRawOriginal('is_paid'), FILTER_VALIDATE_BOOLEAN)
            || (float) $invoice->payments_total > 0 || $invoice->payments()->exists()
            || ! $invoice->auditEvents()->where('event', 'generated')
                ->where('metadata->calculation_version', self::NET_COMMISSION_VERSION)->exists()
            || $invoice->items->contains(fn (InvoiceItem $item) => $item->isPayment()
                || ($item->isCharge() && ! $item->shoot_compensation_id
                    && ($item->meta['calculation_version'] ?? null) !== self::NET_COMMISSION_VERSION));
    }

    public function resolveSalesCommissionRate(User $rep): float
    {
        $rate = data_get($rep->metadata, 'repDetails.commissionPercentage');

        if (is_numeric($rate) && (float) $rate > 0) {
            return round((float) $rate, 4);
        }

        return self::DEFAULT_SALES_COMMISSION_RATE;
    }

    public function buildSalesRepCommissionRow(Shoot $shoot, float $commissionRate, bool $afterDiscount = true): array
    {
        $warnings = [];
        $commissionableGross = 0.0;
        $discountEligible = 0.0;
        $discountEligibleCommission = 0.0;
        $excludedFeesTotal = 0.0;
        $serviceLines = [];
        $excludedLines = [];
        $services = $shoot->services;

        if ($services->isEmpty() && $shoot->service) {
            $services = collect([$shoot->service]);
        }

        if ($services->isEmpty()) {
            $warnings[] = $this->buildInvoiceWarning(
                'missing_service_lines',
                $shoot,
                'Shoot has no priced service line items.'
            );
        }

        foreach ($services as $service) {
            $quantity = (int) data_get($service, 'pivot.quantity', 1);
            $quantity = max($quantity, 1);
            $lineAmount = $this->resolveShootServicePrice($shoot, $service, $quantity);
            $line = [
                'service_id' => $service->id,
                'service_name' => $service->name,
                'quantity' => $quantity,
                'amount' => $lineAmount,
                'excluded' => (bool) ($service->exclude_from_sales_commission ?? false),
            ];

            if ($lineAmount === null) {
                $warnings[] = $this->buildInvoiceWarning(
                    'missing_service_price',
                    $shoot,
                    sprintf('Service "%s" has no usable price for commission calculation.', $service->name ?? 'Unknown service'),
                    ['service_id' => $service->id]
                );

                continue;
            }

            if ($this->looksLikeExcludedFee($service->name ?? '') && ! $line['excluded']) {
                $warnings[] = $this->buildInvoiceWarning(
                    'ambiguous_exclusion',
                    $shoot,
                    sprintf('Service "%s" looks like travel/cancellation but is not marked excluded from commission.', $service->name),
                    ['service_id' => $service->id]
                );
            }

            // Discount eligibility and commission eligibility are distinct.
            // An excluded service can absorb part of the customer's discount.
            if (ServiceDiscountEligibility::allows($service)) {
                $discountEligible += $lineAmount;
                if (! $line['excluded']) {
                    $discountEligibleCommission += $lineAmount;
                }
            }

            if ($line['excluded']) {
                $excludedFeesTotal += $lineAmount;
                $excludedLines[] = $line;
            } else {
                $commissionableGross += $lineAmount;
                $serviceLines[] = $line;
            }
        }

        if ($commissionableGross <= 0 && empty($serviceLines)) {
            $warnings[] = $this->buildInvoiceWarning(
                'missing_commissionable_amount',
                $shoot,
                'Shoot has no commissionable priced service amount.'
            );
        }

        $commissionableGross = round($commissionableGross, 2);
        $bookedDiscount = round(max((float) $shoot->discount_amount, 0), 2);
        $discountEligible = round($discountEligible, 2);
        $commissionDiscount = 0.0;
        if ($afterDiscount && $bookedDiscount > 0) {
            // The booked amount includes both account and coupon discounts.
            // Never recompute it from the client's current account settings.
            $subtotal = round($commissionableGross + $excludedFeesTotal, 2);
            $baseQuote = $shoot->base_quote === null ? null : round((float) $shoot->base_quote, 2);
            if ($bookedDiscount > $discountEligible || $baseQuote !== round($subtotal - $bookedDiscount, 2)) {
                $warnings[] = $this->buildInvoiceWarning(
                    'commission_discount_mismatch',
                    $shoot,
                    'Review the booked discount and pre-tax service subtotal before approving this commission.'
                );
            }
            // A saved subtotal already equal to the priced lines can indicate a
            // legacy net price. Flag it above and never take a second deduction.
            if ($discountEligible > 0 && $discountEligibleCommission > 0 && $subtotal !== $baseQuote) {
                $share = BigDecimal::of((string) min($bookedDiscount, $discountEligible))
                    ->multipliedBy((string) round($discountEligibleCommission, 2))
                    ->dividedBy((string) $discountEligible, 2, RoundingMode::HalfUp)->toFloat();
                $commissionDiscount = max(0.0, min($share, $commissionableGross));
            }
        }
        $net = max(0.0, round($commissionableGross - $commissionDiscount, 2));

        return [
            'shoot' => $shoot,
            'shoot_id' => $shoot->id,
            'address' => $shoot->address ?? 'Location TBD',
            'client_name' => $this->shootClientName($shoot),
            'scheduled_date' => $shoot->scheduled_date,
            'workflow_status' => $shoot->workflow_status,
            'calculation_version' => $afterDiscount ? self::NET_COMMISSION_VERSION : 'gross_v1',
            'commissionable_gross' => $commissionableGross,
            'booked_discount_amount' => $bookedDiscount,
            'commission_discount_amount' => $commissionDiscount,
            'commissionable_net' => $net,
            'excluded_fees_total' => round($excludedFeesTotal, 2),
            'commission_amount' => BigDecimal::of((string) $net)->multipliedBy((string) $commissionRate)
                ->dividedBy(100, 2, RoundingMode::HalfUp)->toFloat(),
            'service_lines' => $serviceLines,
            'excluded_lines' => $excludedLines,
            'warnings' => $warnings,
        ];
    }

    private function buildSalesRepCompensationRow(ShootCompensation $compensation): ?array
    {
        $shoot = $compensation->shoot;
        if (! $shoot || ! $shoot->isComplimentaryReshoot()) {
            return null;
        }

        return [
            'shoot_id' => $shoot->id,
            'address' => $shoot->address ?? 'Location TBD',
            'client_name' => $this->shootClientName($shoot),
            'recorded_at' => $compensation->earned_at,
            'shoot_compensation_id' => $compensation->id,
            'compensation_amount' => round((float) $compensation->amount, 2),
            'compensation_mode' => $compensation->mode,
            'compensation_line_type' => $compensation->line_type,
            'adjusts_compensation_id' => $compensation->adjusts_compensation_id,
            'payout_invoice_id' => $compensation->invoiceItem?->invoice_id,
            'basis_amount_snapshot' => $compensation->basis_amount_snapshot,
            'rate_snapshot' => $compensation->rate_snapshot,
        ];
    }

    private function resolveShootServicePrice(Shoot $shoot, Service $service, int $quantity): ?float
    {
        $pivotPrice = data_get($service, 'pivot.price');
        if ($pivotPrice !== null && $pivotPrice !== '') {
            return round((float) $pivotPrice * $quantity, 2);
        }

        $propertySqft = $this->extractShootSqft($shoot);
        if ($service->usesAreaPricing() && ! $propertySqft) {
            return null;
        }
        $price = method_exists($service, 'getPriceForSqft')
            ? $service->getPriceForSqft($propertySqft)
            : $service->price;

        if ($price === null || $price === '') {
            return null;
        }

        return round((float) $price * $quantity, 2);
    }

    public function salesRepCommissionNotes(
        float $commissionRate,
        float $grossTotal,
        float $discountTotal,
        float $excludedFeesTotal,
        float $compensationTotal
    ): string {
        return sprintf(
            'Commission of %s%% on $%s before tax ($%s gross less $%s in discounts). Excluded fees $%s. Complimentary compensation $%s.',
            $commissionRate,
            number_format($grossTotal - $discountTotal, 2),
            number_format($grossTotal, 2),
            number_format($discountTotal, 2),
            number_format($excludedFeesTotal, 2),
            number_format($compensationTotal, 2),
        );
    }

    public function salesRepCommissionDescription(array $row, float $commissionRate): string
    {
        return sprintf(
            'Shoot #%d - %s (Commission %s%% on $%s%s)',
            $row['shoot_id'],
            $row['address'],
            $commissionRate,
            number_format($row['commissionable_net'], 2),
            $row['commission_discount_amount'] > 0 ? ' after $'.number_format($row['commission_discount_amount'], 2).' discount' : ''
        );
    }

    public function salesRepCommissionItemData(array $row, float $commissionRate): array
    {
        return [
            'shoot_id' => $row['shoot_id'],
            'type' => InvoiceItem::TYPE_CHARGE,
            'description' => $this->salesRepCommissionDescription($row, $commissionRate),
            'quantity' => 1,
            'unit_amount' => $row['commission_amount'],
            'total_amount' => $row['commission_amount'],
            'recorded_at' => $row['scheduled_date'],
            'meta' => [
                'client_name' => $row['client_name'] ?? null,
                'workflow_status' => $row['workflow_status'],
                'calculation_version' => $row['calculation_version'],
                'commissionable_gross' => $row['commissionable_gross'],
                'booked_discount_amount' => $row['booked_discount_amount'],
                'commission_discount_amount' => $row['commission_discount_amount'],
                'commissionable_net' => $row['commissionable_net'],
                'commission_amount' => $row['commission_amount'],
                'excluded_fees_total' => $row['excluded_fees_total'],
                'commission_rate' => $commissionRate,
                'service_lines' => $row['service_lines'],
                'excluded_lines' => $row['excluded_lines'],
                'warnings' => $row['warnings'],
            ],
        ];
    }

    private function createSalesRepCompensationItem(Invoice $invoice, array $row): void
    {
        $amount = round((float) $row['compensation_amount'], 2);

        $invoice->items()->create([
            'shoot_id' => $row['shoot_id'],
            'shoot_compensation_id' => $row['shoot_compensation_id'],
            'type' => InvoiceItem::TYPE_CHARGE,
            'description' => sprintf(
                'Complimentary reshoot #%d - %s (Rep compensation)',
                $row['shoot_id'],
                $row['address'],
            ),
            'quantity' => 1,
            'unit_amount' => $amount,
            'total_amount' => $amount,
            'recorded_at' => $row['recorded_at'],
            'meta' => array_filter([
                'payout_kind' => 'complimentary_reshoot_compensation',
                'client_name' => $row['client_name'] ?? null,
                'commissionable_gross' => 0,
                'commission_rate' => 0,
                'commission_amount' => 0,
                'compensation_amount' => $amount,
                'compensation_mode' => $row['compensation_mode'],
                'compensation_line_type' => $row['compensation_line_type'] ?? null,
                'adjusts_compensation_id' => $row['adjusts_compensation_id'] ?? null,
                'basis_amount_snapshot' => $row['basis_amount_snapshot'],
                'rate_snapshot' => $row['rate_snapshot'],
            ], fn ($value) => $value !== null),
        ]);
    }

    /** The shoot's client at generation time, stored beside the line's address. */
    private function shootClientName(Shoot $shoot): ?string
    {
        $name = trim((string) ($shoot->client?->name ?? ''));

        return $name !== '' ? $name : null;
    }

    private function looksLikeExcludedFee(string $name): bool
    {
        return preg_match('/travel|cancel|cancellation|reschedule/i', $name) === 1;
    }

    private function buildInvoiceWarning(string $code, Shoot $shoot, string $message, array $extra = []): array
    {
        return array_merge([
            'code' => $code,
            'shoot_id' => $shoot->id,
            'address' => $shoot->address,
            'message' => $message,
        ], $extra);
    }

    private function assignMissingSalesReps(Collection $shoots): Collection
    {
        $support = app(ShootMutationSupportService::class);

        return $shoots
            ->map(function (Shoot $shoot) use ($support) {
                if ($shoot->rep_id) {
                    return $shoot;
                }

                $clientId = (int) ($shoot->client_id ?? 0);
                if ($clientId <= 0) {
                    return $shoot;
                }

                $resolvedRepId = $support->getClientRep($clientId);
                if (! $resolvedRepId) {
                    return $shoot;
                }

                $shoot->rep_id = $resolvedRepId;
                $shoot->save();
                $shoot->setRelation('rep', User::query()->find($resolvedRepId));

                return $shoot;
            })
            ->filter(fn (Shoot $shoot) => $shoot->rep_id)
            ->values();
    }

    private function isActiveSalesRep(?User $user): bool
    {
        return $this->isSalesRep($user) && ($user->account_status ?? 'active') === 'active';
    }

    private function isSalesRep(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $normalizedRoles = array_map('strtolower', self::SALES_REP_ROLES);
        $primaryRole = strtolower((string) $user->role);

        if (in_array($primaryRole, $normalizedRoles, true)) {
            return true;
        }

        $secondaryRoles = is_array($user->secondary_roles) ? $user->secondary_roles : [];

        return collect($secondaryRoles)
            ->map(fn ($role) => strtolower((string) $role))
            ->intersect($normalizedRoles)
            ->isNotEmpty();
    }

    /**
     * Generate an individual invoice for a shoot (client-facing invoice)
     */
    public function refreshClientInvoicesForShoot(Shoot $shoot, bool $preserveGeneratedItems = false): Collection
    {
        $invoiceAdjustments = app(InvoiceAdjustmentService::class);
        $invoices = $invoiceAdjustments->clientInvoicesForShoot($shoot);

        if ($invoices->isEmpty()) {
            return collect();
        }

        $refreshed = collect();
        if ($invoices->contains(fn (Invoice $invoice) => (int) $invoice->shoot_id === (int) $shoot->id)) {
            $direct = $this->generateForShoot($shoot->fresh(), $preserveGeneratedItems);
            if ($direct) {
                $refreshed->push($direct);
            }
        }

        $aggregateInvoices = $invoices->reject(
            fn (Invoice $invoice) => (int) $invoice->shoot_id === (int) $shoot->id
        );

        foreach ($aggregateInvoices as $invoice) {
            $client = User::find($invoice->user_id) ?: $shoot->client;
            if (! $client) {
                throw new \RuntimeException("Cannot refresh invoice {$invoice->id}: client is missing.");
            }

            $startValue = $invoice->period_start ?? $invoice->billing_period_start;
            $endValue = $invoice->period_end ?? $invoice->billing_period_end;
            if (! $startValue || ! $endValue) {
                throw new \RuntimeException("Cannot refresh invoice {$invoice->id}: billing period is missing.");
            }

            $refreshed->push($this->generateInvoice(
                $client,
                Invoice::ROLE_CLIENT,
                Carbon::parse($startValue),
                Carbon::parse($endValue),
                $preserveGeneratedItems
            ));
        }

        return $refreshed->unique('id')->values();
    }

    public function generateForShoot(Shoot $shoot, bool $preserveGeneratedItems = false): ?Invoice
    {
        return DB::transaction(function () use ($shoot, $preserveGeneratedItems) {
            // Serialize invoice generation per shoot. This closes the former gap
            // where regenerating an existing invoice happened outside a
            // transaction and could expose a half-rebuilt set of line items.
            $shoot = Shoot::query()->lockForUpdate()->findOrFail($shoot->id);
            $shoot->load(['client', 'photographer', 'services', 'payments.refunds', 'compReshootItems']);
            $isComplimentaryReceipt = $shoot->isComplimentaryReshoot();

            $invoiceAdjustments = app(InvoiceAdjustmentService::class);
            $existingInvoice = Invoice::query()
                ->where('role', Invoice::ROLE_CLIENT)
                ->where('shoot_id', $shoot->id)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();

            if (! $existingInvoice && ! $isComplimentaryReceipt) {
                // Period/aggregate invoices may be linked only through the pivot
                // or an attributed item. Reuse them instead of creating a second
                // client invoice for the same shoot. They must not be rebuilt as
                // single-shoot invoices because that would erase other shoots.
                $relatedInvoice = $invoiceAdjustments->preferredClientInvoiceForShoot($shoot);
                if ($relatedInvoice) {
                    $invoiceAdjustments->applyInvoiceTotalDelta($relatedInvoice, 0.0);

                    return $relatedInvoice->fresh(['shoot', 'client', 'photographer', 'items', 'shoots']);
                }
            }

            $isCancellationFeeOnly = $this->usesCancellationFeeOnlyInvoice($shoot);
            $shootAdjustmentTotal = $invoiceAdjustments
                ->billableItemsForShoot($shoot)
                ->sum(fn (InvoiceItem $item) => (float) $item->total_amount);
            $subtotal = $isComplimentaryReceipt
                ? 0.0
                : ($isCancellationFeeOnly
                    ? max((float) ($shoot->total_quote ?? 0) - $shootAdjustmentTotal, 0)
                    : (float) ($shoot->base_quote ?? 0));
            $taxAmount = ($isCancellationFeeOnly || $isComplimentaryReceipt)
                ? 0.0
                : (float) ($shoot->tax_amount ?? 0);
            $total = $isCancellationFeeOnly ? $subtotal : $subtotal + $taxAmount;
            $totalPaid = $isComplimentaryReceipt ? 0.0 : $shoot->calculateCanonicalTotalPaid();
            if ($preserveGeneratedItems && $existingInvoice && ! $isComplimentaryReceipt
                && ! $existingInvoice->hasRelatedPaymentRecords()) {
                // Older ordinary invoices can carry settlement evidence only
                // in their ledger rows. Actual payments/refunds take precedence.
                $totalPaid = max((float) $existingInvoice->amount_paid, (float) $existingInvoice->payments_total,
                    (float) $existingInvoice->items()->where('type', InvoiceItem::TYPE_PAYMENT)->sum('total_amount'));
            }

            if ($existingInvoice) {
                if (! $preserveGeneratedItems) {
                    $existingInvoice->items()
                        ->where('type', InvoiceItem::TYPE_CHARGE)
                        ->where('shoot_id', $shoot->id)
                        ->delete();
                }

                $this->createShootChargeItems($existingInvoice, $shoot, $isCancellationFeeOnly, $preserveGeneratedItems);
                $existingInvoice->shoots()->syncWithoutDetaching([$shoot->id]);

                $adjustmentTotal = $existingInvoice->items()
                    ->where('type', InvoiceItem::TYPE_EXPENSE)
                    ->get()
                    ->filter(function (InvoiceItem $item) {
                        $meta = is_array($item->meta) ? $item->meta : [];

                        return ($meta['source'] ?? null) === 'admin_misc'
                            && (bool) ($meta['bills_client'] ?? false);
                    })
                    ->sum(fn (InvoiceItem $item) => (float) $item->total_amount);

                $isPaid = ! $isComplimentaryReceipt
                    && ($total <= 0.01 || $totalPaid >= ($total - 0.01));
                $existingInvoice->forceFill([
                    'document_type' => $isComplimentaryReceipt
                        ? Invoice::DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT
                        : Invoice::DOCUMENT_TYPE_INVOICE,
                    'payment_required' => ! $isComplimentaryReceipt,
                    'subtotal' => $subtotal,
                    'tax' => $taxAmount,
                    'total' => $total,
                    'total_amount' => $total,
                    'amount_paid' => $totalPaid,
                    'is_paid' => $isPaid,
                    'status' => $isPaid
                        ? Invoice::STATUS_PAID
                        : Invoice::STATUS_SENT,
                    'paid_at' => $isPaid ? $existingInvoice->paid_at : null,
                    'due_date' => $isComplimentaryReceipt ? null : $existingInvoice->due_date,
                ])->save();
                $invoiceAdjustments->applyInvoiceTotalDelta($existingInvoice, $adjustmentTotal);

                return $existingInvoice->fresh(['shoot', 'client', 'photographer', 'items', 'shoots']);
            }

            // Generate invoice number (format: Invoice 02195)
            $lastInvoice = Invoice::whereNotNull('invoice_number')
                ->orderBy('id', 'desc')
                ->first();

            $invoiceNumber = ($isComplimentaryReceipt ? 'Receipt ' : 'Invoice ').str_pad(
                $lastInvoice ? ((int) preg_replace('/\D/', '', $lastInvoice->invoice_number)) + 1 : 1,
                5,
                '0',
                STR_PAD_LEFT
            );

            // Create invoice
            // Note: user_id, role, period_start, and period_end are required by the original schema
            // For shoot-based invoices, we use client_id as user_id and set appropriate period dates
            $shootDate = $shoot->scheduled_at ? Carbon::parse($shoot->scheduled_at) : now();
            $periodStart = $shootDate->copy()->startOfDay()->toDateString();
            $periodEnd = $shootDate->copy()->endOfDay()->toDateString();

            $userId = $this->determineInvoiceUserId($shoot);

            $isPaid = ! $isComplimentaryReceipt
                && ($total <= 0.01 || $totalPaid >= ($total - 0.01));
            $invoiceData = [
                'user_id' => $userId,
                'role' => Invoice::ROLE_CLIENT,
                'document_type' => $isComplimentaryReceipt
                    ? Invoice::DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT
                    : Invoice::DOCUMENT_TYPE_INVOICE,
                'payment_required' => ! $isComplimentaryReceipt,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'invoice_number' => $invoiceNumber,
                'issue_date' => now(),
                'due_date' => $isComplimentaryReceipt
                    ? null
                    : ($shoot->scheduled_at ? Carbon::parse($shoot->scheduled_at)->addDays(30) : now()->addDays(30)),
                'subtotal' => $subtotal,
                'tax' => $taxAmount,
                'total' => $total,
                'total_amount' => $total,
                'amount_paid' => $totalPaid,
                'is_paid' => $isPaid,
                'is_sent' => true,
                'status' => $isPaid
                    ? Invoice::STATUS_PAID
                    : Invoice::STATUS_SENT,
                'paid_at' => null,
            ];

            $optionalColumns = [
                'billing_period_start' => $periodStart,
                'billing_period_end' => $periodEnd,
                'shoot_id' => $shoot->id,
                'client_id' => $shoot->client_id,
                'photographer_id' => $shoot->photographer_id,
            ];

            foreach ($optionalColumns as $column => $value) {
                if ($this->invoiceTableHasColumn($column)) {
                    $invoiceData[$column] = $value;
                }
            }

            $invoice = Invoice::create($invoiceData);

            $this->createShootChargeItems($invoice, $shoot, $isCancellationFeeOnly);
            $invoice->shoots()->syncWithoutDetaching([$shoot->id]);
            $invoiceAdjustments->applyInvoiceTotalDelta($invoice, 0.0);

            return $invoice->fresh(['shoot', 'client', 'photographer', 'items', 'shoots']);
        });
    }

    /**
     * Generate a cancellation fee invoice for a shoot
     */
    public function generateCancellationFeeInvoice(Shoot $shoot, float $cancellationFee = 60.00): ?Invoice
    {
        return DB::transaction(function () use ($shoot, $cancellationFee) {
            $shoot->load(['client']);

            // Generate invoice number
            $lastInvoice = Invoice::whereNotNull('invoice_number')
                ->orderBy('id', 'desc')
                ->first();

            $invoiceNumber = 'Invoice '.str_pad(
                $lastInvoice ? ((int) preg_replace('/\D/', '', $lastInvoice->invoice_number)) + 1 : 1,
                5,
                '0',
                STR_PAD_LEFT
            );

            $userId = $this->determineInvoiceUserId($shoot);
            $now = now();

            $invoiceData = [
                'user_id' => $userId,
                'role' => Invoice::ROLE_CLIENT,
                'period_start' => $now->toDateString(),
                'period_end' => $now->toDateString(),
                'invoice_number' => $invoiceNumber,
                'issue_date' => $now,
                'due_date' => $now->copy()->addDays(7), // 7 days to pay cancellation fee
                'subtotal' => $cancellationFee,
                'tax' => 0, // Cancellation fee is not taxed
                'total' => $cancellationFee,
                'total_amount' => $cancellationFee,
                'amount_paid' => 0,
                'is_paid' => false,
                'is_sent' => true,
                'status' => Invoice::STATUS_SENT,
            ];

            $optionalColumns = [
                'billing_period_start' => $now->toDateString(),
                'billing_period_end' => $now->toDateString(),
                'shoot_id' => $shoot->id,
                'client_id' => $shoot->client_id,
            ];
            $note = 'Cancellation fee for shoot at '.$shoot->address;
            if ($this->invoiceTableHasColumn('notes')) {
                $optionalColumns['notes'] = $note;
            } elseif ($this->invoiceTableHasColumn('modification_notes')) {
                $optionalColumns['modification_notes'] = $note;
            }

            foreach ($optionalColumns as $column => $value) {
                if ($this->invoiceTableHasColumn($column)) {
                    $invoiceData[$column] = $value;
                }
            }

            $invoice = Invoice::create($invoiceData);

            // Create invoice item for cancellation fee
            $invoice->items()->create([
                'shoot_id' => $shoot->id,
                'type' => InvoiceItem::TYPE_CHARGE,
                'description' => 'Cancellation Fee - '.$shoot->address,
                'quantity' => 1,
                'unit_amount' => $cancellationFee,
                'total_amount' => $cancellationFee,
                'recorded_at' => $now,
                'meta' => [
                    'type' => 'cancellation_fee',
                    'shoot_id' => $shoot->id,
                    'shoot_address' => $shoot->address,
                ],
            ]);

            return $invoice->fresh(['shoot', 'client', 'items']);
        });
    }

    public function createCancellationPhotographerPayouts(Shoot $shoot, float $payoutTotal = 50.00): Collection
    {
        return DB::transaction(function () use ($shoot, $payoutTotal) {
            $photographerIds = $this->eligibleCancellationPayoutPhotographerIds($shoot);
            if ($photographerIds->isEmpty() || $payoutTotal <= 0) {
                return collect();
            }

            $shares = $this->splitAmountEqually($payoutTotal, $photographerIds->count());
            $scheduledAt = $this->resolveShootScheduledAt($shoot) ?? now();
            $periodStart = $scheduledAt->copy()->startOfDay()->toDateString();
            $periodEnd = $scheduledAt->copy()->endOfDay()->toDateString();
            $created = collect();

            foreach ($photographerIds->values() as $index => $photographerId) {
                $existingItem = InvoiceItem::query()
                    ->where('shoot_id', $shoot->id)
                    ->where('type', InvoiceItem::TYPE_CHARGE)
                    ->get()
                    ->first(function (InvoiceItem $item) use ($photographerId) {
                        $meta = is_array($item->meta) ? $item->meta : [];

                        return ($meta['type'] ?? null) === 'cancellation_photographer_payout'
                            && (int) ($meta['photographer_id'] ?? 0) === (int) $photographerId;
                    });

                if ($existingItem) {
                    $created->push($existingItem->invoice()->first());

                    continue;
                }

                $invoice = Invoice::firstOrCreate(
                    [
                        'user_id' => $photographerId,
                        'role' => Invoice::ROLE_PHOTOGRAPHER,
                        'photographer_id' => $photographerId,
                        'period_start' => $periodStart,
                        'period_end' => $periodEnd,
                    ],
                    [
                        'billing_period_start' => $periodStart,
                        'billing_period_end' => $periodEnd,
                        'status' => Invoice::STATUS_DRAFT,
                        'approval_status' => Invoice::APPROVAL_STATUS_PENDING,
                        'total_amount' => 0,
                        'amount_paid' => 0,
                        'is_sent' => false,
                        'is_paid' => false,
                    ]
                );

                $invoice->items()->create([
                    'shoot_id' => $shoot->id,
                    'type' => InvoiceItem::TYPE_CHARGE,
                    'description' => 'Cancellation Payout - '.($shoot->address ?: 'Shoot #'.$shoot->id),
                    'quantity' => 1,
                    'unit_amount' => $shares[$index],
                    'total_amount' => $shares[$index],
                    'recorded_at' => now(),
                    'meta' => [
                        'type' => 'cancellation_photographer_payout',
                        'shoot_id' => $shoot->id,
                        'photographer_id' => $photographerId,
                        'payout_total' => round($payoutTotal, 2),
                        'eligible_photographer_count' => $photographerIds->count(),
                    ],
                ]);

                $invoice->shoots()->syncWithoutDetaching([$shoot->id]);
                $invoice->refreshTotals();
                $invoice->recordAuditEvent('cancellation_payout_added', null, 'Cancellation payout added.', [
                    'shoot_id' => $shoot->id,
                    'payout_amount' => $shares[$index],
                ]);
                $created->push($invoice->fresh(['photographer', 'items', 'shoots']));
            }

            return $created->filter()->values();
        });
    }

    protected function eligibleCancellationPayoutPhotographerIds(Shoot $shoot): Collection
    {
        $shoot->loadMissing(['serviceItems.photographer', 'photographer']);
        $shootScheduledAt = $this->resolveShootScheduledAt($shoot);

        $photographerIds = collect();

        foreach ($shoot->serviceItems as $serviceItem) {
            $serviceScheduledAt = ! $serviceItem->scheduled_at && ! $shoot->scheduled_at && ! $shoot->time
                ? null
                : app(ScheduleInstantResolver::class)->forServiceItem($shoot, $serviceItem);

            if ($serviceScheduledAt && ! $this->isWithinCancellationFeeWindow($serviceScheduledAt)) {
                continue;
            }

            $photographerId = $serviceItem->photographer_id ?? $shoot->photographer_id;
            if ($photographerId) {
                $photographerIds->push((int) $photographerId);
            }
        }

        if ($photographerIds->isEmpty() && $shoot->photographer_id && $shootScheduledAt && $this->isWithinCancellationFeeWindow($shootScheduledAt)) {
            $photographerIds->push((int) $shoot->photographer_id);
        }

        return $photographerIds->unique()->values();
    }

    protected function splitAmountEqually(float $amount, int $recipientCount): array
    {
        $totalCents = (int) round($amount * 100);
        $baseCents = intdiv($totalCents, $recipientCount);
        $remainder = $totalCents % $recipientCount;
        $shares = [];

        for ($index = 0; $index < $recipientCount; $index++) {
            $shares[] = ($baseCents + ($index < $remainder ? 1 : 0)) / 100;
        }

        return $shares;
    }

    protected function resolveShootScheduledAt(Shoot $shoot): ?Carbon
    {
        if (! $shoot->scheduled_at && (! $shoot->scheduled_date || ! $shoot->time)) {
            return null;
        }

        return app(ScheduleInstantResolver::class)->forShoot($shoot);
    }

    protected function isWithinCancellationFeeWindow(Carbon $scheduledAt): bool
    {
        return app(ScheduleInstantResolver::class)->isWithinCancellationFeeWindowAt($scheduledAt);
    }

    protected function createShootChargeItems(Invoice $invoice, Shoot $shoot, bool $isCancellationFeeOnly = false, bool $preserveGeneratedItems = false): void
    {
        $existingGeneratedItems = $preserveGeneratedItems
            ? $invoice->items()->where('type', InvoiceItem::TYPE_CHARGE)->where('shoot_id', $shoot->id)->get()
            : null;
        $retainedItemIds = [];
        $isComplimentaryReceipt = $shoot->isComplimentaryReshoot();
        $reshootItems = $shoot->relationLoaded('compReshootItems')
            ? $shoot->compReshootItems->keyBy('shoot_service_id')
            : $shoot->compReshootItems()->get()->keyBy('shoot_service_id');
        $pricingSnapshot = ($isComplimentaryReceipt || $isCancellationFeeOnly) ? null : app(InvoicePricingBreakdown::class)->snapshotForShoot($shoot);

        foreach ($shoot->services as $service) {
            $reshootItem = $reshootItems->get($service->pivot->id);
            $quantity = (int) ($reshootItem?->quantity_snapshot ?? $service->pivot->quantity ?? 1);
            $nominalUnitAmount = (float) (
                $reshootItem?->nominal_unit_price_snapshot
                ?? $service->pivot->nominal_value_snapshot
                ?? $service->pivot->price
                ?? $service->price
                ?? 0
            );
            $nominalTotalAmount = (float) (
                $reshootItem?->nominal_total_snapshot
                ?? ($nominalUnitAmount * $quantity)
            );
            $servicePrice = $isComplimentaryReceipt ? 0.0 : $nominalUnitAmount;
            $originalAmount = $servicePrice * $quantity;

            $meta = [
                'service_id' => $service->id,
                'shoot_service_id' => $service->pivot->id,
                'shoot_unit_id' => $service->pivot->shoot_unit_id,
                'unit_label' => $shoot->units->firstWhere('id', $service->pivot->shoot_unit_id)?->label,
                'pricing_snapshot' => $pricingSnapshot,
                'service_name' => $reshootItem?->service_name_snapshot
                    ?? $service->name
                    ?? $service->service_name,
            ];

            if ($isComplimentaryReceipt) {
                $meta = array_merge($meta, [
                    'complimentary_reshoot' => true,
                    'comp_reshoot_item_id' => $reshootItem?->id,
                    'reason_code' => $reshootItem?->reason_code,
                    'nominal_unit_amount' => round($nominalUnitAmount, 2),
                    'nominal_total_amount' => round($nominalTotalAmount, 2),
                ]);
            }

            if ($isCancellationFeeOnly) {
                $meta['cancelled_service_charge'] = true;
                $meta['waived_due_to_cancellation'] = true;
                $meta['original_amount'] = round($originalAmount, 2);
            }

            $this->persistClientInvoiceItem($invoice, [
                'shoot_id' => $shoot->id,
                'type' => InvoiceItem::TYPE_CHARGE,
                'description' => $isComplimentaryReceipt
                    ? 'Complimentary - '.($meta['service_name'] ?: 'Service')
                    : $this->describeShootService($shoot, $service),
                'quantity' => $quantity,
                'unit_amount' => $servicePrice,
                'total_amount' => ($isCancellationFeeOnly || $isComplimentaryReceipt) ? 0 : $originalAmount,
                'recorded_at' => $shoot->scheduled_at ?? $shoot->scheduled_date,
                'meta' => $meta,
            ], $existingGeneratedItems, $retainedItemIds);
        }

        if (! $isCancellationFeeOnly) {
            $this->deleteStaleClientChargeItems($invoice, $existingGeneratedItems, $retainedItemIds);
            return;
        }

        $billableAdjustments = app(InvoiceAdjustmentService::class)
            ->billableItemsForShoot($shoot)
            ->sum(fn (InvoiceItem $item) => (float) $item->total_amount);
        $cancellationFee = max((float) ($shoot->total_quote ?? 0) - $billableAdjustments, 0);
        if ($cancellationFee <= 0) {
            $this->deleteStaleClientChargeItems($invoice, $existingGeneratedItems, $retainedItemIds);
            return;
        }

        $this->persistClientInvoiceItem($invoice, [
            'shoot_id' => $shoot->id,
            'type' => InvoiceItem::TYPE_CHARGE,
            'description' => 'Cancellation Fee - '.$shoot->address,
            'quantity' => 1,
            'unit_amount' => $cancellationFee,
            'total_amount' => $cancellationFee,
            'recorded_at' => now(),
            'meta' => [
                'type' => 'cancellation_fee',
                'cancellation_fee' => true,
                'shoot_id' => $shoot->id,
                'shoot_address' => $shoot->address,
            ],
        ], $existingGeneratedItems, $retainedItemIds);
        $this->deleteStaleClientChargeItems($invoice, $existingGeneratedItems, $retainedItemIds);
    }

    /** Reuse generated ledger rows without discarding their external/audit metadata. */
    private function persistClientInvoiceItem(Invoice $invoice, array $payload, ?Collection $existing, array &$retainedIds): InvoiceItem
    {
        $meta = $payload['meta'] ?? [];
        $candidates = $existing?->filter(fn (InvoiceItem $item) => ! isset($retainedIds[$item->id])
            && $item->type === $payload['type'] && (int) $item->shoot_id === (int) ($payload['shoot_id'] ?? 0));
        $item = null;
        if ($candidates !== null) {
            if (isset($meta['payment_id'])) {
                $item = $candidates->first(fn (InvoiceItem $candidate) => (string) data_get($candidate->meta, 'payment_id') === (string) $meta['payment_id']);
            } elseif (isset($meta['shoot_service_id'])) {
                $item = $candidates->first(fn (InvoiceItem $candidate) => (string) data_get($candidate->meta, 'shoot_service_id') === (string) $meta['shoot_service_id']);
                $item ??= $candidates->first(fn (InvoiceItem $candidate) => ! data_get($candidate->meta, 'shoot_service_id')
                    && (string) data_get($candidate->meta, 'service_id') === (string) $meta['service_id']
                    && (! data_get($candidate->meta, 'shoot_unit_id') || (string) data_get($candidate->meta, 'shoot_unit_id') === (string) ($meta['shoot_unit_id'] ?? '')));
            } else {
                $item = $candidates->first(fn (InvoiceItem $candidate) => ! data_get($candidate->meta, 'shoot_service_id')
                    && ! data_get($candidate->meta, 'service_id')
                    && (data_get($candidate->meta, 'type') === 'cancellation_fee') === (($meta['type'] ?? null) === 'cancellation_fee'));
            }
        }
        if ($item) {
            $payload['meta'] = array_replace(is_array($item->meta) ? $item->meta : [], $meta);
            $item->fill($payload)->save();
        } else {
            $item = $invoice->items()->create($payload);
        }
        $retainedIds[$item->id] = true;

        return $item;
    }

    private function deleteStaleClientChargeItems(Invoice $invoice, ?Collection $existing, array $retainedIds): void
    {
        $staleIds = $existing?->reject(fn (InvoiceItem $item) => isset($retainedIds[$item->id]))->pluck('id');
        if ($staleIds?->isNotEmpty()) {
            $invoice->items()->whereKey($staleIds->all())->delete();
        }
    }

    protected function describeShootService(Shoot $shoot, Service $service): string
    {
        $description = $service->name ?? $service->service_name ?? 'Service';
        if ($service->pivot?->shoot_unit_id) {
            $unit = $shoot->units->firstWhere('id', $service->pivot->shoot_unit_id);
            if ($unit) {
                return $unit->label.' · '.$description.($unit->sqft ? ' ('.$unit->sqft.' SQFT)' : '');
            }
        }

        if ($service->usesAreaPricing()) {
            return $description;
        }

        if (stripos($description, 'floor plan') !== false || stripos($description, 'floorplan') !== false) {
            return $description.' (1-2999 SQFT)';
        }

        if (stripos($description, 'hdr') === false && stripos($description, 'photo') === false) {
            return $description;
        }

        $propertyDetails = is_array($shoot->property_details)
            ? $shoot->property_details
            : (is_string($shoot->property_details) ? json_decode($shoot->property_details, true) : []);
        $sqft = $propertyDetails['sqft'] ?? $propertyDetails['squareFeet'] ?? 0;

        if ($sqft >= 1501 && $sqft <= 3000) {
            return $description.' (1501-3000 SQFT)';
        }
        if ($sqft >= 3001 && $sqft <= 5000) {
            return $description.' (3001-5000 SQFT)';
        }
        if ($sqft >= 5001 && $sqft <= 7000) {
            return $description.' (5001-7000 SQFT)';
        }
        if ($sqft >= 7001 && $sqft <= 10000) {
            return $description.' (7001-10000 SQFT)';
        }

        return $description.' (1-1500 SQFT)';
    }

    protected function usesCancellationFeeOnlyInvoice(Shoot $shoot): bool
    {
        $status = strtolower((string) ($shoot->workflow_status ?? $shoot->status));
        if ($status !== strtolower(Shoot::STATUS_CANCELLED)) {
            return false;
        }

        $total = (float) ($shoot->total_quote ?? 0);
        $billableAdjustments = app(InvoiceAdjustmentService::class)
            ->billableItemsForShoot($shoot)
            ->sum(fn (InvoiceItem $item) => (float) $item->total_amount);
        $cancellationPayable = max($total - $billableAdjustments, 0);
        $originalServiceSubtotal = (float) $shoot->services->sum(function ($service) {
            $servicePrice = (float) ($service->pivot->price ?? $service->price ?? 0);
            $quantity = (int) ($service->pivot->quantity ?? 1);

            return $servicePrice * $quantity;
        });

        return $cancellationPayable > 0
            && $originalServiceSubtotal > $cancellationPayable + 0.01;
    }

    protected function determineInvoiceUserId(Shoot $shoot): int
    {
        $candidateIds = [
            $shoot->client_id,
            $shoot->created_by,
            $shoot->rep_id,
        ];

        foreach ($candidateIds as $candidateId) {
            if ($candidateId && User::whereKey($candidateId)->exists()) {
                return (int) $candidateId;
            }
        }

        $fallbackId = User::whereIn('role', ['superadmin', 'admin'])->orderBy('id')->value('id')
            ?? User::orderBy('id')->value('id');

        if ($fallbackId) {
            return (int) $fallbackId;
        }

        throw new \RuntimeException('Unable to determine user_id for invoice creation');
    }

    protected function invoiceTableHasColumn(string $column): bool
    {
        static $columns;

        if ($columns === null) {
            $columns = Schema::getColumnListing((new Invoice)->getTable());
        }

        return in_array($column, $columns, true);
    }

    protected function generateNextInvoiceNumber(): string
    {
        $lastInvoice = Invoice::whereNotNull('invoice_number')
            ->orderByDesc('id')
            ->first();

        $lastNumber = $lastInvoice
            ? (int) preg_replace('/\D/', '', (string) $lastInvoice->invoice_number)
            : 0;

        return 'Invoice '.str_pad((string) ($lastNumber + 1), 5, '0', STR_PAD_LEFT);
    }
}
