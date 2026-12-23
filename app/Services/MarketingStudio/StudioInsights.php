<?php

namespace App\Services\MarketingStudio;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Cross-account operating counts. Never read designs, prompts, media paths or contact data. */
final class StudioInsights
{
    public function summary(int $days): array
    {
        $end = CarbonImmutable::now('UTC');
        $window = [$end->subDays($days), $end];
        $created = fn (string $table) => DB::table($table)->whereBetween('created_at', $window);

        // Opening a planner or getting a quote can create a version-zero placeholder.
        $byFormat = array_fill_keys(['print', 'reel', 'presentation', 'book', 'social'], 0);
        foreach ($created('marketing_projects')->where('version', '>', 0)->whereIn('format', array_keys($byFormat))
            ->selectRaw('format, count(*) as total')->groupBy('format')->get() as $row) {
            $byFormat[$row->format] = (int) $row->total;
        }
        $orders = $created('listing_studio_order_items')->where('kind', 'ai_edit')
            ->selectRaw('service, status, count(*) as total')->groupBy('service', 'status')->get();
        $posts = $created('social_posts')->selectRaw('status, count(*) as total')->groupBy('status')->get();
        $holidayVideos = $created('studio_holiday_videos')->selectRaw('status, count(*) as total')->groupBy('status')->get();
        // Generation consumes its allowance only after the preview has succeeded.
        $previews = $created('lightbox_ai_edits')->where('quota_state', 'consumed')
            ->selectRaw('count(*) as total, count(case when tool = ? then 1 end) as holiday', ['holiday'])
            ->selectRaw('count(case when published_at is not null and undone_at is null then 1 end) as published')
            ->first();

        return [
            'days' => $days, 'asOf' => $end->toIso8601String(),
            'projects' => array_sum($byFormat), 'byFormat' => $byFormat,
            'socialDesigns' => $created('social_designs')->count(),
            'socialPosts' => $posts->sum('total'),
            'publishedPosts' => $posts->where('status', 'published')->sum('total'),
            'photoOrders' => $orders->sum('total'),
            'holidayOrders' => $orders->where('service', 'holiday')->sum('total'),
            'completedOrders' => $orders->where('status', 'completed')->sum('total'),
            'previews' => (int) $previews->total,
            'holidayPreviews' => (int) $previews->holiday,
            'publishedPreviews' => (int) $previews->published,
            'videoRenders' => $created('studio_video_renders')->count() + $holidayVideos->sum('total'),
            'holidayVideos' => $holidayVideos->sum('total'),
            'holidayVideoFailures' => $holidayVideos->where('status', 'failed')->sum('total'),
            'requests' => $created('listing_studio_requests')->count(),
            'revisions' => $created('listing_studio_revision_tasks')->count(),
            // Show the entire backlog even if it predates the selected period.
            'current' => [
                'activeSubscriptions' => DB::table('listing_studio_subscriptions')
                    ->where('stripe_account_id', config('listing-studio.stripe_account_id'))
                    ->where('livemode', config('listing-studio.stripe_mode') === 'live')
                    ->where('status', 'active')->count(),
                'pendingRequests' => DB::table('listing_studio_requests')->where('status', 'pending')->count(),
                'openRevisions' => DB::table('listing_studio_revision_tasks')->whereNotIn('status', ['delivered', 'cancelled'])->count(),
                'ordersNeedingAttention' => DB::table('listing_studio_order_items')->where('status', 'needs_attention')->count(),
                'postsNeedingAttention' => DB::table('social_posts')->whereIn('status', ['needs_attention', 'unknown', 'failed'])->count(),
            ],
            'recent' => $this->recent($window),
        ];
    }

    /** Latest state per record, limited across all sources, excluding pending project placeholders. */
    private function recent(array $window): array
    {
        $recent = DB::table('marketing_projects')->where('version', '>', 0)
            ->whereBetween('updated_at', $window)
            ->selectRaw("'project' as kind, format as detail, 'saved' as status, updated_at");
        $recent->unionAll(DB::table('listing_studio_order_items')->where('kind', 'ai_edit')
            ->whereBetween('updated_at', $window)->selectRaw("'photo', service, status, updated_at"));
        $recent->unionAll(DB::table('lightbox_ai_edits')->where('quota_state', 'consumed')
            ->whereBetween('updated_at', $window)->selectRaw("'preview', tool, status, updated_at"));
        $recent->unionAll(DB::table('social_posts')->whereBetween('updated_at', $window)
            ->selectRaw("'post', channel, status, updated_at"));
        $recent->unionAll(DB::table('studio_video_renders')->whereBetween('updated_at', $window)
            ->selectRaw("'video', format, status, updated_at"));
        $recent->unionAll(DB::table('studio_holiday_videos')->whereBetween('updated_at', $window)
            ->selectRaw("'video', 'holiday', status, updated_at"));
        $recent->unionAll(DB::table('listing_studio_requests')->whereBetween('updated_at', $window)
            ->selectRaw("'request', type, status, updated_at"));
        $recent->unionAll(DB::table('listing_studio_revision_tasks')->whereBetween('updated_at', $window)
            ->selectRaw("'revision', 'human_revision', status, updated_at"));

        return $recent->orderByDesc('updated_at')->orderBy('kind')->limit(8)->get()->map(fn ($event) => [
            'kind' => $event->kind, 'detail' => $event->detail, 'status' => $event->status,
            'at' => CarbonImmutable::parse($event->updated_at, 'UTC')->toIso8601String(),
        ])->all();
    }
}
