<?php

namespace App\Services\LightboxAi;

use App\Models\{LightboxAiEdit, ListingStudioSubscription, User};
use App\Services\MarketingStudio\MarketingStudioAccess;
use Illuminate\Support\Facades\DB;

class EditAllowance
{
    public const MANAGER_CREDITS = 999;
    public const REP_MONTHLY_CREDITS = 99;
    public const SHARED_BUCKET = 'generation-grant';
    public const MANAGER_BUCKET = 'editing-manager-lifetime';
    public const UNLIMITED_BUCKET = 'staff-unlimited';
    public static function batchLimit(array $definition): int
    {
        return max(1, ...array_values($definition['limits']));
    }

    public static function staffPlan(User $actor): ?string
    {
        return match (strtolower(str_replace(['_', '-', ' '], '', (string) $actor->role))) {
            'superadmin' => 'superadmin',
            'editingmanager' => 'editing_manager',
            default => null,
        };
    }

    public function period(User $actor): array
    {
        if (MarketingStudioAccess::rep($actor)) {
            $month = now(config('schedule.calendar_timezone', 'America/New_York'))->startOfMonth();
            return [
                'plan' => 'salesrep',
                'bucket' => 'rep-month-'.$month->format('Y-m'),
                'resets_at' => $month->addMonth()->toISOString(),
            ];
        }
        if ($staff = self::staffPlan($actor)) {
            return ['plan' => $staff, 'bucket' => $staff === 'superadmin' ? self::UNLIMITED_BUCKET : self::MANAGER_BUCKET, 'resets_at' => null];
        }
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
        $usage = $this->usage($actor, $period['bucket'])->selectRaw('tool, count(*) as uses')->groupBy('tool')->pluck('uses', 'tool');
        [$granted, $bonus] = $this->grantBalance($actor);
        $manager = $period['plan'] === 'editing_manager';
        $rep = $period['plan'] === 'salesrep';
        $superadmin = $period['plan'] === 'superadmin';
        $sharedBase = match ($period['plan']) {
            'salesrep' => self::REP_MONTHLY_CREDITS,
            'editing_manager' => self::MANAGER_CREDITS,
            default => null,
        };
        $sharedUsed = $usage->sum();

        $balances = [];
        foreach (config('lightbox-ai.tools') as $tool => $definition) {
            $batchLimit = self::batchLimit($definition);
            $base = $sharedBase ?? max(0, (int) ($definition['limits'][$period['plan']] ?? 0));
            $included = max(0, $base - ($sharedBase !== null ? $sharedUsed : $usage->get($tool, 0)));
            $balances[$tool] = [
                // Numeric capacity remains usable by old batch clients. Unlimited is authoritative.
                'remaining' => $superadmin ? $batchLimit : $included + $bonus,
                'limit' => $superadmin ? $batchLimit : $base + $granted,
                'shared_remaining' => ($manager || $rep) ? $included + $bonus : null,
                'included_remaining' => $included, 'unlimited' => $superadmin || $manager,
                'batch_limit' => $batchLimit, 'resets_at' => $period['resets_at'],
            ];
        }

        return $balances;
    }

    public function account(User $user): array
    {
        [, $shared] = $this->grantBalance($user);
        if (MarketingStudioAccess::rep($user)) {
            $period = $this->period($user);
            $included = max(0, self::REP_MONTHLY_CREDITS - $this->usage($user, $period['bucket'])->count());
            return $user->only(['id', 'name', 'email', 'role']) + [
                'monthly_limit' => self::REP_MONTHLY_CREDITS,
                'included_remaining' => $included,
                'top_up_remaining' => $shared,
                'shared_remaining' => $included + $shared,
                'resets_at' => $period['resets_at'],
                'unlimited' => false,
            ];
        }
        $staff = self::staffPlan($user);
        if ($staff === 'editing_manager') $shared += max(0, self::MANAGER_CREDITS - $this->usage($user, self::MANAGER_BUCKET)->count());
        return $user->only(['id', 'name', 'email', 'role']) + ['shared_remaining' => $shared, 'unlimited' => $staff !== null];
    }

    public function reservationBucket(array $period, array $balance): string
    {
        if ($period['plan'] === 'superadmin' || $balance['included_remaining'] > 0) return $period['bucket'];
        // Work beyond the manager's counter must never become debt against future top-ups.
        if ($balance['unlimited'] && $balance['remaining'] === 0) return self::UNLIMITED_BUCKET;
        return self::SHARED_BUCKET;
    }

    private function grantBalance(User $actor): array
    {
        $granted = (int) DB::table('lightbox_generation_grants')->where('account_id', $actor->id)->sum('amount');
        return [$granted, $granted ? max(0, $granted - $this->usage($actor, self::SHARED_BUCKET)->count()) : 0];
    }

    private function usage(User $actor, string $bucket): \Illuminate\Database\Eloquent\Builder
    {
        return LightboxAiEdit::where('quota_owner_id', $actor->id)->where('quota_bucket', $bucket)->whereIn('quota_state', ['reserved', 'consumed']);
    }
}
