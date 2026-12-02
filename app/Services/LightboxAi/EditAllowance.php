<?php

namespace App\Services\LightboxAi;

use App\Models\{LightboxAiEdit, ListingStudioSubscription, User};

class EditAllowance
{
    public function period(User $actor): array
    {
        $now = now();
        $subscription = ListingStudioSubscription::where('client_id', $actor->id)->where('livemode', true)
            ->whereIn('plan_code', ['pro', 'studio'])->where('status', 'active')->where('sync_status', 'synced')
            ->where('latest_invoice_status', 'paid')->whereNotNull('last_paid_at')
            ->where('current_period_start', '<=', $now)->where('current_period_end', '>', $now)
            ->orderByDesc('current_period_start')->first();

        if (! $subscription) {
            return ['plan' => 'free', 'bucket' => 'free-lifetime', 'resets_at' => null];
        }

        $anchor = $subscription->current_period_start->toImmutable();
        $month = max(0, ($now->year - $anchor->year) * 12 + $now->month - $anchor->month);
        if ($anchor->addMonthsNoOverflow($month)->gt($now)) {
            $month = max(0, $month - 1);
        }
        $start = $anchor->addMonthsNoOverflow($month);
        $end = $anchor->addMonthsNoOverflow($month + 1)->min($subscription->current_period_end);

        return ['plan' => $subscription->plan_code, 'bucket' => 'paid-'.$start->timestamp, 'resets_at' => $end->toISOString()];
    }

    /** Reservations and completed previews share a bucket even when their private bytes expire. */
    public function balances(User $actor, array $period): array
    {
        $usage = LightboxAiEdit::where('quota_owner_id', $actor->id)->where('quota_bucket', $period['bucket'])
            ->whereIn('quota_state', ['reserved', 'consumed'])->selectRaw('tool, COUNT(*) AS uses')
            ->groupBy('tool')->pluck('uses', 'tool');

        $balances = [];
        foreach (config('lightbox-ai.tools') as $tool => $definition) {
            $limit = max(0, (int) $definition['limits'][$period['plan']]);
            $balances[$tool] = ['remaining' => max(0, $limit - ($usage[$tool] ?? 0)), 'limit' => $limit,
                'resets_at' => $period['resets_at']];
        }

        return $balances;
    }
}
