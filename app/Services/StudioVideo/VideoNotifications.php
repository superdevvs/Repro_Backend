<?php

namespace App\Services\StudioVideo;

use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\Studio\StudioClientAccess;
use App\Services\Studio\WorkspaceReadAccess;
use App\Support\LockedWrite;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The saved order and its terminal status are the durable bell event.
 * Polls, page closes, repeated worker deliveries and browser retries cannot send duplicates.
 */
final class VideoNotifications
{
    private static function isReel(StudioWorkspace $workspace): bool
    {
        $variants = $workspace->config['timeline']['variants'] ?? [];

        return $workspace->preset_id === 'video-editor' && $workspace->isRobbieWorkspace()
            && count($variants) === 1 && ($variants[0]['name'] ?? '') === 'Reel takes'
            && ! empty($variants[0]['clips']) && ($workspace->operation['type'] ?? '') === 'generate'
            && ! empty($workspace->operation['id']) && empty($workspace->operation['awaitingPayment']);
    }

    public static function preference(StudioWorkspace $workspace): ?bool
    {
        if (! self::isReel($workspace) || request()->attributes->get('is_impersonating')
            || request()->hasHeader('X-Impersonate-User-Id')) {
            return null;
        }
        $actor = auth()->user();
        if (! $actor || (int) $actor->id !== $workspace->created_by
            || (int) ($workspace->operation['requestedBy'] ?? $workspace->created_by) !== $workspace->created_by
            || ! MarketingStudioAccess::eligible($actor) || StudioClientAccess::isPaused($actor)) {
            return null;
        }

        return self::enabled($workspace);
    }

    public static function enabled(StudioWorkspace $workspace): bool
    {
        $subscription = $workspace->video_notification;

        return $subscription && self::isReel($workspace)
            && in_array($workspace->status, ['generating', 'completed', 'failed'], true)
            && $subscription['userId'] === $workspace->created_by
            && $subscription['operationId'] === ($workspace->operation['id'] ?? null)
            && $subscription['attempt'] === ($workspace->operation['attempt'] ?? 1);
    }

    public function set(StudioWorkspace $record, User $user, array $data): StudioWorkspace
    {
        abort_unless(MarketingStudioAccess::eligible($user), 403);
        $enable = (bool) $data['enabled'];
        $context = array_filter(Arr::only($data, ['project', 'template', 'listing', 'film']), fn ($value) => $value !== null);
        if ($enable && isset($context['project'])) {
            abort_unless(DB::table('marketing_projects')->where([
                'id' => $context['project'], 'client_id' => $user->id, 'format' => 'reel',
            ])->where('version', '>', 0)->exists(), 422, 'Select a saved Reel project you own.');
        }

        return LockedWrite::run(fn () => DB::transaction(function () use ($record, $user, $data, $context, $enable) {
            $current = StudioWorkspace::lockForUpdate()->findOrFail($record->id);
            $operation = $current->operation ?? [];
            abort_unless($current->created_by === (int) $user->id && $current->isRobbieWorkspace()
                && (int) ($operation['requestedBy'] ?? $current->created_by) === (int) $user->id, 403);
            abort_unless(self::isReel($current), 422, 'Choose a Reel currently in generation.');

            // Progress checkpoints also increment version. Accept an older poll from this
            // attempt, including a click while the worker commits the final status.
            abort_unless(($operation['id'] ?? null) === $data['operationId']
                && $data['version'] >= ($operation['attemptVersion'] ?? 1) && $data['version'] <= $current->version
                && in_array($current->status, ['generating', 'completed', 'failed'], true),
                409, 'This generation has changed. Refresh Studio takes.');
            if ($enable === self::enabled($current)) {
                return $current;
            }

            $current->video_notification = $enable ? [
                'userId' => (int) $user->id,
                'operationId' => $operation['id'],
                'attempt' => $operation['attempt'] ?? 1,
                'context' => $context,
            ] : null;
            // No update to the reviewed order version, timestamps, or provider checkpoints.
            StudioWorkspace::withoutTimestamps(fn () => $current->save());

            return $current;
        }), 'studio.video.notification');
    }

    public function notifications(User $user, int $limit): Collection
    {
        if (! MarketingStudioAccess::eligible($user) || StudioClientAccess::isPaused($user)) {
            return collect();
        }

        $orders = StudioWorkspace::query()->where('created_by', $user->id)
            ->where('preset_id', 'video-editor')->whereNotNull('video_notification')
            ->whereIn('status', ['completed', 'failed'])->latest('updated_at')->limit($limit)
            ->get(['id', 'name', 'created_by', 'video_notification', 'operation', 'status', 'updated_at',
                'listing_studio_trial_id', 'listing_studio_order_item_id', 'editing_dispatch_id', 'preset_id',
                'media', 'access_media', 'config', 'shoot_id'])
            ->filter(self::enabled(...));
        if ($orders->isEmpty()) {
            return collect();
        }

        $visible = array_flip(app(WorkspaceReadAccess::class)->visibleIds($orders, $user));

        return $orders->filter(fn ($row) => isset($visible[$row->id]))->map(function (StudioWorkspace $row): array {
            $subscription = $row->video_notification;
            $context = $subscription['context'];
            $route = '/marketing-studio/reel'.(isset($context['project']) ? '/'.$context['project'] : '');
            $params = Arr::only($context, ['template', 'listing', 'film']) + [
                'take' => $row->id, 'operation' => $subscription['operationId'], 'attempt' => $subscription['attempt'],
            ];
            $ready = $row->status === 'completed';

            return [
                'id' => 'studio-video-'.$subscription['operationId'].'-'.$subscription['attempt'],
                'type' => 'system', 'isOwnAction' => false,
                'action' => $ready ? 'studio_video_ready' : 'studio_video_failed',
                'message' => $ready ? $row->name.' is ready to review.' : $row->name.' could not finish generating. Open Studio takes to review it.',
                'timestamp' => $subscription['finishedAt'] ?? $row->updated_at->toIso8601String(),
                'actionUrl' => $route.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986),
                'actionLabel' => 'Open Studio takes',
            ];
        })->values();
    }
}
