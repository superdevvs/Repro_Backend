<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Shoot;
use App\Models\User;
use App\Services\Invoices\InvoiceAdjustmentService;
use App\Services\Invoices\InvoiceAdjustmentAccess;
use App\Services\InvoiceService;
use App\Services\MailService;
use App\Services\Messaging\AutomationService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly InvoiceAdjustmentService $invoiceAdjustments,
        private readonly InvoiceAdjustmentAccess $adjustmentAccess
    ) {}

    public function index(Request $request)
    {
        $perPage = min($request->integer('per_page', 15), 100);

        $query = Invoice::query()->with('user');

        if ($request->boolean('with_items')) {
            $query->with('items');
        }

        if ($role = $request->query('role')) {
            $query->where('role', $role);
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($userId = $request->query('user_id')) {
            $query->where('user_id', $userId);
        }

        $invoices = $query
            ->orderByDesc('period_start')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json($invoices);
    }

    public function show(Invoice $invoice)
    {
        return response()->json(
            $invoice
                ->load([
                    'items',
                    'user',
                    'client',
                    'photographer',
                    'payments',
                    'shoot',
                    'shoot.client',
                    'shoot.photographer',
                    'shoot.payments',
                    'shoots',
                    'shoots.client',
                    'shoots.photographer',
                    'shoots.payments',
                ])
                ->applyResolvedPaymentMetadata()
        );
    }

    public function generate(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'role' => ['required', 'in:'.implode(',', [Invoice::ROLE_CLIENT, Invoice::ROLE_PHOTOGRAPHER])],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
        ]);

        $user = User::findOrFail($data['user_id']);

        $invoice = $this->invoiceService->generateInvoice(
            $user,
            $data['role'],
            Carbon::parse($data['period_start']),
            Carbon::parse($data['period_end'])
        )->loadMissing('user');

        return response()->json([
            'message' => 'Invoice generated successfully.',
            'data' => $this->serializeGeneratedInvoice($invoice),
        ], 201);
    }

    public function send(Invoice $invoice)
    {
        $invoice->markSent();

        return response()->json([
            'message' => 'Invoice marked as sent.',
            'data' => $invoice->fresh(['items', 'user']),
        ]);
    }

    public function markPaid(Request $request, Invoice $invoice)
    {
        if ($invoice->role === Invoice::ROLE_PHOTOGRAPHER) {
            return app(\App\Http\Controllers\InvoiceController::class)->markPaid($request, $invoice);
        }

        if (! $invoice->requiresPayment()) {
            return response()->json([
                'message' => 'This complimentary receipt does not require payment.',
            ], 422);
        }

        $this->invoiceAdjustments->assertClientPaymentAllowedForInvoice($invoice);

        if ($invoice->isPayoutInvoice() && ! $invoice->isAccountsApproved()) {
            return response()->json([
                'message' => 'Accounts approval is required before a staff payout can be marked paid.',
            ], 422);
        }

        $data = $request->validate([
            'paid_at' => ['nullable', 'date'],
            'amount_paid' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'in:square,zelle,cash,check,ach,other,manual,bank_transfer'],
            'payment_details' => ['nullable', 'array'],
        ]);

        $paymentType = $data['payment_method'] ?? null;
        $paymentDetails = $data['payment_details'] ?? null;
        $paymentMethod = $paymentType
            ? match ($paymentType) {
                'bank_transfer' => 'ach',
                'manual' => 'other',
                default => $paymentType,
            }
        : null;

        if ($paymentMethod === 'other') {
            $notes = is_array($paymentDetails) ? ($paymentDetails['notes'] ?? null) : null;
            if (! $notes) {
                if ($paymentType === 'manual') {
                    $paymentDetails = ['notes' => 'Legacy manual payment'];
                } else {
                    return response()->json([
                        'message' => 'Payment notes are required for Other payments',
                    ], 422);
                }
            }
        }

        if ($paymentMethod === 'check') {
            $checkNumber = is_array($paymentDetails) ? ($paymentDetails['check_number'] ?? null) : null;
            if (! $checkNumber) {
                return response()->json([
                    'message' => 'Check number is required for check payments',
                ], 422);
            }
        }

        if ($paymentMethod && in_array($paymentMethod, ['check', 'ach'], true) && empty($data['paid_at'])) {
            return response()->json([
                'message' => 'Payment date is required for check and ACH payments',
            ], 422);
        }

        $invoiceTotal = round((float) ($invoice->total ?? $invoice->total_amount ?? 0), 2);
        $currentPaid = round($invoice->totalPaid(), 2);
        if (! $invoice->hasRelatedPaymentRecords() && $currentPaid <= 0 && $invoice->getAttribute('amount_paid') !== null) {
            $currentPaid = round((float) $invoice->getAttribute('amount_paid'), 2);
        }
        $remainingBalance = round(max($invoiceTotal - $currentPaid, 0), 2);
        $paymentAmount = array_key_exists('amount_paid', $data)
            ? round((float) ($data['amount_paid'] ?? 0), 2)
            : $remainingBalance;

        if ($paymentAmount <= 0) {
            $paymentAmount = $remainingBalance;
        }

        if ($remainingBalance > 0 && $paymentAmount > ($remainingBalance + 0.01)) {
            return response()->json([
                'message' => 'Payment amount cannot exceed the remaining balance',
                'data' => [
                    'remaining_balance' => $remainingBalance,
                ],
            ], 422);
        }

        if ($remainingBalance <= 0) {
            $paymentAmount = 0.0;
        }

        if ($invoice->role === Invoice::ROLE_CLIENT
            && $paymentAmount > 0
            && $this->invoiceAdjustments->relatedShoots($invoice)->count() > 1) {
            return response()->json([
                'message' => 'This invoice covers multiple shoots. Record the payment against a specific shoot so it can be allocated correctly.',
            ], 422);
        }

        $paidAt = isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : now();
        $amountPaid = round(
            min(
                $currentPaid + $paymentAmount,
                $invoiceTotal > 0 ? $invoiceTotal : ($currentPaid + $paymentAmount)
            ),
            2
        );
        $isNonPositivePayoutSettlement = $invoice->isPayoutInvoice() && $invoiceTotal <= 0;
        $isPaid = $invoiceTotal > 0
            ? $amountPaid >= ($invoiceTotal - 0.01)
            : $isNonPositivePayoutSettlement;
        $effectivePaidAt = $paymentAmount > 0 || $isNonPositivePayoutSettlement
            ? $paidAt
            : ($invoice->latestCompletedPayment()?->processed_at ?? $invoice->paid_at ?? now());

        $invoice->fill([
            'amount_paid' => $amountPaid,
            'is_paid' => $isPaid,
            'paid_at' => $isPaid ? $effectivePaidAt : null,
            'status' => $isPaid
                ? Invoice::STATUS_PAID
                : (($invoice->status ?? Invoice::STATUS_SENT) === Invoice::STATUS_DRAFT
                    ? Invoice::STATUS_SENT
                    : ($invoice->status ?? Invoice::STATUS_SENT)),
        ]);

        if ($paymentMethod !== null) {
            $invoice->payment_method = $paymentMethod;
            $invoice->payment_details = $paymentDetails;
        }

        $invoice->save();
        $clientPayment = $this->syncShootPaymentFromInvoice($invoice, $paymentAmount, $paymentMethod, $paymentDetails, $paidAt);
        if (!$isPaid && $paymentAmount > 0) $invoice->recordAuditEvent('payment_recorded',$request->user(),'Partial payment recorded.',['payment_amount'=>$paymentAmount,'amount_paid'=>$amountPaid,'payment_method'=>$paymentMethod,'paid_at'=>$paidAt->toISOString()]);
        if ($isPaid) {
            $this->markPayoutShootsPaid($invoice, $paidAt);
            $invoice->recordAuditEvent('paid', $request->user(), $isNonPositivePayoutSettlement
                ? 'Non-positive payout adjustment settled with no cash payment.'
                : 'Invoice payment marked as sent.', [
                'amount_paid' => $amountPaid,
                'payment_amount' => $paymentAmount,
                'payment_method' => $paymentMethod,
                'paid_at' => $paidAt->toISOString(),
                'settlement_type' => $isNonPositivePayoutSettlement ? 'non_positive_adjustment' : 'payment',
            ]);
        }

        $invoice->loadMissing(['client', 'photographer', 'shoot', 'shoot.client']);
        $context = [
            'invoice' => $invoice,
            'invoice_id' => $invoice->id,
        ];
        if ($invoice->client) {
            $context['client'] = $invoice->client;
            $context['account_id'] = $invoice->client_id;
        } elseif ($invoice->photographer) {
            $context['photographer'] = $invoice->photographer;
            $context['account_id'] = $invoice->photographer_id;
        }
        app(AutomationService::class)->handleEvent('INVOICE_PAID', $context);

        // Use the exact durable transaction row. Amount-based lookup can select
        // the wrong receipt when two equal partial payments exist.
        if ($clientPayment) {
            try {
                app(AutomationService::class)->queueAcceptedPaymentReceipt([$clientPayment]);
            } catch (\Throwable $emailError) {
                \App\Services\ApiErrorResponder::log($emailError, 'warning');
            }
        }

        return response()->json([
            'message' => 'Invoice marked as paid.',
            'data' => $this->buildInvoiceResponse($invoice),
        ]);
    }

    private function syncShootPaymentFromInvoice(
        Invoice $invoice,
        float $paymentAmount,
        ?string $paymentMethod,
        mixed $paymentDetails,
        Carbon $paidAt
    ): ?Payment {
        if ($paymentAmount <= 0 || $invoice->role !== Invoice::ROLE_CLIENT) {
            return null;
        }

        $relatedShoots = $this->invoiceAdjustments->relatedShoots($invoice);
        if ($relatedShoots->isEmpty() && $invoice->items()->where('meta->source','manual_invoice')->exists()) {
            return Payment::create(['invoice_id'=>$invoice->id,'amount'=>$paymentAmount,'currency'=>'USD','payment_method'=>$paymentMethod,'payment_details'=>is_array($paymentDetails)?$paymentDetails:null,'status'=>Payment::STATUS_COMPLETED,'processed_at'=>$paidAt]);
        }
        if ($relatedShoots->count() !== 1) {
            return null;
        }
        $shoot = $relatedShoots->first();

        $this->invoiceAdjustments->assertClientPaymentAllowedForShoot($shoot);

        $payment = Payment::create([
            'shoot_id' => $shoot->id,
            'invoice_id' => $invoice->id,
            'amount' => $paymentAmount,
            'currency' => 'USD',
            'payment_method' => $paymentMethod,
            'payment_details' => is_array($paymentDetails) ? $paymentDetails : null,
            'status' => Payment::STATUS_COMPLETED,
            'processed_at' => $paidAt,
        ]);

        $shoot->loadMissing('payments');
        $shoot->syncPaymentStatusFromRecords($paymentMethod ?: $shoot->payment_type);
        $this->invoiceAdjustments->reconcileClientInvoicesForShoot(
            $shoot,
            $payment,
            $paymentMethod,
            $paymentDetails
        );

        return $payment->loadMissing('shoot.client');
    }

    private function markPayoutShootsPaid(Invoice $invoice, Carbon $paidAt): void
    {
        if (! in_array($invoice->role, [Invoice::ROLE_PHOTOGRAPHER, Invoice::ROLE_SALES_REP], true)) {
            return;
        }

        $invoice->loadMissing('shoots');

        foreach ($invoice->shoots as $shoot) {
            if ($shoot->isComplimentaryReshoot()) {
                continue;
            }

            $updateData = [];

            if ($invoice->photographer_id && ! $shoot->photographer_paid_at) {
                $updateData['photographer_paid_at'] = $paidAt;
                $updateData['photographer_paid_invoice_id'] = $invoice->id;
            }

            if ($invoice->sales_rep_id && ! $shoot->sales_rep_paid_at) {
                $updateData['sales_rep_paid_at'] = $paidAt;
                $updateData['sales_rep_paid_invoice_id'] = $invoice->id;
            }

            if (! empty($updateData)) {
                $shoot->update($updateData);
            }
        }
    }

    private function buildInvoiceResponse(Invoice $invoice): Invoice
    {
        return $invoice
            ->fresh([
                'items',
                'user',
                'client',
                'photographer',
                'payments',
                'shoot',
                'shoot.client',
                'shoot.photographer',
                'shoot.payments',
                'shoots',
                'shoots.client',
                'shoots.photographer',
                'shoots.payments',
            ])
            ->applyResolvedPaymentMetadata();
    }

    public function addMiscItem(Request $request, Invoice $invoice)
    {
        $this->adjustmentAccess->authorize($invoice, $request->user(), $request->boolean('bills_client'));
        $data = $request->validate([
            'description' => ['required', 'string', 'max:500'],
            'amount' => ['required', 'numeric'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            // When true the adjustment is added to the client payable (shoot.total_quote).
            // Defaults to false so adjustments never silently increase what a client owes.
            'bills_client' => ['nullable', 'boolean'],
            // Free-form classifier, e.g. "misc" or "virtual_staging".
            'charge_type' => ['nullable', 'string', 'max:50'],
            // Optional client-supplied idempotency key to prevent double-submit duplicates.
            'dedupe_key' => ['nullable', 'string', 'max:100'],
            // Required when a period invoice contains more than one shoot.
            'shoot_id' => ['nullable', 'integer', 'exists:shoots,id'],
        ]);

        $quantity = $data['quantity'] ?? 1;
        $billsClient = (bool) ($data['bills_client'] ?? false);
        $chargeType = $data['charge_type'] ?? 'misc';
        $dedupeKey = $data['dedupe_key'] ?? null;
        $totalAmount = round($quantity * (float) $data['amount'], 2);

        try {
            DB::beginTransaction();
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->adjustmentAccess->authorize($invoice, $request->user(), $billsClient);
            $targetShoot = $this->invoiceAdjustments->resolveTargetShoot(
                $invoice,
                $data['shoot_id'] ?? null,
                $billsClient
            );

            // Idempotency guard: if an identical dedupe_key already exists on this invoice,
            // return the existing item instead of creating a duplicate (double-click / retry).
            if ($dedupeKey !== null) {
                $existing = $invoice->items()
                    ->where('type', InvoiceItem::TYPE_EXPENSE)
                    ->where('meta->source', 'admin_misc')
                    ->where('meta->dedupe_key', $dedupeKey)
                    ->first();

                if ($existing) {
                    $affectedShoots = $this->invoiceAdjustments->relatedShoots($invoice);
                    if ($existing->shoot_id) {
                        $itemShoot = Shoot::find($existing->shoot_id);
                        if ($itemShoot) {
                            $affectedShoots->push($itemShoot);
                        }
                    }
                    $affectedShoots = $affectedShoots
                        ->unique(fn (Shoot $shoot) => (int) $shoot->id)
                        ->values();
                    DB::commit();

                    return response()->json([
                        'message' => 'Misc item already added',
                        'item' => $existing,
                        'invoice' => $this->buildInvoiceResponse($invoice),
                        'affected_shoot_ids' => $affectedShoots->pluck('id')->values()->all(),
                    ], 200);
                }
            }

            $item = $invoice->items()->create([
                'shoot_id' => $targetShoot?->id,
                'type' => InvoiceItem::TYPE_EXPENSE,
                'description' => $data['description'],
                'quantity' => $quantity,
                'unit_amount' => $data['amount'],
                'total_amount' => $totalAmount,
                'recorded_at' => now(),
                'meta' => array_filter([
                    'source' => 'admin_misc',
                    'bills_client' => $billsClient,
                    'charge_type' => $chargeType,
                    'dedupe_key' => $dedupeKey,
                ], fn ($value) => $value !== null),
            ]);

            if ($billsClient && abs($totalAmount) >= 0.005) {
                $this->invoiceAdjustments->applyInvoiceTotalDelta($invoice, $totalAmount);
            }
            $invoice->update([
                'modified_by' => $request->user()?->id,
                'modified_at' => now(),
            ]);

            // Only billable adjustments move the canonical client payable.
            $updatedShoot = $billsClient
                ? $this->invoiceAdjustments->applyShootPayableDelta($targetShoot, $totalAmount)
                : $targetShoot;

            DB::commit();

            $affectedShoots = $this->invoiceAdjustments->relatedShoots($invoice)
                ->when($updatedShoot, fn ($shoots) => $shoots->push($updatedShoot))
                ->unique(fn (Shoot $shoot) => (int) $shoot->id)
                ->values();
            $this->invoiceAdjustments->invalidateShootCaches($affectedShoots);

            return response()->json([
                'message' => 'Misc item added successfully',
                'item' => $item,
                'invoice' => $this->buildInvoiceResponse($invoice),
                'affected_shoot_ids' => $affectedShoots->pluck('id')->values()->all(),
            ], 201);
        } catch (ValidationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();

            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'message' => 'Failed to add misc item',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e),
            ], 500);
        }
    }

    public function updateMiscItem(Request $request, Invoice $invoice, InvoiceItem $item)
    {
        $this->adjustmentAccess->authorize($invoice, $request->user(), $request->boolean('bills_client') || (bool) data_get($item->meta, 'bills_client'));
        $data = $request->validate([
            'description' => ['required', 'string', 'max:500'],
            'amount' => ['required', 'numeric'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'bills_client' => ['nullable', 'boolean'],
            'charge_type' => ['nullable', 'string', 'max:50'],
            'shoot_id' => ['nullable', 'integer', 'exists:shoots,id'],
        ]);

        try {
            DB::beginTransaction();

            // Route-model instances may be stale by the time a concurrent
            // request reaches this point. Lock and re-read both records before
            // deriving ownership, the previous contribution, or either target.
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $item = InvoiceItem::query()->lockForUpdate()->findOrFail($item->id);
            $this->adjustmentAccess->authorize($invoice, $request->user(), $request->boolean('bills_client') || (bool) data_get($item->meta, 'bills_client'));

            if ((int) $item->invoice_id !== (int) $invoice->id) {
                DB::rollBack();

                return response()->json(['message' => 'Item does not belong to this invoice'], 422);
            }

            $meta = is_array($item->meta) ? $item->meta : [];
            if ($item->type !== InvoiceItem::TYPE_EXPENSE || ($meta['source'] ?? null) !== 'admin_misc') {
                DB::rollBack();

                return response()->json(['message' => 'Item is not an admin misc item'], 422);
            }

            $quantity = $data['quantity'] ?? 1;
            $newBillsClient = array_key_exists('bills_client', $data)
                ? (bool) $data['bills_client']
                : (bool) ($meta['bills_client'] ?? false);
            $newChargeType = $data['charge_type'] ?? ($meta['charge_type'] ?? 'misc');
            $newTotal = round($quantity * (float) $data['amount'], 2);

            $oldBillable = (bool) ($meta['bills_client'] ?? false)
                ? (float) $item->total_amount
                : 0.0;
            $newBillable = $newBillsClient ? $newTotal : 0.0;
            $oldTargetShoot = $item->shoot_id
                ? Shoot::query()->lockForUpdate()->find($item->shoot_id)
                : $this->invoiceAdjustments->resolveTargetShoot($invoice, null, false);
            $requestedShootId = array_key_exists('shoot_id', $data)
                ? $data['shoot_id']
                : ($item->shoot_id ?? $oldTargetShoot?->id);
            $newTargetShoot = $this->invoiceAdjustments->resolveTargetShoot(
                $invoice,
                $requestedShootId,
                $newBillsClient
            );

            $meta['source'] = 'admin_misc';
            $meta['bills_client'] = $newBillsClient;
            $meta['charge_type'] = $newChargeType;

            $item->update([
                'shoot_id' => $newTargetShoot?->id,
                'description' => $data['description'],
                'quantity' => $quantity,
                'unit_amount' => $data['amount'],
                'total_amount' => $newTotal,
                'meta' => $meta,
            ]);

            $invoiceDelta = $newBillable - $oldBillable;
            if (abs($invoiceDelta) >= 0.005) {
                $this->invoiceAdjustments->applyInvoiceTotalDelta($invoice, $invoiceDelta);
            }
            $invoice->update([
                'modified_by' => $request->user()?->id,
                'modified_at' => now(),
            ]);

            $updatedShoots = collect();
            if ($oldTargetShoot && $newTargetShoot && (int) $oldTargetShoot->id === (int) $newTargetShoot->id) {
                $updated = $this->invoiceAdjustments->applyShootPayableDelta(
                    $newTargetShoot,
                    $newBillable - $oldBillable
                );
                if ($updated) {
                    $updatedShoots->push($updated);
                }
            } else {
                if ($oldTargetShoot && abs($oldBillable) >= 0.005) {
                    $updated = $this->invoiceAdjustments->applyShootPayableDelta($oldTargetShoot, -$oldBillable);
                    if ($updated) {
                        $updatedShoots->push($updated);
                    }
                }
                if ($newTargetShoot && abs($newBillable) >= 0.005) {
                    $updated = $this->invoiceAdjustments->applyShootPayableDelta($newTargetShoot, $newBillable);
                    if ($updated) {
                        $updatedShoots->push($updated);
                    }
                }
            }

            DB::commit();

            $affectedShoots = $this->invoiceAdjustments->relatedShoots($invoice)
                ->merge($updatedShoots)
                ->when($oldTargetShoot, fn ($shoots) => $shoots->push($oldTargetShoot))
                ->when($newTargetShoot, fn ($shoots) => $shoots->push($newTargetShoot))
                ->unique(fn (Shoot $shoot) => (int) $shoot->id)
                ->values();
            $this->invoiceAdjustments->invalidateShootCaches($affectedShoots);

            return response()->json([
                'message' => 'Misc item updated successfully',
                'item' => $item->fresh(),
                'invoice' => $this->buildInvoiceResponse($invoice),
                'affected_shoot_ids' => $affectedShoots->pluck('id')->values()->all(),
            ]);
        } catch (ValidationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();

            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'message' => 'Failed to update misc item',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e),
            ], 500);
        }
    }

    public function removeMiscItem(Request $request, Invoice $invoice, InvoiceItem $item)
    {
        $this->adjustmentAccess->authorize($invoice, $request->user(), (bool) data_get($item->meta, 'bills_client'));
        try {
            DB::beginTransaction();

            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $item = InvoiceItem::query()->lockForUpdate()->findOrFail($item->id);
            $this->adjustmentAccess->authorize($invoice, $request->user(), (bool) data_get($item->meta, 'bills_client'));

            if ((int) $item->invoice_id !== (int) $invoice->id) {
                DB::rollBack();

                return response()->json(['message' => 'Item does not belong to this invoice'], 422);
            }

            $meta = is_array($item->meta) ? $item->meta : [];
            if ($item->type !== InvoiceItem::TYPE_EXPENSE || ($meta['source'] ?? null) !== 'admin_misc') {
                DB::rollBack();

                return response()->json(['message' => 'Item is not an admin misc item'], 422);
            }

            $billableContribution = (bool) ($meta['bills_client'] ?? false)
                ? (float) $item->total_amount
                : 0.0;
            $targetShoot = $item->shoot_id
                ? Shoot::query()->lockForUpdate()->find($item->shoot_id)
                : $this->invoiceAdjustments->resolveTargetShoot($invoice, null, false);

            $item->delete();
            if (abs($billableContribution) >= 0.005) {
                $this->invoiceAdjustments->applyInvoiceTotalDelta($invoice, -$billableContribution);
            }
            $invoice->update([
                'modified_by' => $request->user()?->id,
                'modified_at' => now(),
            ]);

            $updatedShoot = abs($billableContribution) >= 0.005
                ? $this->invoiceAdjustments->applyShootPayableDelta($targetShoot, -$billableContribution)
                : $targetShoot;

            DB::commit();

            $affectedShoots = $this->invoiceAdjustments->relatedShoots($invoice)
                ->when($updatedShoot, fn ($shoots) => $shoots->push($updatedShoot))
                ->unique(fn (Shoot $shoot) => (int) $shoot->id)
                ->values();
            $this->invoiceAdjustments->invalidateShootCaches($affectedShoots);

            return response()->json([
                'message' => 'Misc item removed successfully',
                'invoice' => $this->buildInvoiceResponse($invoice),
                'affected_shoot_ids' => $affectedShoots->pluck('id')->values()->all(),
            ]);
        } catch (ValidationException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();

            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            \App\Services\ApiErrorResponder::log($e, 'error');

            return response()->json([
                'message' => 'Failed to remove misc item',
                'error' => \App\Services\ApiErrorResponder::publicMessage($e),
            ], 500);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeGeneratedInvoice(Invoice $invoice): array
    {
        $payload = $invoice->toArray();

        foreach (['charges_total', 'payments_total', 'balance_due'] as $field) {
            if (array_key_exists($field, $payload) && $payload[$field] !== null) {
                $payload[$field] = number_format((float) $payload[$field], 2, '.', '');
            }
        }

        return $payload;
    }
}
