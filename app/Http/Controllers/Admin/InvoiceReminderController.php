<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PaymentReminder;
use App\Models\Shoot;
use App\Services\Messaging\AutomationService;
use App\Services\Messaging\InvoicePaymentReminderSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Manual reminders share the scheduled reminder sender and its delivery history. */
class InvoiceReminderController extends Controller
{
    public function __construct(private AutomationService $automationService)
    {
    }

    public function send(Request $request, Invoice $invoice, InvoicePaymentReminderSupport $support): JsonResponse
    {
        $input = $request->validate(['shoot_id' => ['sometimes', 'integer', 'min:1']]);
        $shootIds = $support->shootIds($invoice);
        // Existing Accounting callers use the primary/first linked shoot; overdue rows supply an exact target.
        $shootId = $input['shoot_id'] ?? ($shootIds[0] ?? null);
        if (! $shootId || ! in_array((int) $shootId, $shootIds, true)) {
            return response()->json(['message' => 'Select a shoot linked to this invoice before sending a reminder.'], 422);
        }
        $shoot = Shoot::with('client')->findOrFail($shootId);
        abort_unless($request->user() && $support->canSendInvoice($request->user(), $invoice, $shoot), 403);

        $lock = Cache::lock(InvoicePaymentReminderSupport::lockName((int) $shoot->id), InvoicePaymentReminderSupport::LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json(['message' => 'A reminder is already being processed. Please wait.'], 409);
        }
        try {
            $invoice->refresh();
            $shoot->refresh()->load('client');
            if (! in_array((int) $shoot->id, $support->shootIds($invoice), true)) {
                return response()->json(['message' => 'This shoot is no longer linked to the invoice. Refresh and try again.'], 422);
            }
            abort_unless($support->canSendInvoice($request->user(), $invoice, $shoot), 403);
            if ($reason = $support->invoiceUnavailableReason($invoice, $shoot)) {
                return response()->json(['message' => $reason], 422);
            }
            // Recheck payment records without triggering a separate settlement email.
            $summary = $shoot->syncPaymentStatusFromRecords(null, false);
            if ($reason = $support->shootUnavailableReason($shoot)) {
                return response()->json(['message' => $reason], 422);
            }
            // Manual and automated reminders share one accepted reminder per shoot/day.
            if ($existing = $support->lastAcceptedReminder($shoot, true)) {
                return response()->json([
                    'message' => 'A reminder has already been sent or queued today.',
                    'shoot_id' => $shoot->id, 'already_sent' => true,
                    'sent_at' => $existing->sent_at?->toIso8601String(),
                    'status' => $existing->message?->status ?? 'SENT',
                ]);
            }
            try {
                $message = $this->automationService->sendPaymentReminder($shoot);
            } catch (\Throwable $exception) {
                \App\Services\ApiErrorResponder::log($exception, 'error');
                return response()->json(['message' => 'The reminder could not be sent. Please try again.'], 500);
            }
            if (! $message || ! in_array(strtoupper((string) $message->status), ['SENT', 'DELIVERED', 'QUEUED', 'SCHEDULED'], true)) {
                return response()->json(['message' => 'No reminder was sent. Check the client’s notification settings and contact details.'], 422);
            }

            $queued = in_array(strtoupper((string) $message->status), ['QUEUED', 'SCHEDULED'], true);
            $acceptedAt = now();
            PaymentReminder::updateOrCreate(
                ['shoot_id' => $shoot->id, 'scheduled_date' => $acceptedAt->toDateString()],
                ['scheduled_at' => $acceptedAt, 'status' => PaymentReminder::STATUS_SENT,
                    'message_id' => $message->id, 'sent_at' => $acceptedAt]
            );
            $invoice->recordAuditEvent('payment_reminder_sent', $request->user(),
                $queued ? 'Payment reminder queued for the client.' : 'Payment reminder sent to the client.',
                ['shoot_id' => $shoot->id, 'remaining_balance' => $summary['remaining_balance'] ?? null, 'message_status' => $message->status]
            );
            return response()->json([
                'message' => $queued ? 'Payment reminder queued for delivery.' : 'Payment reminder sent.',
                'shoot_id' => $shoot->id, 'status' => $message->status, 'already_sent' => false,
                'sent_at' => $acceptedAt->toIso8601String(),
            ]);
        } finally {
            $lock->release();
        }
    }
}
