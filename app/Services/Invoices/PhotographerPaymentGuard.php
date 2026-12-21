<?php

namespace App\Services\Invoices;

use App\Models\Invoice;

final class PhotographerPaymentGuard
{
    /** A batch can only settle an unchanged, positive, fully unpaid photographer invoice. */
    public static function reason(Invoice $invoice, ?array $expected = null): ?string
    {
        if ($invoice->role !== Invoice::ROLE_PHOTOGRAPHER || ! $invoice->photographer_id || $invoice->sales_rep_id) {
            return 'Photographer invoice unavailable.';
        }
        if (! $invoice->isAccountsApproved() || ! $invoice->requiresPayment()) {
            return 'Accounts approval and a payable invoice are required.';
        }
        if ($invoice->is_paid || $invoice->paid_at || $invoice->status === Invoice::STATUS_PAID) {
            return 'Already paid.';
        }
        if (! in_array($invoice->status, [Invoice::STATUS_SENT, Invoice::STATUS_DRAFT], true)
            || (float) $invoice->amount_paid !== 0.0 || (float) $invoice->payments_total !== 0.0
            || (float) $invoice->total_amount <= 0) {
            return 'Review this invoice individually.';
        }
        // A migrated invoice can have a payment line or audit entry even if
        // the header was never updated. Never overwrite ambiguous history.
        if ($expected && ($invoice->items()->where('type', 'payment')->where('total_amount', '!=', 0)->exists()
            || $invoice->auditEvents()->whereIn('event', ['paid', 'payment_recorded'])->exists())) {
            return 'A prior payment was recorded. Review individually.';
        }

        $cents = (int) round(100 * (float) $invoice->total_amount);
        $snapshotTotal = data_get($invoice->approval_snapshot, 'total_amount');
        if (($invoice->total !== null && (int) round(100 * (float) $invoice->total) !== $cents)
            || ($snapshotTotal !== null && (int) round(100 * (float) $snapshotTotal) !== $cents)
            || ($expected && ((int) $expected['photographer_id'] !== (int) $invoice->photographer_id
                || (int) $expected['revision'] !== (int) $invoice->payout_revision
                || (int) $expected['amount_cents'] !== $cents))) {
            return 'Payee, revision or total changed. Refresh and review again.';
        }

        return null;
    }
}
