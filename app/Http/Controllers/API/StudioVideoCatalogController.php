<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\StudioAvatarTemplate;
use App\Models\StudioMusicTrack;
use App\Models\StudioVideoEffectPreset;
use App\Services\Studio\WorkspaceVideoAudio;
use App\Services\StudioVideo\ContinuousReel;
use App\Services\StudioVideo\TimelineValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Listing Studio videos: what the editor may offer, and timeline preflight. */
class StudioVideoCatalogController extends Controller
{
    public function index(WorkspaceVideoAudio $audio): JsonResponse
    {
        $this->ensureEnabled();

        return response()->json(['data' => [
            'version' => TimelineValidator::VERSION,
            'libraryVersion' => 1,
            'effects' => StudioVideoEffectPreset::query()->where('enabled', true)->orderBy('sort_order')->get()
                ->map(fn (StudioVideoEffectPreset $e) => [
                    'slug' => $e->slug, 'name' => $e->name, 'category' => $e->category, 'description' => $e->description,
                    'sceneTypes' => $e->scene_types, 'blocksLinking' => $e->blocksLinking(), 'hasSample' => $e->sample_path !== null,
                    'renderMode' => $e->isRenderOnly() ? 'render' : 'ai',
                    'sourceHint' => $e->recipe['sourceHint'] ?? null,
                    'collection' => $e->recipe['collection'] ?? null,
                    'illustrative' => (bool) ($e->recipe['illustrative'] ?? false),
                    'input' => ($e->recipe['input'] ?? []) ?: null,
                    'styles' => $e->styles(),
                ])->values(),
            'music' => StudioMusicTrack::query()->where('enabled', true)->orderBy('sort_order')->get()
                ->map(fn (StudioMusicTrack $t) => [
                    'slug' => $t->slug, 'name' => $t->name, 'mood' => $t->mood,
                    'durationSeconds' => $t->duration_seconds, 'bpm' => $t->bpm, 'beatCount' => count($t->beats ?? []),
                    'previewUrl' => $audio->catalogTrackPath($t) ? route('studio.videos.music-preview', ['slug' => $t->slug], false) : null,
                ])->values(),
            'avatarTemplates' => StudioAvatarTemplate::query()->where('enabled', true)->orderBy('sort_order')->get()
                ->map(fn (StudioAvatarTemplate $t) => [
                    'slug' => $t->slug, 'name' => $t->name, 'category' => $t->category, 'recommended' => $t->recommended,
                    'runtimeSeconds' => $t->runtime_seconds, 'aspect' => $t->aspect, 'priceKey' => $t->price_key,
                    'hasSample' => $t->sample_path !== null,
                ])->values(),
            'limits' => config('studio_videos.limits'),
            'formats' => config('studio_videos.formats'),
            'branding' => config('studio_videos.branding'),
            'resolutions' => config('studio_videos.resolutions'),
            'transitions' => config('studio_videos.transitions'),
            'textStyles' => config('studio_videos.text_styles'),
            'textPositions' => config('studio_videos.text_positions'),
            'creation' => [
                'enabled' => (bool) config('studio_videos.generation_enabled') && \App\Services\StudioVideo\VideoRenderer::configured(),
                'continuousReel' => ContinuousReel::available(),
            ],
        ]]);
    }

    public function floorplans(Request $request, int $shootId, \App\Services\SocialStudio\SocialMedia $media): JsonResponse
    {
        $this->ensureEnabled();

        return response()->json(['data' => array_values($media->reelFloorplans($request->user(), $shootId))]);
    }

    public function floorplanDiagram(Request $request, int $shootId, int $fileId, \App\Services\SocialStudio\SocialMedia $media): \Illuminate\Http\Response
    {
        $this->ensureEnabled();
        abort_unless(isset($media->reelFloorplans($request->user(), $shootId)[$fileId]), 404);
        try {
            $bytes = app(\App\Services\Studio\WorkspaceMediaService::class)->bytes(['fileId' => $fileId, 'kind' => 'image']);
        } catch (\RuntimeException) {
            abort(422, 'The floorplan could not be read. Select another plan or continue without a map.');
        }
        $png = app(\App\Services\StudioVideo\ReelFloorplanDiagram::class)->draw($bytes);

        return response($png, 200, [
            'Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function previewReel(int $templateId, string $hash): BinaryFileResponse
    {
        $this->ensureEnabled();
        abort_unless(ContinuousReel::known($templateId) && preg_match('/^[a-f0-9]{64}$/D', $hash), 404);
        $path = config('studio_videos.reel_previews')."/{$templateId}/{$hash}.mp4";
        abort_unless(is_file($path), 404);

        // BinaryFileResponse defaults to public and overrides a private header during construction.
        return new BinaryFileResponse($path, 200, [
            'Content-Type' => 'video/mp4', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff',
        ], public: false);
    }

    public function previewMusic(string $slug, WorkspaceVideoAudio $audio): BinaryFileResponse
    {
        $this->ensureEnabled();
        $track = StudioMusicTrack::query()->where('slug', $slug)->where('enabled', true)->firstOrFail();
        $path = $audio->catalogTrackPath($track);
        abort_unless($path, 404);
        $type = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'wav' => 'audio/wav',
            'flac' => 'audio/flac',
        };

        return response()->file($path, ['Content-Type' => $type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function validateTimeline(Request $request, TimelineValidator $validator): JsonResponse
    {
        $this->ensureEnabled();
        $mediaIds = $request->input('mediaIds', []);
        abort_unless(is_array($mediaIds) && array_is_list($mediaIds) && count($mediaIds) <= 500, 422, 'mediaIds must be a list.');

        return response()->json(['data' => $validator->validate(
            $request->input('timeline'),
            array_values(array_filter($mediaIds, 'is_string')),
            presenterOwner: (int) $request->user()->id,
        )]);
    }

    private function ensureEnabled(): void
    {
        abort_unless(config('studio_videos.enabled'), 404);
    }
}
