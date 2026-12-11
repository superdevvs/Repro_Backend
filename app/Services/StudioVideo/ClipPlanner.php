<?php

namespace App\Services\StudioVideo;

use App\Models\StudioVideoEffectPreset;
use App\Models\StudioWorkspace;

/**
 * Works out which timeline clips need an AI clip (an effect, AI Motion or a link to the next photo)
 * and gives each a fingerprint of everything that changes the generated pixels. Same fingerprint,
 * same file: text, music, transition and length edits never pay for a clip twice.
 */
class ClipPlanner
{
    public const SCHEMA = 2;

    private const NEGATIVE = 'blurry, distorted architecture, warped lines, people, faces, text artifacts, watermark, low quality';

    private const CAMERA = [
        'locked' => ' The camera is locked off on a tripod and does not move.',
        'push-in' => ' The camera slowly and smoothly pushes in.',
        'free' => '',
    ];

    private const LINK_PROMPT = 'A smooth, slow, steady cinematic camera move through the same home, from the first view to the second. Real estate walkthrough, natural light, no people.';

    /**
     * Specs keyed by fingerprint; start/end are {mediaId, crop} or {mediaId, crop, frame: {key, prompt}}.
     * Each spec carries the video's format: clips are generated in the shape the video shows.
     *
     * @return array<string, array{fingerprint: string, clipIds: list<string>, format: string, start: array, end: ?array, prompt: string, effect: ?string}>
     */
    public function plan(StudioWorkspace $workspace): array
    {
        $timeline = $workspace->config['timeline'] ?? null;
        if (! is_array($timeline)) {
            return [];
        }
        $media = collect($workspace->media ?? [])->keyBy('id');
        $presets = StudioVideoEffectPreset::query()->get()->keyBy('slug');
        $format = isset(SourceFrame::ASPECT[$timeline['format'] ?? null]) ? $timeline['format'] : 'landscape';
        $specs = [];
        foreach ($timeline['variants'] ?? [] as $variant) {
            $clips = array_values($variant['clips'] ?? []);
            foreach ($clips as $i => $clip) {
                $next = $clips[$i + 1] ?? null;
                $spec = $this->spec($clip, ! empty($clip['linkedToNext']) ? $next : null, $presets, $media->all(), $format);
                if (! $spec) {
                    continue;
                }
                $fingerprint = $spec['fingerprint'];
                $specs[$fingerprint] ??= $spec + ['clipIds' => []];
                $specs[$fingerprint]['clipIds'][] = (string) $clip['id'];
            }
        }

        return $specs;
    }

    /** clipId => fingerprint for every clip that has (or will have) an AI clip. */
    public function clipFingerprints(StudioWorkspace $workspace): array
    {
        $map = [];
        foreach ($this->plan($workspace) as $fingerprint => $spec) {
            foreach ($spec['clipIds'] as $clipId) {
                $map[$clipId] = $fingerprint;
            }
        }

        return $map;
    }

    public static function clipPath(StudioWorkspace $workspace, string $fingerprint): string
    {
        return "clips/{$workspace->id}/{$fingerprint}.mp4";
    }

    public static function framePath(StudioWorkspace $workspace, string $key): string
    {
        return "frames/{$workspace->id}/{$key}.jpg";
    }

    /** The provider request payload for a clip, given reachable image URLs. */
    public static function clipPayload(array $spec, string $startUrl, ?string $endUrl): array
    {
        return array_filter([
            'image_url' => $startUrl,
            'tail_image_url' => $endUrl,
            'prompt' => $spec['prompt'],
            'duration' => (string) config('studio_videos.clip_seconds', 5),
            'negative_prompt' => self::NEGATIVE,
        ], fn ($value) => $value !== null);
    }

    private function spec(array $clip, ?array $next, $presets, array $media, string $format): ?array
    {
        $effect = $clip['effect'] ?? null;
        $source = $media[$clip['mediaId']] ?? null;
        if (! $source || ($next && ! isset($media[$next['mediaId']]))) {
            return null;
        }
        $crop = is_array($clip['crop'] ?? null) ? $clip['crop'] : null;
        $start = ['mediaId' => (string) $clip['mediaId'], 'crop' => $crop];
        $end = $next ? ['mediaId' => (string) $next['mediaId'], 'crop' => is_array($next['crop'] ?? null) ? $next['crop'] : null] : null;
        $slug = null;

        if (is_array($effect) && isset($effect['preset'])) {
            $preset = $presets[$effect['preset']] ?? null;
            if (! $preset || $preset->isRenderOnly()) {
                return null;
            }
            $slug = $preset->slug;
            $recipe = $preset->recipe ?? [];
            $prompt = trim(($recipe['motionPrompt'] ?? '').(self::CAMERA[$recipe['camera'] ?? 'free'] ?? ''));
            if (($recipe['startFrame'] ?? 'photo') === 'generated') {
                $start['frame'] = $this->frame($source, (string) $recipe['startFramePrompt'], $format, $crop);
            }
            $endFrame = $recipe['endFrame'] ?? 'none';
            if ($endFrame === 'generated') {
                $end = ['mediaId' => (string) $clip['mediaId'], 'crop' => $crop, 'frame' => $this->frame($source, (string) $recipe['endFramePrompt'], $format, $crop)];
            } elseif ($endFrame === 'photo') {
                $end = ['mediaId' => (string) $clip['mediaId'], 'crop' => $crop];
            }
        } elseif (is_array($effect) && isset($effect['prompt'])) {
            $prompt = trim((string) $effect['prompt']).' Real estate video, natural light, no people.';
        } elseif ($next) {
            $prompt = self::LINK_PROMPT;
        } else {
            return null;
        }

        $identity = fn (array $side) => ['media' => self::identity($media[$side['mediaId']]), 'crop' => $side['crop'] ?? null, 'frame' => $side['frame']['key'] ?? null];
        $fingerprint = hash('sha256', json_encode([
            'schema' => self::SCHEMA, 'model' => config('studio_videos.clip_model'), 'seconds' => (int) config('studio_videos.clip_seconds', 5), 'format' => $format,
            'start' => $identity($start), 'end' => $end ? $identity($end) : null, 'prompt' => $prompt,
        ], JSON_UNESCAPED_SLASHES));

        return ['fingerprint' => $fingerprint, 'format' => $format, 'start' => $start, 'end' => $end, 'prompt' => $prompt, 'effect' => $slug];
    }

    private function frame(array $source, string $prompt, string $format, ?array $crop): array
    {
        return ['key' => hash('sha256', json_encode([
            'model' => config('studio_videos.frame_model'), 'media' => self::identity($source), 'prompt' => $prompt,
            'format' => $format, 'crop' => $crop,
        ], JSON_UNESCAPED_SLASHES)), 'prompt' => $prompt];
    }

    /** The parts of a media item that decide its pixels (not its display name or preview URL). */
    public static function identity(array $item): array
    {
        return array_filter([
            'fileId' => $item['fileId'] ?? null, 'mediaRef' => $item['mediaRef'] ?? null,
            'stackFileIds' => $item['stackFileIds'] ?? null, 'id' => $item['id'] ?? null,
        ], fn ($value) => $value !== null);
    }
}
