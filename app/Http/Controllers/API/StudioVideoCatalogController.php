<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\StudioAvatarTemplate;
use App\Models\StudioMusicTrack;
use App\Models\StudioVideoEffectPreset;
use App\Services\StudioVideo\TimelineValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Listing Studio videos: what the editor may offer, and timeline preflight. */
class StudioVideoCatalogController extends Controller
{
    public function index(): JsonResponse
    {
        $this->ensureEnabled();

        return response()->json(['data' => [
            'version' => TimelineValidator::VERSION,
            'effects' => StudioVideoEffectPreset::query()->where('enabled', true)->orderBy('sort_order')->get()
                ->map(fn (StudioVideoEffectPreset $e) => [
                    'slug' => $e->slug, 'name' => $e->name, 'category' => $e->category, 'description' => $e->description,
                    'sceneTypes' => $e->scene_types, 'blocksLinking' => $e->blocksLinking(), 'hasSample' => $e->sample_path !== null, 'styles' => $e->styles(),
                ])->values(),
            'music' => StudioMusicTrack::query()->where('enabled', true)->orderBy('sort_order')->get()
                ->map(fn (StudioMusicTrack $t) => [
                    'slug' => $t->slug, 'name' => $t->name, 'mood' => $t->mood,
                    'durationSeconds' => $t->duration_seconds, 'bpm' => $t->bpm, 'beatCount' => count($t->beats ?? []),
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
            'creation' => ['enabled' => (bool) config('studio_videos.generation_enabled') && \App\Services\StudioVideo\VideoRenderer::configured()],
        ]]);
    }

    public function validateTimeline(Request $request, TimelineValidator $validator): JsonResponse
    {
        $this->ensureEnabled();
        $mediaIds = $request->input('mediaIds', []);
        abort_unless(is_array($mediaIds) && array_is_list($mediaIds) && count($mediaIds) <= 500, 422, 'mediaIds must be a list.');

        return response()->json(['data' => $validator->validate(
            $request->input('timeline'),
            array_values(array_filter($mediaIds, 'is_string')),
        )]);
    }

    private function ensureEnabled(): void
    {
        abort_unless(config('studio_videos.enabled'), 404);
    }
}
