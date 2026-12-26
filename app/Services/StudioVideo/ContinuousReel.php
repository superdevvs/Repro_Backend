<?php

namespace App\Services\StudioVideo;

use App\Models\ShootFile;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\SocialStudio\SocialMedia;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The customer edits timed scenes. fal receives ONE camera path and the ordered
 * photographs for that path. Captions never get baked into the reusable master.
 */
final class ContinuousReel
{
    public const MODEL = 'meta/muse-video-2/reference-to-video';

    public const SECONDS = 30;

    public const PLAN_TEMPLATES = [
        1105, 1109, 1110, 1111, 1112, 1114, 1115, 1116, 1117,
        1130, 1131, 1133, 1135, 1136, 1139, 1140, 1142, 1145, 1147,
    ];

    public static function known(int $id): bool
    {
        // The editor maps legacy recipe IDs 0–11 to 1089–1098 and 1199–1200.
        // Only these stable API IDs belong in a saved order or provider receipt.
        return $id >= 1001 && $id <= 1200;
    }

    public static function available(): bool
    {
        return config('studio_videos.enabled') && config('studio_videos.generation_enabled')
            && config('studio_videos.continuous_reels') && filled(config('services.fal.key'))
            && filled(config('services.openai.api_key')) && extension_loaded('gd')
            && self::executable(config('studio.ffmpeg_path', 'ffmpeg'))
            && self::executable(config('studio.ffprobe_path', 'ffprobe'))
            && ContinuousReelFiles::ready();
    }

    private static function executable(?string $name): bool
    {
        if (! $name) {
            return false;
        }

        // ExecutableFinder only searches PATH for bare commands. Production pins
        // both media binaries by absolute path outside the default shell PATH.
        return strpbrk($name, '/\\') === false
            ? (new ExecutableFinder)->find($name) !== null
            : is_file($name) && is_executable($name);
    }

    /** Validate against the already normalized editor clips. Never accept provider payloads or media URLs. */
    public static function validate(mixed $input, array $timeline): array
    {
        $id = $input['templateId'] ?? null;
        $title = $input['title'] ?? null;
        $beats = $input['beats'] ?? null;
        if (! is_int($id) || ! self::known($id) || ! is_string($title) || trim($title) === '' || mb_strlen($title) > 120) {
            self::reject('Choose a Reel template and a title of up to 120 characters.');
        }
        $direction = $input['direction'] ?? '';
        if (! is_string($direction) || mb_strlen($direction) > 500 || ! self::plainDirection($direction)) {
            self::reject('Use plain visual direction of up to 500 characters without image tags or links.');
        }
        $plan = $input['floorplanMediaId'] ?? null;
        $requiresPlan = in_array($id, self::PLAN_TEMPLATES, true);
        if (($requiresPlan && (! is_string($plan) || ! preg_match('/^file:[1-9][0-9]{0,17}$/D', $plan)))
            || (! $requiresPlan && $plan !== null)) {
            self::reject('Choose the matching shoot floorplan for this architectural tour.');
        }
        $count = is_array($beats) ? count($beats) : 0;
        $variant = $timeline['variants'][0] ?? [];
        if (count($timeline['variants']) !== 1 || $timeline['format'] !== 'portrait'
            || $timeline['branding'] !== 'unbranded' || $timeline['resolution'] !== '720p'
            || $variant['name'] !== 'Reel takes' || $variant['text'] || $variant['audio']
            || $variant['transitions'] || isset($variant['look'])) {
            self::reject('Order one vertical 720p take. Add titles, music and transitions in the Reel editor.');
        }
        if (! in_array($count, [6, 8], true) || ! array_is_list($beats) || count($variant['clips']) !== $count) {
            self::reject('This story needs six or eight timed scenes and a reference photo for each scene.');
        }
        $presenter = $variant['clips'][0]['effect']['presenter'] ?? null;
        $result = [];
        $milliseconds = 0;
        foreach ($variant['clips'] as $i => $clip) {
            $beat = $beats[$i];
            $seconds = $beat['seconds'] ?? null;
            $caption = $beat['caption'] ?? '';
            if (! is_string($caption) || mb_strlen($caption) > 120
                || (! is_float($seconds) && ! is_int($seconds))
                || ! is_finite($seconds) || abs($seconds - $clip['duration']) > 0.000001) {
                self::reject('Match each scene duration to its take and keep captions within 120 characters.');
            }
            if ($clip['crop'] || $clip['linkedToNext'] || ! isset($clip['effect']['prompt'])
                || ($clip['effect']['presenter'] ?? null) !== $presenter
                || ! self::plainDirection($clip['effect']['prompt']) || $clip['mediaId'] === $plan) {
                self::reject('Use one consistent host and plain camera directions. Studio adds the photo references in order.');
            }
            $milliseconds += (int) round($seconds * 1000);
            $result[] = ['seconds' => $clip['duration'], 'caption' => $caption];
        }
        if ($milliseconds !== self::SECONDS * 1000) {
            self::reject('The complete Reel must last exactly 30 seconds.');
        }

        return ['templateId' => $id, 'title' => trim($title), 'beats' => $result]
            + (trim($direction) === '' ? [] : ['direction' => trim($direction)])
            + ($plan ? ['floorplanMediaId' => $plan] : []);
    }

