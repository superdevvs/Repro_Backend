<?php

namespace App\Services\Messaging;

use App\Models\Invoice;
use App\Models\PaymentReminder;
use App\Models\Shoot;
use App\Models\User;
use App\Services\RolePermissionService;
use App\Services\Shoots\ShootSalesRepResolver;

/** Shared selection and access rules for invoice and overdue reminder actions. */
class InvoicePaymentReminderSupport
{
    public const LOCK_SECONDS = 300;

    public static function lockName(int $shootId): string
    {
        return 'payment-reminder:shoot:'.$shootId;
    }

    public function canSend(User $actor, Shoot $shoot): bool
    {
        $permissions = app(RolePermissionService::class);
        $roles = $permissions->normalizedUserRoles($actor);
        if ($roles->contains('superadmin')) return true;
        if ($permissions->userIsDenied($actor, 'accounting', 'view')) return false;
        if ($roles->intersect(['admin', 'editing_manager'])->isNotEmpty()) {
            return $permissions->userCan($actor, 'accounting', 'view');
        }
        if (! $roles->contains('salesRep')) return false;
        // An explicit shoot assignment takes precedence over account defaults.
        return $shoot->rep_id !== null
            ? (int) $shoot->rep_id === (int) $actor->id
            : (int) app(ShootSalesRepResolver::class)->resolve($shoot)?->id === (int) $actor->id;
    }

    public function shootIds(Invoice $invoice): array
    {
        return collect([$invoice->shoot_id])
            ->merge($invoice->shoots()->orderBy('shoots.id')->pluck('shoots.id'))
            ->merge($invoice->items()->whereNotNull('shoot_id')->orderBy('id')->pluck('shoot_id'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function invoiceForShoot(Shoot $shoot): ?Invoice
    {
        return Invoice::query()
            ->where(fn ($query) => $query->where('role', Invoice::ROLE_CLIENT)->orWhereNull('role'))
            ->where(fn ($query) => $query->where('shoot_id', $shoot->id)
                ->orWhereHas('shoots', fn ($linked) => $linked->where('shoots.id', $shoot->id))
                ->orWhereHas('items', fn ($items) => $items->where('shoot_id', $shoot->id)))
            ->orderByDesc('id')->get()
            ->first(fn (Invoice $invoice) => $this->invoiceUnavailableReason($invoice, $shoot) === null);
    }

    public function canSendInvoice(User $actor, Invoice $invoice, Shoot $shoot): bool
    {
        if (! $this->canSend($actor, $shoot)) return false;
        // A consolidated invoice must not become a route around rep assignment.
        $ids = $this->shootIds($invoice);
        $linked = Shoot::whereIn('id', $ids)->get();
        return $linked->isNotEmpty() && $linked->count() === count($ids)
            && $linked->every(fn (Shoot $item) => (int) $item->client_id === (int) $shoot->client_id
                && $this->canSend($actor, $item));
    }

    public function invoiceUnavailableReason(Invoice $invoice, Shoot $shoot): ?string
    {
        if (! in_array($invoice->role, [null, '', Invoice::ROLE_CLIENT], true)
            || (int) ($invoice->client_id ?: $invoice->user_id) !== (int) $shoot->client_id) {
            return 'Reminders are available only for this client’s invoice.';
        }
        if (! $invoice->requiresPayment() || $invoice->document_type === Invoice::DOCUMENT_TYPE_COMPLIMENTARY_RECEIPT) {
            return 'This invoice does not require payment.';
        }
        if (in_array(strtolower((string) $invoice->status), ['draft', 'cancelled', 'canceled', 'void', 'refunded'], true)) {
            return 'Only an issued, outstanding invoice can be reminded.';
        }
        if ($invoice->status === Invoice::STATUS_PAID || $invoice->balanceDue() <= 0.01) {
            return 'This invoice is fully paid — no reminder sent.';
        }
        return null;
    }

    public function shootUnavailableReason(Shoot $shoot): ?string
    {
        if (! $shoot->client) return 'This shoot has no client to remind.';
        $eligibility = app(ShootPaymentReminderEligibility::class);
        if ($eligibility->balanceDue($shoot) <= 0.01 || $shoot->payment_status === 'paid') {
            return 'This shoot is fully paid — no reminder sent.';
        }
        if (! $eligibility->isEligible($shoot)) return 'Payment reminders are unavailable for this shoot’s current delivery or billing status.';
        if ($eligibility->reminderAnchor($shoot)->addDay()->isFuture()) return 'A reminder is available one day after the delivery notice.';
        if (! trim((string) $shoot->client->email) && ! trim((string) ($shoot->client->phonenumber ?: $shoot->client->phone))) {
            return 'The client has no email address or phone number on file.';
        }
        return null;
    }

    public function lastAcceptedReminder(Shoot $shoot, bool $todayOnly = false): ?PaymentReminder
    {
        return PaymentReminder::where('shoot_id', $shoot->id)->where('status', PaymentReminder::STATUS_SENT)
            ->when($todayOnly, fn ($query) => $query->where(fn ($day) => $day
                ->whereBetween('sent_at', [now()->startOfDay(), now()->endOfDay()])
                ->orWhere(fn ($legacy) => $legacy->whereNull('sent_at')->where('scheduled_date', now()->toDateString()))))
            ->with('message')->orderByDesc('sent_at')->get()
            ->first(fn (PaymentReminder $reminder) => ! $reminder->message_id
                || in_array(strtoupper((string) $reminder->message?->status), ['SENT', 'DELIVERED', 'QUEUED', 'SCHEDULED'], true));
    }

    public function actionForShoot(Shoot $shoot, User $actor): array
    {
        $invoice = $this->invoiceForShoot($shoot);
        $last = $this->lastAcceptedReminder($shoot);
        $today = $this->lastAcceptedReminder($shoot, true);
        $reason = (! $this->canSend($actor, $shoot) || ($invoice && ! $this->canSendInvoice($actor, $invoice, $shoot))) ? 'You cannot send reminders for this client invoice.'
            : (! $invoice ? 'No outstanding issued client invoice is available.' : $this->shootUnavailableReason($shoot));
        if ($reason === null && $today) $reason = 'A reminder has already been sent or queued today.';
        return [
            'invoiceId' => $invoice?->id,
            'canSendReminder' => $reason === null,
            'reminderUnavailableReason' => $reason,
            'lastReminderAt' => $last?->sent_at?->toIso8601String(),
            'reminderStatus' => $last?->message?->status ?? ($last ? 'SENT' : null),
        ];
    }
}
