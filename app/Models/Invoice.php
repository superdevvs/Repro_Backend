<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Invoice extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENT = 'sent';

    public const STATUS_PAID = 'paid';

    public const ROLE_CLIENT = 'client';

    public const ROLE_PHOTOGRAPHER = 'photographer';

    public const ROLE_SALES_REP = 'salesRep';

    public const DOCUMENT_TYPE_INVOICE = 'invoice';

    public const DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT = 'complimentary_receipt';

    // Approval status constants
    public const APPROVAL_STATUS_PENDING = 'pending';

    public const APPROVAL_STATUS_APPROVED = 'accounts_approved';

    public const APPROVAL_STATUS_LEGACY_APPROVED = 'approved';

    public const APPROVAL_STATUS_REJECTED = 'rejected';

    public const APPROVAL_STATUS_PENDING_APPROVAL = 'pending_approval';

    protected $fillable = [
        'user_id',
        'role',
        'document_type',
        'payment_required',
        'period_start',
        'period_end',
        'photographer_id',
        'sales_rep_id',
        'billing_period_start',
        'billing_period_end',
        'total_amount',
        'amount_paid',
        'is_sent',
        'is_paid',
        'shoot_id',
        'client_id',
        'invoice_number',
        'issue_date',
        'due_date',
        'subtotal',
        'tax',
        'total',
        'status',
        'notes',
        'paid_at',
        'payment_method',
        'payment_details',
        'approval_status',
        'rejection_reason',
        'rejected_by',
        'rejected_at',
        'approved_by',
        'approved_at',
        'modified_by',
        'modified_at',
        'modification_notes',
        'approval_snapshot',
        'unresolved_warnings',
        'warning_override_reason',
        'warning_override_by',
        'warning_override_at',
        'payout_revision',
        'payout_edited',
        'payout_submission',
        'payout_submission_snapshot',
        'payout_edit_baseline',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'billing_period_start' => 'date',
        'billing_period_end' => 'date',
        'issue_date' => 'date',
        'due_date' => 'date',
        'total_amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'is_sent' => 'boolean',
        'is_paid' => 'boolean',
        'payment_required' => 'boolean',
        'paid_at' => 'datetime',
        'payment_details' => 'array',
        'approval_snapshot' => 'array',
        'unresolved_warnings' => 'array',
        'rejected_at' => 'datetime',
        'approved_at' => 'datetime',
        'modified_at' => 'datetime',
        'warning_override_at' => 'datetime',
        'payout_revision' => 'integer',
        'payout_edited' => 'boolean',
        'payout_submission_snapshot' => 'array',
        'payout_edit_baseline' => 'array',
    ];

    protected $attributes = [
        'approval_status' => 'pending',
        'status' => 'draft',
        'document_type' => self::DOCUMENT_TYPE_INVOICE,
        'payment_required' => true,
    ];

    /**
     * Server-computed payee edit contract, surfaced on every invoice payload so
     * the client never has to re-derive editability from status strings.
     */
    protected $appends = [
        'can_edit',
        'edit_locked_reason',
        'overpayment_amount',
        'overpaymentAmount',
        'pricing_breakdown',
        'payout_review',
    ];

    public function getPricingBreakdownAttribute(): array
    {
        return app(\App\Services\Invoices\InvoicePricingBreakdown::class)->forInvoice($this);
    }

    public function photographer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'photographer_id');
    }

    public function salesRep(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_rep_id');
    }

    public function shoots(): BelongsToMany
    {
        return $this->belongsToMany(Shoot::class, 'invoice_shoot')->withTimestamps();
    }

    public function markAsPaid(?string $paidAt = null, ?float $amountPaid = null): void
    {
        $this->forceFill([
            'is_paid' => true,
            'paid_at' => $paidAt ? Carbon::parse($paidAt) : now(),
            'amount_paid' => $amountPaid ?? $this->total_amount,
        ])->save();
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function scopeForRole($query, string $role)
    {
        return $query->where('role', $role);
    }

    public function scopeWithStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function refreshTotals(): void
    {
        $items = $this->items()->get();

        if (! $this->requiresPayment()) {
            $schema = $this->getConnection()->getSchemaBuilder();
            $updates = [
                'subtotal' => 0,
                'tax' => 0,
                'total' => 0,
                'total_amount' => 0,
                'amount_paid' => 0,
                'is_paid' => false,
                'paid_at' => null,
            ];

            if ($this->status === self::STATUS_PAID) {
                $updates['status'] = self::STATUS_SENT;
            }
            if ($schema->hasColumn($this->getTable(), 'charges_total')) {
                $updates['charges_total'] = 0;
            }
            if ($schema->hasColumn($this->getTable(), 'payments_total')) {
                $updates['payments_total'] = 0;
            }
            if ($schema->hasColumn($this->getTable(), 'balance_due')) {
                $updates['balance_due'] = 0;
            }

            $this->forceFill($updates)->save();

            return;
        }

        $charges = $items->where('type', InvoiceItem::TYPE_CHARGE)->sum('total_amount');
        // Admin adjustments (meta.source === 'admin_misc') only affect the client payable
        // when explicitly flagged billable (meta.bills_client === true). Display-only
        // adjustments still appear as line items on the invoice/PDF but must not change
        // what the client owes. All other expense items (e.g. photographer/sales-rep
        // invoice expenses) keep their existing behavior and are always counted.
        $expenses = $items
            ->where('type', InvoiceItem::TYPE_EXPENSE)
            ->reject(function ($item) {
                $meta = is_array($item->meta) ? $item->meta : [];
                $isAdminMisc = ($meta['source'] ?? null) === 'admin_misc';
                $billsClient = (bool) ($meta['bills_client'] ?? false);

                return $isAdminMisc && ! $billsClient;
            })
            ->sum('total_amount');
        $itemPayments = (float) $items->where('type', InvoiceItem::TYPE_PAYMENT)->sum('total_amount');
        $hasPaymentRecords = $this->role === self::ROLE_CLIENT && $this->hasRelatedPaymentRecords();
        if ($hasPaymentRecords) {
            $payments = $this->totalPaid();
        } elseif ($this->role === self::ROLE_CLIENT && $itemPayments <= 0) {
            $payments = max(
                (float) ($this->getAttribute('amount_paid') ?? 0),
                (float) ($this->getAttribute('payments_total') ?? 0)
            );
        } else {
            $payments = $itemPayments;
        }

        $totalCharges = $charges + $expenses;
        $tax = (float) ($this->tax ?? 0);
        $invoiceTotal = round($totalCharges + $tax, 2);
        $payments = round((float) $payments, 2);
        $balance = round(max($invoiceTotal - $payments, 0), 2);

        // Update fields if they exist in the schema
        if ($this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), 'charges_total')) {
            $this->charges_total = $totalCharges;
        }
        if ($this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), 'payments_total')) {
            $this->payments_total = $payments;
        }
        if ($this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), 'balance_due')) {
            $this->balance_due = $balance;
        }

        // Update total_amount if it exists
        if ($this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), 'total_amount')) {
            $this->total_amount = $invoiceTotal;
        }
        if ($this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), 'subtotal')) {
            $this->subtotal = $totalCharges;
        }
        if ($this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), 'total')) {
            $this->total = $invoiceTotal;
        }
        if ($this->role === self::ROLE_CLIENT
            && $this->getConnection()->getSchemaBuilder()->hasColumn($this->getTable(), 'amount_paid')) {
            $this->amount_paid = $payments;
        }

        $this->save();
    }

    public function markSent(?Carbon $sentAt = null): void
    {
        $this->status = self::STATUS_SENT;
        $this->sent_at = $sentAt ?? now();
        $this->save();
    }

    public function markPaid(?Carbon $paidAt = null): void
    {
        $this->status = self::STATUS_PAID;
        $this->paid_at = $paidAt ?? now();
        $this->balance_due = 0;
        $this->save();
    }

    public function getIsPaidAttribute(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function shoot()
    {
        return $this->belongsTo(Shoot::class);
    }

    /** Invoice messages and summaries must honor holds, cancellations, and imported booking quiet mode. */
    public function suppressesExternalNotifications(): bool
    {
        if ($this->hasNonBillableClientShoot()) {
            return true;
        }
        if (data_get($this->payment_details, 'legacy_migration.notifications_suppressed') === true) {
            return true;
        }
        if ($this->shoot_id && $this->shoot()->withoutGlobalScope('private_import_drafts')->first()?->suppressesExternalNotifications()) {
            return true;
        }
        if (! $this->exists) {
            return false;
        }

        return $this->shoots()->withoutGlobalScope('private_import_drafts')->get()->contains(fn (Shoot $shoot) => $shoot->suppressesExternalNotifications())
            || $this->items()->with(['shoot' => fn ($query) => $query->withoutGlobalScope('private_import_drafts')])->get()
                ->contains(fn (InvoiceItem $item) => $item->shoot?->suppressesExternalNotifications());
    }

    private function hasNonBillableClientShoot(): bool
    {
        if ($this->isPayoutInvoice()) {
            return false;
        }

        $blocked = fn ($query) => $query->withoutGlobalScope('private_import_drafts')
            ->where(fn ($query) => $query->whereIn('status', ['on_hold', 'hold_on', 'cancelled', 'canceled'])
                ->orWhereIn('workflow_status', ['on_hold', 'hold_on', 'cancelled', 'canceled']));

        return ($this->shoot_id && $blocked($this->shoot())->exists())
            || ($this->exists && ($blocked($this->shoots())->exists()
                || $this->items()->whereHas('shoot', $blocked)->exists()));
    }

    /**
     * Clear invoice-level legacy-import notification mute.
     *
     * @return bool true when the mute flag was present and cleared
     */
    public function releaseExternalNotifications(string $reason = 'manual'): bool
    {
        if (data_get($this->payment_details, 'legacy_migration.notifications_suppressed') !== true) {
            return false;
        }

        $details = $this->payment_details ?? [];
        data_set($details, 'legacy_migration.notifications_suppressed', false);
        data_set($details, 'legacy_migration.notifications_released_at', now()->toIso8601String());
        data_set($details, 'legacy_migration.notifications_released_reason', $reason);

        $this->forceFill(['payment_details' => $details])->save();

        return true;
    }

    /**
     * Release invoice + related shoot legacy mutes for a post-import notification path.
     */
    public function releaseLegacyImportMuteForPostImportOperation(string $reason): bool
    {
        $invoiceMuted = data_get($this->payment_details, 'legacy_migration.notifications_suppressed') === true;
        $released = $this->releaseExternalNotifications($reason);

        $shoots = collect();
        if ($this->shoot_id) {
            $direct = Shoot::withoutGlobalScope('private_import_drafts')->find($this->shoot_id);
            if ($direct) {
                $shoots->push($direct);
            }
        }
        if ($this->exists) {
            $shoots = $shoots->merge($this->shoots()->withoutGlobalScope('private_import_drafts')->get());
            $shoots = $shoots->merge(
                $this->items()
                    ->with(['shoot' => fn ($query) => $query->withoutGlobalScope('private_import_drafts')])
                    ->get()
                    ->map(fn (InvoiceItem $item) => $item->shoot)
                    ->filter()
            );
        }

        $mutedShoots = $shoots->unique('id')->filter(
            fn (Shoot $shoot) => $shoot->isLegacyImportNotificationMuted()
        );

        if (! $invoiceMuted && $mutedShoots->isEmpty()) {
            return false;
        }

        foreach ($mutedShoots as $shoot) {
            if ($shoot->releaseLegacyImportMuteForPostImportOperation($reason)) {
                $released = true;
            }
        }

        return $released;
    }

    public function client()
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function rejectedBy()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function modifiedBy()
    {
        return $this->belongsTo(User::class, 'modified_by');
    }

    public function warningOverrideBy()
    {
        return $this->belongsTo(User::class, 'warning_override_by');
    }

    public function auditEvents()
    {
        return $this->hasMany(InvoiceAuditEvent::class)->latest('id');
    }

    /**
     * Check if invoice can be modified by photographer.
     *
     * Approval status is the source of truth for the photographer payout lifecycle:
     * a pending or rejected weekly invoice may still be edited by the photographer
     * even if the underlying record happens to be marked sent (e.g. legacy weekly
     * invoices). We only block once the invoice has actually been paid out, or once
     * accounts has approved/locked it via approval_status.
     */
    public function canBeModifiedByPhotographer(): bool
    {
        return $this->canBeModifiedByPayee();
    }

    /**
     * Check if a payee-facing weekly invoice can still be edited.
     *
     * Weekly payout invoices may be marked as sent by legacy/accounting flows
     * while they are still awaiting the photographer or sales rep decision. The
     * approval lifecycle is the lock source: payees can edit pending/rejected
     * invoices until payout/accounting approval has closed the invoice.
     */
    public function canBeModifiedByPayee(): bool
    {
        if (! $this->isPayoutInvoice()) {
            return false;
        }

        $isPaidFlag = filter_var($this->attributes['is_paid'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $paidAt = $this->attributes['paid_at'] ?? null;

        return in_array($this->approval_status, [
            self::APPROVAL_STATUS_PENDING,
            self::APPROVAL_STATUS_REJECTED,
        ], true)
            && $this->status !== self::STATUS_PAID
            && (float) $this->amount_paid === 0.0
            && ! $isPaidFlag
            && empty($paidAt);
    }

    /**
     * Human-readable reason the payee can no longer edit this invoice, or null
     * when editing is still allowed. Used to surface a specific message instead
     * of a generic "cannot be modified" string (name the failing condition).
     */
    public function editLockedReason(): ?string
    {
        if ($this->canBeModifiedByPayee()) {
            return null;
        }

        $isPaidFlag = filter_var($this->attributes['is_paid'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $paidAt = $this->attributes['paid_at'] ?? null;

        if ($this->status === self::STATUS_PAID || $isPaidFlag || ! empty($paidAt)) {
            return 'This invoice has already been paid and can no longer be edited.';
        }
        if ((float) $this->amount_paid > 0) {
            return 'This invoice is partially paid and can no longer be edited.';
        }

        if ($this->isAccountsApproved()) {
            return 'This invoice has been approved by accounts and can no longer be edited.';
        }

        if ($this->requiresApproval()) {
            return 'This invoice is awaiting accounts approval. Ask accounts to return it for changes before editing.';
        }

        return 'This invoice can no longer be edited in its current state.';
    }

    public function getCanEditAttribute(): bool
    {
        return $this->canBeModifiedByPayee();
    }

    public function getEditLockedReasonAttribute(): ?string
    {
        return $this->editLockedReason();
    }

    /**
     * Check if invoice requires admin approval
     */
    public function requiresApproval(): bool
    {
        return $this->approval_status === self::APPROVAL_STATUS_PENDING_APPROVAL;
    }

    public function isAccountsApproved(): bool
    {
        return in_array($this->approval_status, [
            self::APPROVAL_STATUS_APPROVED,
            self::APPROVAL_STATUS_LEGACY_APPROVED,
        ], true);
    }

    public function hasBlockingWarnings(): bool
    {
        return ! empty($this->unresolved_warnings);
    }

    public function recordAuditEvent(string $event, ?User $actor = null, ?string $summary = null, array $metadata = []): InvoiceAuditEvent
    {
        if ($this->isPayoutInvoice() && in_array($event, ['payee_edit', 'admin_edit'], true)) {
            $this->forceFill([
                'payout_edited' => true,
                'payout_revision' => (int) $this->payout_revision + 1,
            ])->save();
        }

        return $this->auditEvents()->create([
            'actor_id' => $actor?->id,
            'event' => $event,
            'summary' => $summary,
            'metadata' => $metadata ?: null,
        ]);
    }

    public function preservesPayoutReview(): bool
    {
        return $this->isPayoutInvoice() && (
            $this->is_paid || $this->paid_at || (float) $this->amount_paid > 0
            || $this->status === self::STATUS_PAID
            || $this->approval_status !== self::APPROVAL_STATUS_PENDING
            || $this->modified_by !== null
            || $this->payout_edited
            || $this->auditEvents()->whereIn('event', ['payee_edit', 'admin_edit'])->exists()
        );
    }

    public function getPayoutReviewAttribute(): ?array
    {
        if (! $this->isPayoutInvoice()) {
            return null;
        }
        $events = $this->relationLoaded('auditEvents') ? $this->auditEvents : ($this->exists ? $this->auditEvents()->get() : collect());
        $edits = $events->whereIn('event', ['payee_edit', 'admin_edit']);
        $recalculation = $events->where('event', 'recalculated')->first(fn ($event) => $edits->contains(fn ($edit) => $edit->id < $event->id)
            && (float) data_get($event->metadata, 'before.total_amount') !== (float) data_get($event->metadata, 'after.total_amount'));
        $reconciled = $recalculation && $edits->contains(fn ($event) => $event->id > $recalculation->id && $event->event === 'admin_edit'
            && data_get($event->metadata, 'reconciled_historical_edits') === true);
        $recovery = $recalculation && ! $reconciled
            ? [
                'message' => 'Historical regeneration changed this invoice after a manual edit. Reconcile the earlier changes before approving.',
                'before_total' => data_get($recalculation->metadata, 'before.total_amount'),
                'after_total' => data_get($recalculation->metadata, 'after.total_amount'),
                'recalculation_id' => $recalculation->id,
            ] : null;
        $changed = (bool) $this->payout_edited || $edits->isNotEmpty();
        $kind = $this->payout_submission
            ?? ($events->contains('event', 'submitted_with_changes') || $changed ? 'changes' : 'unchanged');
        $label = match ($this->approval_status) {
            self::APPROVAL_STATUS_PENDING => 'Awaiting photographer',
            self::APPROVAL_STATUS_REJECTED => 'Returned',
            self::APPROVAL_STATUS_PENDING_APPROVAL => $edits->first()?->event === 'admin_edit' ? 'Accounts corrected' : ($kind === 'changes' ? 'Changes submitted' : 'Confirmed unchanged'),
            default => 'Accounts approved',
        };
        if ($this->role === self::ROLE_SALES_REP && $this->approval_status === self::APPROVAL_STATUS_PENDING) {
            $label = 'Awaiting sales rep';
        }

        return [
            'revision' => (int) $this->payout_revision,
            'recovery_required' => $recovery,
            'has_changes' => $changed,
            'submission_kind' => $this->approval_status === self::APPROVAL_STATUS_PENDING ? null : $kind,
            'label' => $label,
            'last_return_reason' => $this->rejection_reason ?? $events->where('event', 'returned')->first()?->metadata['reason'] ?? null,
            'changes' => $edits->map(fn ($event) => [
                'summary' => $event->summary, 'metadata' => $event->metadata,
                'actor_id' => $event->actor_id, 'created_at' => $event->created_at?->toISOString(),
            ])->values()->all(),
            'before_total' => $this->payout_edit_baseline['total_amount'] ?? null,
            'submitted_total' => $this->payout_submission_snapshot['total_amount'] ?? null,
            'reconciliation' => $this->payoutReconciliationRequested && $this->role === self::ROLE_PHOTOGRAPHER && $this->billing_period_start && $this->billing_period_end
                ? ($this->payoutReconciliationCache ??= app(\App\Services\Invoices\PhotographerPayoutReconciliation::class)->review($this)) : null,
        ];
    }

    protected bool $payoutReconciliationRequested = false;
    protected ?array $payoutReconciliationCache = null;

    public function withPayoutReconciliation(): self
    {
        $this->payoutReconciliationRequested = true;
        return $this;
    }

    public function buildApprovalSnapshot(): array
    {
        $this->loadMissing(['items', 'shoots']);

        $items = $this->items->map(fn (InvoiceItem $item) => [
            'id' => $item->id,
            'shoot_id' => $item->shoot_id,
            'type' => $item->type,
            'description' => $item->description,
            'quantity' => (int) $item->quantity,
            'unit_amount' => round((float) $item->unit_amount, 2),
            'total_amount' => round((float) $item->total_amount, 2),
            'meta' => $item->meta,
        ])->values()->all();

        $commissionableGross = collect($items)->sum(fn (array $item) => (float) data_get($item, 'meta.commissionable_gross', 0));
        $discountedBasis = [];
        if ($this->role === self::ROLE_SALES_REP
            && collect($items)->contains(fn (array $item) => isset($item['meta']['commissionable_net']))) {
            // A bounded correction may leave non-discounted legacy items untouched.
            $discountedBasis = [
                'commission_discount_amount' => round(collect($items)->sum(fn ($item) => (float) ($item['meta']['commission_discount_amount'] ?? 0)), 2),
                'commissionable_net' => round(collect($items)->sum(fn ($item) => (float) ($item['meta']['commissionable_net'] ?? $item['meta']['commissionable_gross'] ?? 0)), 2),
            ];
        }
        $excludedFees = collect($items)->sum(fn (array $item) => (float) data_get($item, 'meta.excluded_fees_total', 0));
        $compensationTotal = collect($items)->sum(fn (array $item) => (float) data_get($item, 'meta.compensation_amount', 0));
        $commissionRate = collect($items)
            ->map(fn (array $item) => data_get($item, 'meta.commission_rate'))
            ->filter(fn ($value) => $value !== null)
            ->first();

        return [
            'invoice_id' => $this->id,
            'role' => $this->role,
            'billing_period_start' => optional($this->billing_period_start)->toDateString(),
            'billing_period_end' => optional($this->billing_period_end)->toDateString(),
            'total_amount' => round((float) $this->total_amount, 2),
            'amount_paid' => round((float) $this->amount_paid, 2),
            'overpayment_amount' => $this->overpaymentAmount(),
            'commissionable_gross' => round($commissionableGross, 2),
            ...$discountedBasis,
            'excluded_fees_total' => round($excludedFees, 2),
            'compensation_total' => round($compensationTotal, 2),
            'commission_rate' => $commissionRate !== null ? (float) $commissionRate : null,
            'shoot_ids' => $this->shoots->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'items' => $items,
            'warnings' => $this->unresolved_warnings ?? [],
            'snapshot_at' => now()->toISOString(),
        ];
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function latestCompletedPayment(): ?Payment
    {
        return $this->relatedCompletedPayments()
            ->sortByDesc(fn (Payment $payment) => optional($payment->processed_at)->timestamp ?? 0)
            ->first();
    }

    public function resolvePaymentMetadata(): array
    {
        $method = $this->payment_method;
        $details = is_array($this->payment_details) ? $this->payment_details : [];
        $paidAt = $this->paid_at;
        $completedPayments = $this->relatedCompletedPayments();
        $latestPayment = $completedPayments
            ->sortByDesc(fn (Payment $payment) => optional($payment->processed_at)->timestamp ?? 0)
            ->first();
        $paymentBreakdown = $this->buildPaymentBreakdown($completedPayments);

        if ($paymentBreakdown !== []) {
            $details['payment_breakdown'] = $paymentBreakdown;
        }

        $resolvedMethod = $method ?: $latestPayment?->payment_method;
        if (count($paymentBreakdown) > 1) {
            $resolvedMethod = 'mixed';
        } elseif (count($paymentBreakdown) === 1) {
            $resolvedMethod = $paymentBreakdown[0]['method'] ?? $resolvedMethod;
        }

        return [
            'payment_method' => $resolvedMethod,
            'payment_details' => $details !== [] ? $details : ($latestPayment?->payment_details ?? null),
            // paid_at means the invoice became fully paid, not merely that it
            // has received a partial payment. Reopened/refunded invoices must
            // serialize the cleared lifecycle value instead of repopulating it
            // from the latest payment record.
            'paid_at' => $this->status === self::STATUS_PAID
                ? ($paidAt ?: $latestPayment?->processed_at)
                : null,
        ];
    }

    public function applyResolvedPaymentMetadata(): static
    {
        $resolved = $this->resolvePaymentMetadata();

        if (! empty($resolved['payment_method'])) {
            $this->setAttribute('payment_method', $resolved['payment_method']);
        }

        if (array_key_exists('payment_details', $resolved) && $resolved['payment_details'] !== null) {
            $this->setAttribute('payment_details', $resolved['payment_details']);
        }

        if (! empty($resolved['paid_at'])) {
            $this->setAttribute('paid_at', $resolved['paid_at']);
        }

        return $this;
    }

    public function totalPaid(): float
    {
        if (! $this->requiresPayment()) {
            return 0.0;
        }

        if ($this->isPayoutInvoice()) {
            return round((float) ($this->getAttribute('amount_paid') ?? 0), 2);
        }

        $payments = $this->relatedPaymentRecords();
        if ($payments->isNotEmpty()) {
            return round((float) $payments->sum(function (Payment $payment) {
                if ($payment->status === Payment::STATUS_REFUNDED) {
                    return 0.0;
                }

                return $payment->netAmount();
            }), 2);
        }

        if ($this->getAttribute('total_paid_amount') !== null) {
            return (float) $this->getAttribute('total_paid_amount');
        }

        return 0.0;
    }

    public function hasRelatedPaymentRecords(): bool
    {
        if ($this->isPayoutInvoice() || ! $this->requiresPayment()) {
            return false;
        }

        return $this->relatedPaymentRecords()->isNotEmpty();
    }

    public function latestEffectivePaymentAt(): ?Carbon
    {
        $payment = $this->relatedPaymentRecords()
            ->filter(fn (Payment $payment) => $payment->status === Payment::STATUS_COMPLETED && $payment->netAmount() > 0)
            ->sortByDesc(fn (Payment $payment) => optional($payment->processed_at)->timestamp ?? 0)
            ->first();

        if (! $payment?->processed_at) {
            return null;
        }

        return $payment->processed_at instanceof Carbon
            ? $payment->processed_at
            : Carbon::parse($payment->processed_at);
    }

    public function balanceDue(): float
    {
        $total = $this->total ?? $this->total_amount ?? $this->charges_total ?? 0;
        $hasPaymentRecords = $this->hasRelatedPaymentRecords();
        $paid = $hasPaymentRecords
            ? $this->totalPaid()
            : max(
                (float) ($this->getAttribute('amount_paid') ?? 0),
                (float) ($this->getAttribute('payments_total') ?? 0)
            );

        return max((float) $total - (float) $paid, 0);
    }

    public function overpaymentAmount(): float
    {
        $total = (float) ($this->total ?? $this->total_amount ?? $this->charges_total ?? 0);
        $paid = $this->hasRelatedPaymentRecords()
            ? $this->totalPaid()
            : max(
                (float) ($this->getAttribute('amount_paid') ?? 0),
                (float) ($this->getAttribute('payments_total') ?? 0)
            );

        return round(max($paid - $total, 0), 2);
    }

    public function getOverpaymentAmountAttribute(): float
    {
        return $this->overpaymentAmount();
    }

    public function paymentLink(): string
    {
        if (! $this->exists || ! $this->getKey()) {
            return '';
        }

        $baseUrl = rtrim((string) config('app.url', ''), '/');
        $path = '/pay/invoice/'.$this->getKey();

        return $baseUrl !== '' ? $baseUrl.$path : $path;
    }

    public function isPastDue(): bool
    {
        $dueDate = $this->due_date instanceof Carbon ? $this->due_date : ($this->due_date ? Carbon::parse($this->due_date) : null);

        return $dueDate !== null
            && $dueDate->isPast()
            && $this->balanceDue() > 0;
    }

    /**
     * Payment rows related through the invoice itself or any of the three shoot
     * association shapes used by legacy and period invoices.
     *
     * @return Collection<int, Payment>
     */
    private ?Collection $performancePaymentRecords = null;

    /** Batch the same invoice/shoot/item associations used by relatedPaymentRecords, for read-only lists. */
    public static function primePaymentRecords(Collection $invoices): void
    {
        if ($invoices->isEmpty()) {
            return;
        }
        $ids = $invoices->modelKeys();
        $associations = \Illuminate\Support\Facades\DB::table('invoice_shoot')->whereIn('invoice_id', $ids)->get(['invoice_id', 'shoot_id'])
            ->concat(\Illuminate\Support\Facades\DB::table('invoice_items')->whereIn('invoice_id', $ids)->whereNotNull('shoot_id')->get(['invoice_id', 'shoot_id']))
            ->groupBy('invoice_id');
        $shootIds = $invoices->pluck('shoot_id')->merge($associations->flatten(1)->pluck('shoot_id'))->filter()->unique()->values();
        $payments = Payment::with('refunds')->whereIn('status', [Payment::STATUS_COMPLETED, Payment::STATUS_REFUNDED])
            ->where(fn ($q) => $q->whereIn('invoice_id', $ids)->orWhereIn('shoot_id', $shootIds))->get();
        $byInvoice = $payments->groupBy('invoice_id');
        $byShoot = $payments->groupBy('shoot_id');
        foreach ($invoices as $invoice) {
            $relatedIds = collect([$invoice->shoot_id])->merge(($associations->get($invoice->id) ?? collect())->pluck('shoot_id'))->filter()->unique();
            $related = $byInvoice->get($invoice->id, collect());
            foreach ($relatedIds as $shootId) {
                $related = $related->concat($byShoot->get($shootId, collect()));
            }
            $invoice->performancePaymentRecords = $related->unique(fn (Payment $payment) => $invoice->paymentDeduplicationKey($payment))->values();
        }
    }

    public function relatedPaymentRecords(): Collection
    {
        // Payment rows represent client cash collection. Payout invoices are
        // settled through their own invoice lifecycle and must never inherit a
        // payment merely because they reference the same shoot.
        if ($this->isPayoutInvoice() || ! $this->requiresPayment()) {
            return collect();
        }

        if ($this->performancePaymentRecords !== null) {
            return $this->performancePaymentRecords;
        }

        $shootIds = collect([$this->shoot_id])
            ->merge($this->exists ? $this->shoots()->pluck('shoots.id') : [])
            ->merge($this->exists ? $this->items()->whereNotNull('shoot_id')->pluck('shoot_id') : [])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if (! $this->exists && $shootIds->isEmpty()) {
            return collect();
        }

        return Payment::query()
            ->with('refunds')
            ->whereIn('status', [Payment::STATUS_COMPLETED, Payment::STATUS_REFUNDED])
            ->where(function ($query) use ($shootIds) {
                if ($this->exists) {
                    $query->where('invoice_id', $this->id);
                }
                if ($shootIds->isNotEmpty()) {
                    $method = $this->exists ? 'orWhereIn' : 'whereIn';
                    $query->{$method}('shoot_id', $shootIds->all());
                }
            })
            ->get()
            ->unique(fn (Payment $payment) => $this->paymentDeduplicationKey($payment))
            ->values();
    }

    public function isPayoutInvoice(): bool
    {
        return in_array($this->role, [self::ROLE_PHOTOGRAPHER, self::ROLE_SALES_REP], true);
    }

    protected bool $payoutLineClientNamesPrimed = false;

    /**
     * Serialized payout invoices carry each line's client name next to its
     * address. Lines generated before meta.client_name was stored fall back
     * to the shoot's client.
     */
    public function toArray()
    {
        $this->withPayoutLineClientNames();

        return parent::toArray();
    }

    public function withPayoutLineClientNames(): self
    {
        self::primePayoutLineClientNames([$this]);

        return $this;
    }

    /**
     * Resolve client names for the loaded lines of several payout invoices with
     * two small lookups in total. Only reads; amounts and meta are untouched.
     */
    public static function primePayoutLineClientNames(iterable $invoices): void
    {
        $invoices = collect($invoices)
            ->filter(fn ($invoice) => $invoice instanceof self
                && ! $invoice->payoutLineClientNamesPrimed
                && $invoice->isPayoutInvoice()
                && $invoice->relationLoaded('items'))
            ->values();
        if ($invoices->isEmpty()) {
            return;
        }

        $items = $invoices->flatMap(fn (self $invoice) => $invoice->items);
        $pendingShootIds = $items
            ->filter(fn (InvoiceItem $item) => $item->shoot_id && $item->client_name === null)
            ->pluck('shoot_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $names = collect();
        if ($pendingShootIds->isNotEmpty()) {
            $clientIdsByShoot = collect();
            foreach ($invoices as $invoice) {
                if ($invoice->relationLoaded('shoots')) {
                    foreach ($invoice->shoots as $shoot) {
                        $clientIdsByShoot[(int) $shoot->id] = $shoot->client_id;
                    }
                }
            }
            $missing = $pendingShootIds->reject(fn (int $id) => $clientIdsByShoot->has($id));
            foreach ($missing->chunk(500) as $chunk) {
                foreach (DB::table('shoots')->whereIn('id', $chunk->all())->pluck('client_id', 'id') as $shootId => $clientId) {
                    $clientIdsByShoot[(int) $shootId] = $clientId;
                }
            }

            $clientNames = collect();
            $clientIds = $clientIdsByShoot->only($pendingShootIds->all())->filter()->unique()->values();
            foreach ($clientIds->chunk(500) as $chunk) {
                $clientNames = $clientNames->union(DB::table('users')->whereIn('id', $chunk->all())->pluck('name', 'id'));
            }
            $names = $clientIdsByShoot->map(fn ($clientId) => $clientId ? $clientNames->get($clientId) : null);
        }

        foreach ($invoices as $invoice) {
            foreach ($invoice->items as $item) {
                if ($item->shoot_id && $item->client_name === null) {
                    $item->setDerivedClientName($names->get((int) $item->shoot_id));
                }
                $item->append('client_name');
            }
            $invoice->payoutLineClientNamesPrimed = true;
        }
    }

    public function requiresPayment(): bool
    {
        return (bool) ($this->payment_required ?? true);
    }

    public function canBeMarkedPaid(): bool
    {
        if (! $this->requiresPayment()) {
            return false;
        }

        return ! $this->isPayoutInvoice() || $this->isAccountsApproved();
    }

    private function relatedCompletedPayments(): Collection
    {
        return $this->relatedPaymentRecords()
            ->filter(fn (Payment $payment) => $payment->status === Payment::STATUS_COMPLETED && $payment->netAmount() > 0)
            ->values();
    }

    private function buildPaymentBreakdown(Collection $payments): array
    {
        return $payments
            ->groupBy(fn (Payment $payment) => $this->normalizePaymentMethodKey($payment->payment_method))
            ->map(function (Collection $groupedPayments, string $method) {
                $latestPayment = $groupedPayments
                    ->sortByDesc(fn (Payment $payment) => optional($payment->processed_at)->timestamp ?? 0)
                    ->first();

                return [
                    'method' => $method,
                    'amount' => round((float) $groupedPayments->sum(fn (Payment $payment) => $payment->netAmount()), 2),
                    'details' => is_array($latestPayment?->payment_details) ? $latestPayment->payment_details : null,
                    'paid_at' => $latestPayment?->processed_at instanceof Carbon
                        ? $latestPayment->processed_at->toIso8601String()
                        : null,
                ];
            })
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    private function normalizePaymentMethodKey(?string $method): string
    {
        $normalized = Str::of((string) $method)
            ->trim()
            ->lower()
            ->replace('-', '_')
            ->replace(' ', '_')
            ->value();

        return match ($normalized) {
            'manual' => 'other',
            'bank_transfer' => 'ach',
            'cheque' => 'check',
            '', null => 'other',
            default => $normalized,
        };
    }

    private function paymentDeduplicationKey(Payment $payment): string
    {
        if (! empty($payment->stripe_session_id)) {
            return 'stripe_session:'.$payment->stripe_session_id;
        }

        if (! empty($payment->stripe_payment_id)) {
            return 'stripe_payment:'.$payment->stripe_payment_id;
        }

        if (! empty($payment->square_payment_id)) {
            return 'square_payment:'.$payment->square_payment_id;
        }

        return 'payment:'.(string) ($payment->id ?? spl_object_id($payment));
    }
}
