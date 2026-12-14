<?php

namespace App\Services\StudioVideo;

use App\Models\StudioMusicTrack;
use App\Models\StudioVideoEffectPreset;
use Illuminate\Validation\ValidationException;

/**
 * Validates and normalises a video editor timeline (schema version 2).
 * Rendering trusts only the normalised output: unknown keys are dropped.
 */
final class TimelineValidator
{
    public const VERSION = 2;

    private array $errors = [];

    /** @var array<string, StudioVideoEffectPreset> */
    private array $effects = [];

    /** @var array<string, true> */
    private array $tracks = [];

    /**
     * @param  list<string>  $mediaIds  media the workspace may use
     * @param  list<string>  $uploadIds  audio uploads stored for this workspace
     */
    public function validate(mixed $timeline, array $mediaIds, array $uploadIds = []): array
    {
        $this->errors = [];
        $this->effects = StudioVideoEffectPreset::query()->where('enabled', true)->get()->keyBy('slug')->all();
        $this->tracks = StudioMusicTrack::query()->where('enabled', true)->pluck('slug')->flip()->map(fn () => true)->all();
        $limits = config('studio_videos.limits');

        if (! is_array($timeline)) {
            throw ValidationException::withMessages(['timeline' => 'The timeline must be an object.']);
        }
        $out = [
            'version' => self::VERSION,
            'format' => $this->oneOf($timeline, 'format', config('studio_videos.formats'), 'landscape'),
            'branding' => $this->oneOf($timeline, 'branding', config('studio_videos.branding'), 'unbranded'),
            'resolution' => $this->oneOf($timeline, 'resolution', config('studio_videos.resolutions'), '1080p'),
            'framing' => $this->oneOf($timeline, 'framing', ClipPlanner::FRAMINGS, 'full'),
            'variants' => [],
        ];
        $variants = $timeline['variants'] ?? null;
        if (! is_array($variants) || ! array_is_list($variants) || $variants === [] || count($variants) > $limits['variants']) {
            $this->fail('variants', "Provide between 1 and {$limits['variants']} videos.");
            $variants = [];
        }
        foreach ($variants as $i => $variant) {
            $out['variants'][] = $this->variant(is_array($variant) ? $variant : [], "variants.$i", $mediaIds, $uploadIds, $limits);
        }
        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        return $out;
    }

    private function variant(array $v, string $path, array $mediaIds, array $uploadIds, array $limits): array
    {
        $clips = is_array($v['clips'] ?? null) && array_is_list($v['clips']) ? $v['clips'] : [];
        if ($clips === [] || count($clips) > $limits['clips']) {
            $this->fail("$path.clips", "Add between 1 and {$limits['clips']} clips.");
        }
        $ids = [];
        $outClips = [];
        foreach ($clips as $c => $clip) {
            $clip = is_array($clip) ? $clip : [];
            $p = "$path.clips.$c";
            $id = $this->id($clip['id'] ?? null, "$p.id");
            if (isset($ids[$id])) {
                $this->fail("$p.id", 'Clip ids must be unique.');
            }
            $ids[$id] = true;
            $mediaId = (string) ($clip['mediaId'] ?? '');
            if (! in_array($mediaId, $mediaIds, true)) {
                $this->fail("$p.mediaId", 'Choose a photo from this project.');
            }
            $effect = $this->effect($clip['effect'] ?? null, "$p.effect", $limits);
            $linked = (bool) ($clip['linkedToNext'] ?? false);
            if ($linked && $c === count($clips) - 1) {
                $this->fail("$p.linkedToNext", 'The last clip has no next photo to link to.');
            }
            if ($linked && isset($effect['preset']) && $this->effects[$effect['preset']]->blocksLinking()) {
                $this->fail("$p.linkedToNext", 'Remove this effect before linking the next photo as the last frame.');
            }
            $outClips[] = [
                'id' => $id, 'mediaId' => $mediaId,
                'duration' => $this->number($clip['duration'] ?? 3, "$p.duration", ...array_values($limits['clip_seconds'])),
                'crop' => $this->crop($clip['crop'] ?? null, "$p.crop"),
                'effect' => $effect, 'linkedToNext' => $linked,
            ];
        }
        $total = array_sum(array_column($outClips, 'duration'));
        if ($outClips !== [] && ($total < $limits['total_seconds']['min'] || $total > $limits['total_seconds']['max'])) {
            $this->fail("$path.clips", "The video must run between {$limits['total_seconds']['min']} and {$limits['total_seconds']['max']} seconds.");
        }

        return [
            'name' => mb_substr(trim((string) ($v['name'] ?? '')), 0, 60),
            'clips' => $outClips,
            'transitions' => $this->transitions($v['transitions'] ?? [], "$path.transitions", $ids, $outClips, $limits),
            'text' => $this->texts($v['text'] ?? [], "$path.text", $total, $limits),
            'audio' => $this->audio($v['audio'] ?? null, "$path.audio", $uploadIds),
        ];
    }

