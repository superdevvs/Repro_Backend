<?php

namespace App\Services\Payments;

use App\Models\Shoot;

class ShootPaymentEligibilityService
{
    /** @return array{payable: bool, total: float, paid: float, remaining: float, status: string} */
    public function summarize(Shoot $shoot): array
    {
        $shoot->loadMissing('payments.refunds');
        $total = max((float) ($shoot->total_quote ?? 0), 0);
        $paid = max((float) $shoot->calculateCanonicalTotalPaid(), 0);
        $remaining = max(round($total - $paid, 2), 0);
        $bypass = $shoot->bypass_paywall && ! $shoot->require_full_payment_before_downloads;
        $tolerance = $shoot->require_full_payment_before_downloads ? 0 : 0.01;
        $payable = ! $bypass && $total > $tolerance && $remaining > $tolerance;

        return [
            'payable' => $payable,
            'total' => $total,
            'paid' => $paid,
            'remaining' => $remaining,
            'status' => ! $payable
                ? 'paid'
                : ($paid > $tolerance ? 'partial' : 'unpaid'),
        ];
    }

    public function canPay(Shoot $shoot): bool
    {
        return $this->summarize($shoot)['payable'];
    }
}
