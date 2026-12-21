<?php

namespace App\Http\Controllers;

use App\Services\Invoices\PhotographerEarnings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PhotographerAccountingController extends Controller
{
    public function earnings(Request $request, PhotographerEarnings $earnings): JsonResponse
    {
        // The self-service route never accepts a payee ID from the browser.
        return response()->json($earnings->summary((int) $request->user()->id));
    }

    public function allEarnings(Request $request, PhotographerEarnings $earnings): JsonResponse
    {
        $this->requireReviewer($request);

        return response()->json($earnings->summary());
    }

    public function markPaid(Request $request, InvoiceController $payments): JsonResponse
    {
        $this->requireReviewer($request);
        $timezone = config('schedule.calendar_timezone', 'America/New_York');
        $today = now($timezone)->toDateString();
        $data = $request->validate([
            'invoices' => 'required|array|min:1|max:50',
            'invoices.*.id' => 'required|integer|min:1|distinct',
            'invoices.*.photographer_id' => 'required|integer|min:1',
            'invoices.*.revision' => 'required|integer|min:0',
            'invoices.*.amount_cents' => 'required|integer|min:1',
            'paid_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'payment_method' => 'required|in:ach,zelle,cash,check,other',
            'reference' => 'nullable|required_if:payment_method,check,other|string|max:200',
        ]);

        $method = $data['payment_method'];
        $reference = trim($data['reference'] ?? '');
        // Only forward the settlement fields. In particular no custom amount,
        // payee, client-payment or sent flag can be injected into a batch.
        $payment = Request::create('/', 'POST', [
            'payment_method' => $method,
            // A date chosen in Accounting starts on the business calendar.
            // Store that instant in UTC so Eastern timestamps keep the same day.
            'paid_at' => \Carbon\Carbon::parse($data['paid_at'], $timezone)->utc()->toDateTimeString(),
            'payment_details' => array_filter([
                'check_number' => $method === 'check' ? $reference : null,
                'notes' => $reference,
            ], static fn ($value) => $value !== null && $value !== ''),
        ]);
        $payment->setUserResolver($request->getUserResolver());

        $results = [];
        foreach ($data['invoices'] as $expected) {
            $id = (int) $expected['id'];
            try {
                $response = $payments->recordPhotographerPayment($payment, $id, $expected);
                $body = $response->getData(true);
                $results[] = $response->isSuccessful()
                    ? ['id' => $id, 'status' => 'paid', 'amount' => $body['amount']]
                    : ['id' => $id, 'status' => 'skipped', 'reason' => $body['message']];
            } catch (\Throwable $error) {
                report($error);
                $results[] = ['id' => $id, 'status' => 'error', 'reason' => 'Could not confirm payment. Refresh and check this invoice.'];
            }
        }

        return response()->json(['results' => $results]);
    }

    private function requireReviewer(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['admin', 'superadmin', 'editing_manager'], true), 403);
    }
}
