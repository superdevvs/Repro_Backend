<?php

namespace App\Services\StudioVideo;

use App\Models\StudioVideoEffectPreset;
use App\Models\StudioWorkspace;
use Illuminate\Support\Facades\Storage;

/**
 * Works out which timeline clips need an AI clip (an effect, AI Motion or a link to the next photo)
 * and gives each a fingerprint of everything that changes the generated pixels. Same fingerprint,
 * same file: text, music, transition and length edits never pay for a clip twice.
 */
class ClipPlanner
{
    public const SCHEMA = 2;

    public const FRAMINGS = ['full', 'fill'];

    /** Reels: extend the photo above and below instead of cutting its sides off. */
    public const FIT_PROMPT = 'Zoom out vertically: turn this wide photo into a tall vertical 9:16 photograph of the same scene. '
        .'Keep the whole original photo visible edge to edge across the full width, unchanged, and continue the scene naturally above and below it. '
        .'Outdoors, add more sky above and more ground below, with sky only at the top. Indoors, add more wall and ceiling above and more floor below, with no sky. '
        .'Do not add any new objects, furniture, rugs, plants or people. Photorealistic, seamless, no borders, no text.';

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
        if (isset($timeline['continuousReel'])) {
            return ContinuousReel::plan($workspace);
        }
        $media = collect($workspace->media ?? [])->keyBy('id');
        $presets = StudioVideoEffectPreset::query()->get()->keyBy('slug');
        $format = isset(SourceFrame::ASPECT[$timeline['format'] ?? null]) ? $timeline['format'] : 'landscape';
        // A reel keeps the photo's full width unless the video asks to fill the frame or the clip has its own crop.
        $fit = $format === 'portrait' && ($timeline['framing'] ?? 'full') === 'full';
        $specs = [];
        foreach ($timeline['variants'] ?? [] as $variant) {
            $clips = array_values($variant['clips'] ?? []);
            foreach ($clips as $i => $clip) {
                $next = $clips[$i + 1] ?? null;
                $spec = $this->spec($clip, ! empty($clip['linkedToNext']) ? $next : null, $presets, $media->all(), $format, $fit);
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

    /**
     * Reel clips shown as a plain photo (no effect, no link, no crop of their own) when the reel keeps
     * the full width: clipId => {mediaId, crop, fit}. Their photo is extended like an AI clip's.
     *
     * @return array<string, array{mediaId: string, crop: null, fit: array{key: string, prompt: string}}>
     */
    public function stills(StudioWorkspace $workspace): array
    {
        $timeline = $workspace->config['timeline'] ?? null;
        if (! is_array($timeline) || isset($timeline['continuousReel']) || ($timeline['format'] ?? null) !== 'portrait' || ($timeline['framing'] ?? 'full') !== 'full') {
            return [];
        }
        $media = collect($workspace->media ?? [])->keyBy('id')->all();
        $presets = StudioVideoEffectPreset::query()->get()->keyBy('slug');
        $stills = [];
        foreach ($timeline['variants'] ?? [] as $variant) {
            $clips = array_values($variant['clips'] ?? []);
            foreach ($clips as $i => $clip) {
                if (! empty($clip['effect']) || is_array($clip['crop'] ?? null) || ! isset($media[$clip['mediaId'] ?? ''])
                    || $this->spec($clip, ! empty($clip['linkedToNext']) ? ($clips[$i + 1] ?? null) : null, $presets, $media, 'portrait', true)) {
                    continue;
                }
                $stills[(string) $clip['id']] = self::side($clip, $media, true);
            }
        }

        return $stills;
    }

    /** Full-width frames this video still has to make: every fit key used by an AI clip or a plain photo. */
    public function fitKeys(StudioWorkspace $workspace): array
    {
        $keys = [];
        foreach ($this->plan($workspace) as $spec) {
            foreach ([$spec['start'], $spec['end']] as $side) {
                if (isset($side['fit'])) {
                    $keys[$side['fit']['key']] = true;
                }
            }
        }
        foreach ($this->stills($workspace) as $side) {
            $keys[$side['fit']['key']] = true;
        }

        return array_keys($keys);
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

    /** Quotes, checkout and signed links must agree about reuse without creating directories. */
    public static function hasClip(StudioWorkspace $workspace, string $fingerprint): bool
    {
        $path = self::clipPath($workspace, $fingerprint);
        if (isset($workspace->config['timeline']['continuousReel'])) {
            return ContinuousReelFiles::exists($path);
        }

        return Storage::disk(config('studio_videos.disk', 'studio_videos'))->exists($path);
    }

    public static function clipPath(StudioWorkspace $workspace, string $fingerprint): string
    {
        if (isset($workspace->config['timeline']['continuousReel'])) {
            return ContinuousReelFiles::PREFIX."{$workspace->id}/{$fingerprint}.mp4";
        }

        return "clips/{$workspace->id}/{$fingerprint}.mp4";
    }

    public static function framePath(StudioWorkspace $workspace, string $key): string
    {
        if (isset($workspace->config['timeline']['continuousReel'])) {
            return ContinuousReelFiles::PREFIX."{$workspace->id}/{$key}.jpg";
        }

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
            'negative_prompt' => isset($spec['start']['frame']['presenter'])
                ? 'blurry, distorted architecture, warped lines, identity drift, duplicate subjects, distorted faces, unnatural limbs, text artifacts, watermark, low quality'
                : self::NEGATIVE,
        ], fn ($value) => $value !== null);
    }

    private function spec(array $clip, ?array $next, $presets, array $media, string $format, bool $fit = false): ?array
    {
        $effect = $clip['effect'] ?? null;
        $source = $media[$clip['mediaId']] ?? null;
        if (! $source || ($next && ! isset($media[$next['mediaId']]))) {
            return null;
        }
        $crop = is_array($clip['crop'] ?? null) ? $clip['crop'] : null;
        $side = fn (array $of): array => self::side($of, $media, $fit);
        $start = $side($clip);
        $end = $next ? $side($next) : null;
        $slug = null;

        if (is_array($effect) && isset($effect['preset'])) {
            $preset = $presets[$effect['preset']] ?? null;
            if (! $preset || $preset->isRenderOnly()) {
                return null;
            }
            $slug = $preset->slug;
            $recipe = $preset->recipeFor(isset($effect['style']) ? (string) $effect['style'] : null);
            $prompt = trim(($recipe['motionPrompt'] ?? '').(self::CAMERA[$recipe['camera'] ?? 'free'] ?? ''));
            if (($recipe['startFrame'] ?? 'photo') === 'generated') {
                $start['frame'] = $this->frame($source, (string) $recipe['startFramePrompt'], $format, $crop, $start['fit']['key'] ?? null);
            }
            $endFrame = $recipe['endFrame'] ?? 'none';
            if ($endFrame === 'generated') {
                $end = $side($clip) + ['frame' => $this->frame($source, (string) $recipe['endFramePrompt'], $format, $crop, $start['fit']['key'] ?? null)];
            } elseif ($endFrame === 'photo') {
                $end = $side($clip);
            }
        } elseif (is_array($effect) && isset($effect['prompt'])) {
            $motion = trim((string) $effect['prompt']);
            if (isset($effect['presenter'])) {
                $presenter = $effect['presenter'];
                $direction = VideoPresenter::direction($presenter).' Start this action: '.$motion;
                $frame = $this->frame($source, $direction, $format, $crop, $start['fit']['key'] ?? null);
                // A different portrait must never reuse another person's frame or clip.
                $frame['key'] = hash('sha256', $frame['key'].'|presenter-v1|'.($presenter['assetId'] ?? 'generated'));
                $start['frame'] = $frame + ['presenter' => $presenter];
                $prompt = $motion.' Keep the same subject, appearance and clothing as the first frame throughout. Natural movement. Preserve the property, perspective and lighting.';
            } else {
                $prompt = $motion.' Real estate video, natural light, no people.';
            }
        } elseif ($next) {
            $prompt = self::LINK_PROMPT;
        } else {
            return null;
        }

        $identity = fn (array $side) => ['media' => self::identity($media[$side['mediaId']]), 'crop' => $side['crop'] ?? null, 'frame' => $side['frame']['key'] ?? null] + (isset($side['fit']) ? ['fit' => $side['fit']['key']] : []);
        $fingerprint = hash('sha256', json_encode([
            'schema' => self::SCHEMA, 'model' => config('studio_videos.clip_model'), 'seconds' => (int) config('studio_videos.clip_seconds', 5), 'format' => $format,
            'start' => $identity($start), 'end' => $end ? $identity($end) : null, 'prompt' => $prompt,
        ], JSON_UNESCAPED_SLASHES));

        return ['fingerprint' => $fingerprint, 'format' => $format, 'start' => $start, 'end' => $end, 'prompt' => $prompt, 'effect' => $slug];
    }

    /** One end of a clip: the photo, its crop and, for a full-width reel without a crop, the frame that extends it. */
    private static function side(array $of, array $media, bool $fit): array
    {
        $crop = is_array($of['crop'] ?? null) ? $of['crop'] : null;
        $side = ['mediaId' => (string) $of['mediaId'], 'crop' => $crop];
        if ($fit && ! $crop) {
            $side['fit'] = ['key' => hash('sha256', json_encode([
                'fit' => 1, 'model' => config('studio_videos.frame_model'), 'media' => self::identity($media[$of['mediaId']]), 'prompt' => self::FIT_PROMPT,
            ], JSON_UNESCAPED_SLASHES)), 'prompt' => self::FIT_PROMPT];
        }

        return $side;
    }

    private function frame(array $source, string $prompt, string $format, ?array $crop, ?string $fit = null): array
    {
        return ['key' => hash('sha256', json_encode([
            'model' => config('studio_videos.frame_model'), 'media' => self::identity($source), 'prompt' => $prompt,
            'format' => $format, 'crop' => $crop,
        ] + ($fit ? ['fit' => $fit] : []), JSON_UNESCAPED_SLASHES)), 'prompt' => $prompt];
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
