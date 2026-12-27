<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class StudioWorkspace extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['access_media', 'video_notification'];

    protected $casts = [
        'shoot_id' => 'integer', 'shoot_service_ids' => 'array', 'shoot_service_item_ids' => 'array',
        'media' => 'array', 'access_media' => 'array', 'config' => 'array', 'outputs' => 'array',
        'prepared_frames' => 'array', 'operation' => 'array', 'history' => 'array', 'scene_treatments' => 'array',
        'version' => 'integer', 'progress' => 'integer', 'team_id' => 'integer', 'created_by' => 'integer',
        'video_notification' => 'array',
    ];

    public function listingStudioTrial(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ListingStudioGuestTrial::class, 'listing_studio_trial_id');
    }

    public function listingStudioOrderItem(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ListingStudioOrderItem::class, 'listing_studio_order_item_id');
    }

    public function isBusy(): bool
    {
        return in_array($this->status, ['preparing', 'generating'], true);
    }

    public function isVideo(): bool
    {
        return in_array($this->preset_id, ['walkthrough', 'property-reel', 'social-teaser', 'video-editor'], true);
    }

    /** Ordered storyboard selection. Older drafts with no frames use the whole library. */
    public function reelFrameIds(): array
    {
        return array_column($this->config['frames'] ?? [], 'mediaId') ?: array_column($this->media ?? [], 'id');
    }

    public function isRobbieWorkspace(): bool
    {
        return ! ($this->listing_studio_trial_id || $this->listing_studio_order_item_id || $this->editing_dispatch_id);
    }

    /** Laravel converts blank request strings to null; the workspace API exposes strings. */
    public static function normalizeConfigStrings(array $config): array
    {
        $config['prompt'] = (string) ($config['prompt'] ?? '');
        $config['text']['title'] = (string) ($config['text']['title'] ?? '');
        $config['text']['subtitle'] = (string) ($config['text']['subtitle'] ?? '');
        foreach ($config['frames'] ?? [] as $index => $frame) {
            if (array_key_exists('prompt', $frame)) {
                $config['frames'][$index]['prompt'] = (string) ($frame['prompt'] ?? '');
            }
        }

        return $config;
    }

    public function presentSummary(): array
    {
        $media = $this->media ?? [];
        $firstImage = collect($this->outputs ?? [])->firstWhere('kind', 'image');
        $firstMedia = isset($media[0]) ? \App\Services\Studio\WorkspaceMediaService::withUploadPreview($media[0]) : [];

        return [
            'id' => $this->id, 'shootId' => $this->shoot_id, 'parentWorkspaceId' => $this->parent_workspace_id,
            'name' => $this->name, 'presetId' => $this->preset_id, 'status' => $this->status,
            'progress' => $this->generationProgress()['progress'] ?? $this->progress,
            'mediaCount' => count($media),
            'thumbnailUrl' => ($firstImage['url'] ?? '') ?: ($firstMedia['thumbnailUrl'] ?? null),
            'updatedAt' => $this->updated_at?->toIso8601String(),
        ];
    }

    public function present(): array
    {
        $generation = $this->generationProgress();
        $grouped = isset($this->operation['providerState']['full-shoot-groups']) || collect($this->outputs ?? [])->contains(fn ($output) => ! empty($output['sourceMediaIds']));
        $legacyFullShoot = $this->preset_id === 'full-shoot' && ! $grouped && (
            ! empty($this->outputs) || collect(array_keys($this->operation['providerState'] ?? []))->contains(fn ($key) => str_starts_with($key, 'photo-listing-'))
        );

        return [
            'shootId' => $this->shoot_id, 'parentWorkspaceId' => $this->parent_workspace_id,
            'id' => $this->id, 'name' => $this->name, 'presetId' => $this->preset_id,
            'photoGroups' => $this->preset_id === 'full-shoot' && $this->shoot_id && ! $legacyFullShoot
                ? ($this->operation['providerState']['full-shoot-groups'] ?? app(\App\Services\Studio\FullShootPhotoGroups::class)->forWorkspace($this)) : null,
            'requiresReview' => $legacyFullShoot,
            'sceneTreatments' => (object) \App\Services\Studio\WorkspaceSceneTreatments::present($this),
            'media' => array_map([\App\Services\Studio\WorkspaceMediaService::class, 'withUploadPreview'], $this->media ?? []), 'config' => self::normalizeConfigStrings($this->config ?? []), 'status' => $this->status,
            'progress' => $generation['progress'] ?? $this->progress, 'generation' => $generation ? \Illuminate\Support\Arr::except($generation, ['progress']) : null,
            'generationScope' => $this->isBusy() && ! $this->isVideo() ? [
                'mediaIds' => in_array($this->operation['type'] ?? '', ['revision', 'upscale', 'extend'], true)
                    ? [$this->operation['payload']['mediaId']]
                    : (($this->operation['type'] ?? '') === 'adjust' ? array_column($this->operation['payload']['targets'], 'mediaId') : null),
                'completedMediaIds' => $this->operation['completed'] ?? [],
            ] : null,
            'error' => $this->error, 'version' => $this->version,
            'videoNotificationEnabled' => \App\Services\StudioVideo\VideoNotifications::preference($this),
            // Correlate uncertain client submissions without exposing provider checkpoints.
            'operationReceipt' => ! empty($this->operation['id']) ? [
                'id' => $this->operation['id'],
                'type' => $this->operation['type'] ?? null,
                'requestId' => $this->operation['key'] ?? null,
                'startedAt' => $this->operation['startedAt'] ?? null,
                ...($this->preset_id === 'video-editor' ? ['attempt' => $this->operation['attempt'] ?? 1] : []),
            ] : null,
            'outputs' => array_map(fn ($output) => \Illuminate\Support\Arr::except($output, ['reelJobId', 'vsai']), $this->outputs ?? []), 'preparedFrames' => $this->prepared_frames ?? [],
            'history' => array_map(fn ($event) => \Illuminate\Support\Arr::except($event, ['reelJobId']), $this->history ?? []),
            // Video editor: signed links to finished videos and generated clips (for the live preview).
            'videoFiles' => $this->preset_id === 'video-editor'
                ? \App\Http\Controllers\API\StudioVideoFileController::links($this, app(\App\Services\StudioVideo\ClipPlanner::class)) : null,
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'capabilities' => ['framePreparation' => true, 'regionRevisions' => true, 'originalPhotoTools' => true, 'photoExtend' => true, 'scenePreviews' => $this->isRobbieWorkspace(),
                'video' => \App\Services\Studio\WorkspaceVideoOptions::capabilities(),
                'objectDetection' => filled(config('services.openai.api_key')), 'pixelSegmentation' => false,
                'crossFrameContinuity' => false, 'transitions' => \App\Services\Studio\ReelCompositionService::TRANSITIONS,
                'startEndFrameConditioning' => filled(config('services.fal.walkthrough_model')),
                'textStyles' => \App\Services\Studio\ReelCompositionService::TEXT_STYLES],
        ];
    }

    /** Object key ordering must not discard paid checkpoints; frame list ordering remains meaningful. */
    public static function canonicalConfig(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalConfig($item);
            }
        }

        return $value;
    }

    private function generationProgress(): ?array
    {
        if ($this->status === 'generating' && $this->preset_id === 'full-shoot') {
            return $this->operation['providerState']['full-shoot-progress'] ?? null;
        }
        if ($this->status === 'generating' && $this->preset_id === 'video-editor') {
            if (! empty($this->operation['awaitingPayment'])) {
                return ['phase' => 'payment', 'total' => 0, 'submitted' => 0, 'completed' => 0, 'rendered' => 0, 'renders' => 0, 'progress' => 0];
            }

            return $this->operation['providerState']['video-progress'] ?? ['phase' => 'submitting', 'total' => 0, 'submitted' => 0, 'completed' => 0, 'rendered' => 0, 'renders' => 0, 'progress' => 0];
        }
        if ($this->status !== 'generating' || ! $this->isVideo() || ($this->operation['type'] ?? null) !== 'generate') {
            return null;
        }
        $total = count($this->config['frames'] ?? []) ?: count($this->media ?? []);
        $job = AiReelJob::whereKey($this->operation['reelJobId'] ?? 0)->where('user_id', $this->created_by)->first();
        if (! $job || ($job->workflow_config['studioWorkspaceId'] ?? null) !== $this->id) {
            return ['phase' => 'submitting', 'total' => $total, 'submitted' => 0, 'completed' => 0, 'progress' => 0];
        }
        $runtime = $job->workflow_config['_studioRuntime'] ?? [];
        $completed = min($total, count(array_unique(array_merge(array_keys($runtime['clips'] ?? []), array_keys($runtime['localClips'] ?? [])))));
        $submitted = min($total, count(array_unique(array_merge(array_keys($runtime['requests'] ?? []), array_keys($runtime['clips'] ?? []), array_keys($runtime['localClips'] ?? [])))));
        $phase = in_array($job->status, [AiReelJob::STATUS_STITCHING, AiReelJob::STATUS_COMPLETED], true) ? 'rendering' : ($submitted < $total ? 'submitting' : 'generating');
        $progress = $phase === 'rendering' ? 95 : (int) round(20 * $submitted / max(1, $total) + 70 * $completed / max(1, $total));

        return compact('phase', 'total', 'submitted', 'completed', 'progress');
    }
}
