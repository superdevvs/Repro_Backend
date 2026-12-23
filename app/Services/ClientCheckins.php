<?php

namespace App\Services;

use App\Models\EditingRequest;
use App\Models\Shoot;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\LockedWrite;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClientCheckins
{
    public function settings(): array
    {
        $row = DB::table('checkin_campaigns')->first();
        $defaults = collect(json_decode(file_get_contents(resource_path('checkins.json')), true))->map(fn ($q) => $q + ['enabled' => true, 'start' => null, 'audience' => 'all'])->all();

        return ['version' => $row?->version ?? 0] + ($row ? json_decode($row->settings, true) : ['enabled' => true, 'automatic_summary' => false, 'days' => 7, 'recap' => null, 'questions' => $defaults]);
    }

    public function enabled($id): bool
    {
        return (bool) (DB::table('checkin_preferences')->where('user_id', $id)->value('enabled') ?? true);
    }

    public function offer(User $user): ?array
    {
        $id = $user->id;
        $now = now();
        $local = $now->copy()->timezone('America/New_York');
        $week = $local->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        if (! $this->enabled($id)) {
            return null;
        }
        $history = DB::table('client_checkins')->where('user_id', $id)->latest('offered_at')->limit(40)->get();
        $last = $history->first();
        if ($last && ($last->week === $week || Carbon::parse($last->offered_at)->gt($now->copy()->subDays(7)))) {
            return null;
        }
        $cfg = $this->settings();
        if (! $cfg['enabled'] || SupportTicket::where('requester_id', $id)->whereNotIn('status', ['resolved', 'closed'])->exists() || DB::table('client_checkins')->where('user_id', $id)->where('flagged', true)->whereNull('resolved_at')->exists()) {
            return null;
        }
        // Legacy bookings can carry a cancellation on just one of the two status fields.
        $excluded = ['cancelled', 'canceled', 'declined', 'import_draft'];
        $shoots = Shoot::where('client_id', $id)
            ->whereNotIn('status', $excluded)
            ->where(fn ($query) => $query->whereNull('workflow_status')->orWhereNotIn('workflow_status', $excluded));
        $booked = (clone $shoots)->latest()->first();
        $count = (clone $shoots)->where('created_at', '>=', now()->subDays(30))->count();
        $segment = $count >= 4 ? 'frequent' : ($count >= 2 ? 'regular' : 'occasional');
        $skips = $history->takeWhile(fn ($r) => $r->state === 'skipped')->count();
        $days = max($cfg['days'], $count >= 4 ? 7 : ($count >= 2 ? 14 : 30), $skips >= 3 ? 60 : ($skips === 2 ? 30 : 0));
        $delivered = (clone $shoots)->whereIn('workflow_status', ['delivered', 'active'])->whereRaw('coalesce(admin_verified_at,completed_at) is not null')->orderByRaw('coalesce(admin_verified_at,completed_at) desc');
        $shoot = (clone $delivered)->first();
        $date = $shoot?->admin_verified_at ?? $shoot?->completed_at;
        if ($date && $date->gt(now()->subHours(24))) {
            return null;
        }
        $first = $shoot && (clone $delivered)->count() === 1;
        if ($last && Carbon::parse($last->offered_at)->gt(now()->subDays($first && $last->topic === 'welcome' && ! $skips ? $cfg['days'] : $days))) {
            return null;
        }
        $cycle = $last?->cycle ?? 1;
        $used = $history->where('cycle', $cycle)->pluck('topic')->all();
        $catalog = collect($cfg['questions'])->keyBy('key');
        $base = array_map(fn ($i) => sprintf('%02d', $i), range(1, 14));
        $recent = $date && $date->gte(now()->subDays(60));
        $priority = [];
        if (! $booked) {
            if ($history->contains('topic', 'welcome')) {
                return null;
            }
            $list = ['welcome'];
        } elseif (! $recent && $booked->created_at?->lt(now()->subDays(60)) && ! $booked->scheduled_date?->isFuture()) {
            if ($history->where('topic', 'return')->where('offered_at', '>=', $booked->created_at->toDateTimeString())->isNotEmpty()) {
                return null;
            }
            $list = ['return'];
        } else {
            $list = $recent ? $base : ['02', '04', '07', '09', '12', '14'];
            if (! $shoot?->photographer_id) {
                $list = array_diff($list, ['05']);
            }
            $available = array_filter($list, fn ($key) => $catalog[$key]['enabled'] && in_array($catalog[$key]['audience'], ['all', $segment]));
            if ($available && ! array_diff($available, $used)) {
                if ($cfg['recap'] && ! in_array('recap', $used) && $catalog['recap']['enabled']) {
                    $list = ['recap'];
                } else {
                    if (Carbon::parse($last->offered_at)->gt(now()->subDays(14))) {
                        return null;
                    }
                    $cycle++;
                    $used = [];
                }
            }
            if ($list !== ['recap']) {
                if ($first && $recent) {
                    $priority[] = '01';
                }
                if ($recent && $date->gte(now()->subHours(48))) {
                    $priority[] = '03';
                }
                if ($recent && EditingRequest::where('shoot_id', $shoot->id)->where('status', 'completed')->where('updated_at', '>=', now()->subWeek())->exists()) {
                    $priority[] = 'revision';
                }
                if ($recent && $date->gte(now()->subWeek()) && $shoot->photographer_id) {
                    $priority[] = '05';
                }
                if ($booked->created_at?->gte(now()->subWeek())) {
                    $priority[] = '02';
                }
            }
        }
        foreach (array_unique([...$priority, ...$list]) as $key) {
            $q = $catalog[$key];
            if (! $q['enabled'] || in_array($key, $used, true) || ! in_array($q['audience'], ['all', $segment]) || $q['start'] > $local->toDateString()) {
                continue;
            }
            $previous = $history->firstWhere('topic', $key);
            if ($previous && Carbon::parse($previous->offered_at)->gt(now()->subDays($key === '13' ? 92 : 90))) {
                continue;
            }
            if ($key === '05') {
                $q['prompt'] = str_replace('{photographer}', Str::before(User::find($shoot->photographer_id)?->name ?: 'your photographer', ' ') ?: 'your photographer', $q['prompt']);
            }
            if ($key === 'recap') {
                $q['message'] = $cfg['recap'];
            }
            $uuid = (string) Str::uuid();
            $target = $key === '02' ? $booked?->id : (in_array($key, ['01', '03', '05', '06', 'revision']) ? $shoot?->id : null);

            return LockedWrite::run(fn () => DB::transaction(function () use ($id, $uuid, $week, $cycle, $key, $q, $target, $now, $last) {
                DB::table('checkin_preferences')->insertOrIgnore(['user_id' => $id]);
                if (! DB::table('checkin_preferences')->where('user_id', $id)->lockForUpdate()->value('enabled') || DB::table('client_checkins')->where('user_id', $id)->latest('offered_at')->value('id') !== $last?->id) {
                    return null;
                }
                $ok = DB::table('client_checkins')->insertOrIgnore(['id' => $uuid, 'user_id' => $id, 'topic' => $key, 'shoot_id' => $target, 'week' => $week, 'cycle' => $cycle, 'question' => json_encode($q), 'offered_at' => $now]);

                return $ok ? ['id' => $uuid, 'question' => $q] : null;
            }));
        }

        return null;
    }

    public function summary(string $week): ?string
    {
        $stats = DB::table('client_checkins')->where('week', $week)->where('client_checkins.state', 'answered')->get(['topic', 'answer', 'question'])->map(function ($row) {
            $q = json_decode($row->question, true);

            return $q['title'].' · '.($q['type'] === 'text' ? 'written response' : $row->answer);
        })->countBy();
        if ($stats->isEmpty()) {
            return null;
        } $stats = $stats->sortKeys();
        $text = cache()->remember('checkin-summary-'.$week.'-'.md5($stats->toJson()), 8467200, function () use ($stats) {
            $result = app(\App\Services\ReproAi\LlmClient::class)->chatCompletion([['role' => 'system', 'content' => 'Summarize weekly real estate photography survey counts in three short sentences. Ratings are 1–5 except Recommendations 0–10. Include one practical next step. Do not infer sentiment from written response counts.'], ['role' => 'user', 'content' => $stats->toJson()]], [], false, ['usage_feature' => 'checkin_summary', 'max_tokens' => 800]);
            $text = $result['choices'][0]['message']['content'] ?? null;
            abort_unless($text, 503);

            return $text;
        });

        return $text;
    }
}