    private function effect(mixed $effect, string $p, array $limits): ?array
    {
        if ($effect === null) {
            return null;
        }
        if (! is_array($effect)) {
            $this->fail($p, 'Choose an effect or remove it.');

            return null;
        }
        if (isset($effect['preset'])) {
            $slug = (string) $effect['preset'];
            if (! isset($this->effects[$slug])) {
                $this->fail("$p.preset", 'This effect is not available.');

                return null;
            }

            $style = $effect['style'] ?? null;
            if ($style === null) {
                return ['preset' => $slug];
            }
            if (! is_string($style) || ! isset(($this->effects[$slug]->recipe['styles'] ?? [])[$style])) {
                $this->fail("$p.style", 'This effect does not have that style.');

                return ['preset' => $slug];
            }

            return ['preset' => $slug, 'style' => $style];
        }
        $prompt = trim((string) ($effect['prompt'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > $limits['motion_prompt_chars']) {
            $this->fail("$p.prompt", "Describe the motion in 1 to {$limits['motion_prompt_chars']} characters.");

            return null;
        }

        return ['prompt' => $prompt];
    }

    private function transitions(mixed $list, string $p, array $ids, array $clips, array $limits): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            $this->fail($p, 'Transitions must be a list.');

            return [];
        }
        $last = $clips === [] ? null : $clips[count($clips) - 1]['id'];
        $linked = array_column(array_filter($clips, fn ($c) => $c['linkedToNext']), 'id');
        $seen = [];
        $out = [];
        foreach ($list as $i => $t) {
            $t = is_array($t) ? $t : [];
            $after = (string) ($t['afterClipId'] ?? '');
            if (! isset($ids[$after]) || $after === $last || isset($seen[$after])) {
                $this->fail("$p.$i.afterClipId", 'Each transition must sit between two clips, once.');

                continue;
            }
            $seen[$after] = true;
            // A linked pair is one continuous generated shot, so its seam is always a hard cut.
            $type = in_array($after, $linked, true) ? 'cut' : $this->oneOf($t, 'type', config('studio_videos.transitions'), 'dissolve', "$p.$i.type");
            $out[] = ['afterClipId' => $after, 'type' => $type,
                'duration' => $type === 'cut' ? 0.0 : $this->number($t['duration'] ?? 0.6, "$p.$i.duration", ...array_values($limits['transition_seconds']))];
        }

        return $out;
    }

    private function texts(mixed $list, string $p, float $total, array $limits): array
    {
        if (! is_array($list) || ! array_is_list($list) || count($list) > $limits['text_items']) {
            $this->fail($p, "Use at most {$limits['text_items']} text items.");

            return [];
        }
        $out = [];
        foreach ($list as $i => $t) {
            $t = is_array($t) ? $t : [];
            $content = trim((string) ($t['content'] ?? ''));
            if ($content === '' || mb_strlen($content) > $limits['text_chars']) {
                $this->fail("$p.$i.content", "Text must be 1 to {$limits['text_chars']} characters.");
            }
            $start = $this->number($t['start'] ?? 0, "$p.$i.start", 0, max(0, $total));
            $duration = $this->number($t['duration'] ?? 3, "$p.$i.duration", 0.5, max(0.5, $total));
            if ($start + $duration > $total + 0.001) {
                $this->fail("$p.$i.duration", 'Text must end before the video ends.');
            }
            $out[] = [
                'id' => $this->id($t['id'] ?? null, "$p.$i.id"), 'content' => $content, 'start' => $start, 'duration' => $duration,
                'style' => $this->oneOf($t, 'style', config('studio_videos.text_styles'), 'kinetic-rise', "$p.$i.style"),
                'position' => $this->oneOf($t, 'position', config('studio_videos.text_positions'), 'bottom', "$p.$i.position"),
            ];
        }

        return $out;
    }

    private function audio(mixed $a, string $p, array $uploadIds): ?array
    {
        if ($a === null) {
            return null;
        }
        $a = is_array($a) ? $a : [];
        $track = isset($a['trackId']) ? (string) $a['trackId'] : null;
        $upload = isset($a['uploadId']) ? (string) $a['uploadId'] : null;
        if (($track === null) === ($upload === null)) {
            $this->fail($p, 'Choose one music track or one uploaded file.');
        } elseif ($track !== null && ! isset($this->tracks[$track])) {
            $this->fail("$p.trackId", 'This music track is not available.');
        } elseif ($upload !== null && ! in_array($upload, $uploadIds, true)) {
            $this->fail("$p.uploadId", 'Upload this audio to the project first.');
        }

        return [
            'trackId' => $track, 'uploadId' => $upload,
            'volume' => $this->number($a['volume'] ?? 0.8, "$p.volume", 0, 1),
            'fadeIn' => (bool) ($a['fadeIn'] ?? true), 'fadeOut' => (bool) ($a['fadeOut'] ?? true),
            'beatSync' => (bool) ($a['beatSync'] ?? true),
        ];
    }

    private function crop(mixed $crop, string $p): ?array
    {
        if ($crop === null) {
            return null;
        }
        $keys = ['x', 'y', 'width', 'height'];
        if (! is_array($crop) || array_diff($keys, array_keys($crop)) !== []) {
            $this->fail($p, 'The crop needs x, y, width and height.');

            return null;
        }
        $c = [];
        foreach ($keys as $k) {
            $c[$k] = $this->number($crop[$k], "$p.$k", 0, 1);
        }
        if ($c['width'] < 0.1 || $c['height'] < 0.1 || $c['x'] + $c['width'] > 1.0001 || $c['y'] + $c['height'] > 1.0001) {
            $this->fail($p, 'The crop must stay inside the photo.');
        }

        return $c;
    }

    private function oneOf(array $source, string $key, array $allowed, string $default, ?string $path = null): string
    {
        $value = $source[$key] ?? $default;
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            $this->fail($path ?? $key, 'Choose one of: '.implode(', ', $allowed).'.');

            return $default;
        }

        return $value;
    }

    private function number(mixed $value, string $p, float $min, float $max): float
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            $this->fail($p, 'Enter a number.');

            return $min;
        }
        $n = round((float) $value, 3);
        if ($n < $min || $n > $max) {
            $this->fail($p, "Enter a value from $min to $max.");
        }

        return $n;
    }

    private function id(mixed $id, string $p): string
    {
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) {
            $this->fail($p, 'Use a short letter, number, dash or underscore id.');

            return '';
        }

        return $id;
    }

    private function fail(string $path, string $message): void
    {
        $this->errors[$path] ??= $message;
    }
}