    private static function plainDirection(string $text): bool
    {
        return ! preg_match('~@(image|video|audio)\s*\d+|https?://|(?:javascript|data|blob):|[\x00-\x1f]~i', $text);
    }

    /** Run after upload ownership and shoot IDs have been resolved on the server. */
    public static function assertSources(array $timeline, array $media, ?User $viewer = null): void
    {
        $byId = collect($media)->keyBy('id');
        $groups = [];
        foreach ($timeline['variants'][0]['clips'] as $clip) {
            $item = $byId->get($clip['mediaId']);
            if (! $item || (empty($item['shootId']) && empty($item['mediaRef']))) {
                self::reject('Select available photos of one property.');
            }
            $groups[$item['shootId'] ?? 'uploads'] = true;
        }
        if (count($groups) !== 1) {
            self::reject('Use photos from one shoot or upload a complete set for the same home.');
        }
        $files = array_column($media, 'fileId');
        if ($files && ShootFile::whereKey($files)->whereIn('media_type', ['floorplan', 'iguide'])->exists()) {
            self::reject('Choose property photos for the camera path. Add the floorplan separately as spatial guidance.');
        }
        if (isset($timeline['continuousReel']['floorplanMediaId'])) {
            $shootId = (int) array_key_first($groups);
            $fileId = (int) substr($timeline['continuousReel']['floorplanMediaId'], 5);
            if (! $shootId || ! $viewer || in_array($fileId, $files, true)
                || ! isset(app(SocialMedia::class)->reelFloorplans($viewer, $shootId)[$fileId])) {
                self::reject('Choose a verified floorplan and photos from the same released shoot.');
            }
        }
    }

    /** Pin the price basis. A missing cached file must not turn a reuse into a new paid submission. */
    public static function reservation(StudioWorkspace $workspace): array
    {
        $key = array_key_first(self::plan($workspace));

        return ['fingerprint' => $key, 'reuse' => ClipPlanner::hasClip($workspace, $key)];
    }

    /** One spec means one priced AI clip, one receipt and a single signed 30s source. */
    public static function plan(StudioWorkspace $workspace): array
    {
        $timeline = $workspace->config['timeline'];
        $clips = $timeline['variants'][0]['clips'];
        $media = collect($workspace->media)->keyBy('id');
        $presenter = $clips[0]['effect']['presenter'] ?? null;
        $portrait = $presenter['assetId'] ?? null;
        $story = $timeline['continuousReel'];
        $floorplan = isset($story['floorplanMediaId']) ? (int) substr($story['floorplanMediaId'], 5) : null;
        $direction = $story['direction'] ?? '';
        $lines = [
            'One continuous vertical live-action take. One home, one camera.',
            'The actual photos override story details. Match real materials and colors. Never invent rooms, amenities or views.',
            $presenter ? VideoPresenter::continuousDirection($presenter) : 'Let the camera guide us. Keep all people and animals out unless the scene explicitly calls for one.',
            $floorplan
                ? 'Keep the actual room dimensions, openings, stairs and furniture aligned in every view.'
                : 'Follow the photos through real openings. Match layout, scale, furnishings and light except scripted changes. Never cross walls.',
        ];
        if ($direction !== '') {
            $lines[] = $direction;
        }
        $ids = $identities = $route = [];
        $at = 0;
        foreach ($clips as $clip) {
            $mediaId = $clip['mediaId'];
            if (! isset($ids[$mediaId])) {
                $ids[$mediaId] = count($ids) + ($portrait ? 2 : 1);
                $identities[] = ClipPlanner::identity($media->get($mediaId));
            }
            $end = round($at + $clip['duration'], 3);
            $route[] = [$ids[$mediaId], $end, trim($clip['effect']['prompt'])];
            $lines[] = "{$at}–{$end}s @Image{$ids[$mediaId]} ".trim($clip['effect']['prompt']);
            $at = $end;
        }
        if ($floorplan) {
            $index = count($ids) + ($portrait ? 2 : 1);
            $lines[] = "Use @Image{$index} only for spatial guidance. Follow its true room adjacency and orientation. Never display the plan, labels or a map in the footage.";
        }
        $lines[] = 'Carry motion into each beat, then settle. No cuts, fades, wipes, jumps, captions, logos, speech or music. Natural synced sound.';
        $prompt = implode("\n", $lines);
        // Match the customer's approved inputs across worker releases. Wording changes to
        // our directing notes must never orphan a paid fal receipt or a saved master.
        $fingerprint = hash('sha256', json_encode([
            self::MODEL, self::SECONDS, '9:16', '720p', $timeline['continuousReel']['templateId'],
            $identities, $presenter, $route, $direction, $floorplan,
        ], JSON_THROW_ON_ERROR));

        return [$fingerprint => [
            'fingerprint' => $fingerprint, 'clipIds' => [$clips[0]['id']], 'format' => 'portrait',
            'start' => ['mediaId' => $clips[0]['mediaId']], 'end' => null, 'effect' => null,
            'model' => self::MODEL, 'prompt' => $prompt, 'references' => array_keys($ids), 'portrait' => $portrait, 'floorplan' => $floorplan,
        ]];
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['timeline.continuousReel' => $message]);
    }
}
