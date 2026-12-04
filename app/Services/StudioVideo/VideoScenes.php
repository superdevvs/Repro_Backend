<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;
use App\Models\StudioVideoEffectPreset;
use App\Models\StudioWorkspace;
use App\Services\Shoots\WalkthroughPhotoClassifier;
use App\Services\Studio\WorkspaceMediaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Intervention\Image\ImageManager;

/**
 * What each project photo shows (front exterior, kitchen, bedroom...), using the walkthrough
 * photo classifier. Results are cached by photo identity, so each photo is classified once.
 * Used to keep exterior-only effects off interiors (and the reverse) and to order Pick for me.
 */
class VideoScenes
{
    public const EXTERIOR = ['front_exterior', 'front_approach', 'aerial', 'supporting_aerial', 'rear_exterior', 'yard', 'patio', 'other_exterior'];

    private const CACHE_DAYS = 60;

    public function __construct(private WalkthroughPhotoClassifier $classifier, private WorkspaceMediaService $media) {}

    public function configured(): bool
    {
        return $this->classifier->isConfigured();
    }

    /**
     * @param  list<string>|null  $mediaIds  limit to these photos
     * @return array<string, array{scene: string, place: ?string, confidence: string}>
     */
    public function forWorkspace(StudioWorkspace $workspace, ?array $mediaIds = null, bool $classifyMissing = true): array
    {
        $photos = collect($workspace->media ?? [])->filter(fn ($item) => ($item['kind'] ?? 'image') !== 'video'
            && ($mediaIds === null || in_array($item['id'], $mediaIds, true)))->values();
        $scenes = $missing = [];
        foreach ($photos as $index => $item) {
            $cached = Cache::get($this->key($item));
            if (is_array($cached)) {
                $scenes[$item['id']] = $cached;
            } else {
                $missing[$index] = $item;
            }
        }
        if (! $missing || ! $classifyMissing || ! $this->configured()) {
            return $scenes;
        }
        $thumbnails = [];
        foreach ($missing as $index => $item) {
            try {
                $thumbnails[$index] = (string) ImageManager::gd()->read($this->media->bytes($item))->orient()->scaleDown(width: 640, height: 640)->toJpeg(80);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        if (! $thumbnails) {
            return $scenes;
        }
        foreach ($this->classifier->classify($thumbnails) as $index => $label) {
            $item = $missing[$index] ?? null;
            if (! $item || ! is_string($label['scene'] ?? null)) {
                continue;
            }
            $scene = $label['scene'];
            $value = ['scene' => $scene, 'confidence' => (string) ($label['confidence'] ?? 'low'),
                'place' => $scene === 'unknown' ? null : (in_array($scene, self::EXTERIOR, true) ? 'exterior' : 'interior')];
            Cache::put($this->key($item), $value, now()->addDays(self::CACHE_DAYS));
            $scenes[$item['id']] = $value;
        }

        return $scenes;
    }

    /**
     * Refuse effects that need the other kind of shot (an exterior reveal on a kitchen photo).
     * Unclassified or low-confidence photos are allowed: this guards obvious mistakes only.
     */
    public function assertEffectsFit(StudioWorkspace $workspace): void
    {
        $uses = [];
        foreach ($workspace->config['timeline']['variants'] ?? [] as $v => $variant) {
            foreach (array_values($variant['clips'] ?? []) as $c => $clip) {
                if (isset($clip['effect']['preset'])) {
                    $uses[] = ['variant' => $v, 'number' => $c + 1, 'mediaId' => (string) $clip['mediaId'], 'preset' => (string) $clip['effect']['preset']];
                }
            }
        }
        $presets = StudioVideoEffectPreset::query()->whereIn('slug', array_unique(array_column($uses, 'preset')))->get()->keyBy('slug');
        $limited = array_values(array_filter($uses, fn ($use) => ! in_array('any', $presets[$use['preset']]?->scene_types ?? ['any'], true)));
        if (! $limited) {
            return;
        }
        try {
            $scenes = $this->forWorkspace($workspace, array_values(array_unique(array_column($limited, 'mediaId'))));
        } catch (StudioProviderException $exception) {
            report($exception);

            return;
        }
        $variants = count($workspace->config['timeline']['variants'] ?? []);
        foreach ($limited as $use) {
            $scene = $scenes[$use['mediaId']] ?? null;
            $preset = $presets[$use['preset']];
            if (! $scene || $scene['place'] === null || $scene['confidence'] === 'low' || $preset->allowsScene($scene['place'])) {
                continue;
            }
            $where = ($variants > 1 ? 'Video '.($use['variant'] + 1).', ' : '').'clip '.$use['number'];
            $needs = in_array('exterior', $preset->scene_types ?? [], true) ? 'an outside photo of the home' : 'a photo of a room inside';
            throw ValidationException::withMessages(['workspace' => "{$preset->name} needs {$needs}, but {$where} looks like ".($scene['place'] === 'exterior' ? 'an outside shot' : 'a room inside').'. Choose another effect or photo.']);
        }
    }

    private function key(array $item): string
    {
        return 'studio-video-scene:'.$this->classifier->cacheVersion().':'.hash('sha256', json_encode(ClipPlanner::identity($item), JSON_UNESCAPED_SLASHES));
    }
}
