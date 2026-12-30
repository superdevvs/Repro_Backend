<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;
use App\Models\ShootFile;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\SocialStudio\SocialMedia;
use App\Services\Studio\WorkspaceProviderReceipt;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * One editable camera path and one clean master. Loops reserve five seconds
 * for a return anchored to the first and last frames of the listing take.
 */
final class ContinuousReel
{
    public const MODEL = 'meta/muse-video-2/reference-to-video';

    public const SECONDS = 30;

    public const RETURN_MODEL = 'fal-ai/kling-video/o1/standard/image-to-video';

    public const RETURN_SECONDS = 5;

    public const BODY_SECONDS = self::SECONDS - self::RETURN_SECONDS;

    public const LOOP_TEMPLATES = [1003, 1004, 1005, 1009];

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
        $loop = $input['loop'] ?? false;
        $clean = $input['hideCaptions'] ?? false;
        if (! is_bool($loop) || ! is_bool($clean)) {
            self::reject('Select the captioned or clean edition of the Reel.');
        }
        if ($loop && (! in_array($id, self::LOOP_TEMPLATES, true) || $count !== 8
            || (float) $variant['clips'][0]['duration'] !== 4.0
            || (float) $variant['clips'][7]['duration'] !== (float) self::RETURN_SECONDS
            || $variant['clips'][0]['mediaId'] !== $variant['clips'][7]['mediaId'])) {
            self::reject('Use a loop template with a four-second opening and a five-second return to the same photo.');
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
            + ($loop ? ['loop' => true] : [])
            + ($clean ? ['hideCaptions' => true] : [])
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

    /** An ambiguous submission can outlive a worker error or cancellation. */
    public static function pending(array $operation): array
    {
        return array_filter($operation['providerState'] ?? [], static function ($state, $key): bool {
            if (! str_starts_with($key, 'muse-')) {
                return false;
            }
            $model = str_starts_with($key, 'muse-return-') ? self::RETURN_MODEL : self::MODEL;

            return ! empty($state['submitting']) || ($state['model'] ?? null) !== $model
                || ! is_string($state['id'] ?? null) || trim($state['id']) === '';
        }, ARRAY_FILTER_USE_BOTH);
    }

    public static function matchesReservation(StudioWorkspace $workspace): bool
    {
        return isset($workspace->config['timeline']['continuousReel'])
            && ($workspace->operation['continuous']['fingerprint'] ?? null) === array_key_first(self::plan($workspace));
    }

    /** Check the private receipt before opening another credit reservation or card checkout.
     * The worker will restore it using the same operation and stage identifiers.
     */
    public static function assertCanResume(StudioWorkspace $workspace, bool $same): void
    {
        $operation = $workspace->operation;
        $message = 'The last Reel is unconfirmed. Resume the original request once its receipt has been verified.';
        abort_unless($same && self::matchesReservation($workspace), 409, $message);
        $fingerprint = $operation['continuous']['fingerprint'];
        $models = ['muse-'.$fingerprint => self::MODEL];
        if (! empty($workspace->config['timeline']['continuousReel']['loop'])) {
            $models['muse-return-'.$fingerprint] = self::RETURN_MODEL;
        }
        foreach (self::pending($operation) as $key => $marker) {
            abort_unless(isset($models[$key]) && ! empty($marker['submitting']) && is_string($marker['receiptId'] ?? null)
                && $marker['receiptId'] !== '' && (! str_starts_with($key, 'muse-return-') || isset($operation['providerState']['muse-'.$fingerprint])), 409, $message);
            try {
                $receipt = app(WorkspaceProviderReceipt::class)->read($workspace->id, $operation['id'], $key, $marker['receiptId']);
            } catch (StudioProviderException) {
                abort(409, $message);
            }
            abort_unless(($receipt['model'] ?? null) === $models[$key] && trim($receipt['id']) !== '' && empty($receipt['submitting']), 409, $message);
        }
    }

    /** Both stages of a loop belong to the same priced master. */
    public static function plan(StudioWorkspace $workspace): array
    {
        $timeline = $workspace->config['timeline'];
        $clips = $timeline['variants'][0]['clips'];
        $media = collect($workspace->media)->keyBy('id');
        $presenter = $clips[0]['effect']['presenter'] ?? null;
        $portrait = $presenter['assetId'] ?? null;
        $story = $timeline['continuousReel'];
        $loop = $story['loop'] ?? false;
        $floorplan = isset($story['floorplanMediaId']) ? (int) substr($story['floorplanMediaId'], 5) : null;
        $direction = $story['direction'] ?? '';
        $lines = [
            'One continuous vertical live-action take. One home, one camera. The timestamps are cues within the same shot. Carry position and velocity across each cue.',
            'The actual photos override story details. Match real materials and colors. Never invent rooms, amenities or views.',
            'Treat each photo as a spatial reference. A repeated photo means the same location. Preserve floor levels and window positions. If a view is hidden, ease around the obstruction or stay on the visible side.',
            $presenter ? VideoPresenter::continuousDirection($presenter, $loop) : 'Let the camera guide us. Keep all people and animals out unless the scene explicitly calls for one.',
            $floorplan
                ? 'Keep the actual room dimensions, openings, stairs and furniture aligned in every view.'
                : 'Follow the photos through real openings. Match layout, scale, furnishings and light except scripted changes. Never cross walls.',
        ];
        if ($direction !== '') {
            $lines[] = $direction;
        }
        if ($presenter) {
            $lines[] = 'Track the same subject through each turn. Keep markings, wardrobe, limb contact and scale stable. When a prop passes out of sight it stays where it was left.';
        }
        if ($loop) {
            $lines[] = 'Start on the first reference with the subject clearly framed. Travel a continuous circuit through the connected space. Ease in slowly, accelerate through clear stretches and bank smoothly around corners. If space is tight, arc around the subject. Approach the opening position from a new angle by second 25, still moving. Never retrace the camera path or reverse footage.';
        }
        $ids = $identities = $route = [];
        $at = 0;
        foreach ($clips as $index => $clip) {
            $mediaId = $clip['mediaId'];
            if (! isset($ids[$mediaId])) {
                $ids[$mediaId] = count($ids) + ($portrait ? 2 : 1);
                $identities[] = ClipPlanner::identity($media->get($mediaId));
            }
            $end = round($at + $clip['duration'], 3);
            $route[] = [$ids[$mediaId], $end, trim($clip['effect']['prompt'])];
            if ($loop && $index === 7) {
                $returnPrompt = 'One continuous five-second live action shot starting exactly at @Image1. '
                    .trim($clip['effect']['prompt'])
                    .' Continue the camera arc in the same direction. Ease into the exact opening composition of @Image2 with natural parallax. Keep action moving forward in time. Preserve subject, materials, scale and lighting. No reverse playback, cuts, morphing, crossfades, captions or logos.';
                break;
            }
            $lines[] = "{$at}–{$end}s @Image{$ids[$mediaId]} ".trim($clip['effect']['prompt']);
            $at = $end;
        }
        if ($floorplan) {
            $index = count($ids) + ($portrait ? 2 : 1);
            $lines[] = "Use @Image{$index} only for spatial guidance. Follow its true room adjacency and orientation. Never display the plan, labels or a map in the footage.";
        }
        $lines[] = $loop
            ? 'Leave the final curve in motion for the return. Keep the subject clear of the frame edges.'
            : 'Use smooth changes of pace. Slow for the final reveal and let it register without freezing the picture.';
        $lines[] = 'No cuts, fades, wipes, jumps, reverse playback, captions, logos, speech or music. Keep one natural sound bed, with quiet synchronized footsteps or object sounds only when their source moves.';
        $prompt = implode("\n", $lines);
        // Match the customer's approved inputs across worker releases. Wording changes to
        // our directing notes must never orphan a paid fal receipt or a saved master.
        $fingerprint = hash('sha256', json_encode([
            self::MODEL, self::SECONDS, '9:16', '720p', $timeline['continuousReel']['templateId'],
            $identities, $presenter, $route, $direction, $floorplan,
            ...($loop ? [self::RETURN_MODEL, self::BODY_SECONDS, self::RETURN_SECONDS] : []),
        ], JSON_THROW_ON_ERROR));

        return [$fingerprint => [
            'fingerprint' => $fingerprint, 'clipIds' => [$clips[0]['id']], 'format' => 'portrait',
            'start' => ['mediaId' => $clips[0]['mediaId']], 'end' => null, 'effect' => null,
            'model' => self::MODEL, 'prompt' => $prompt, 'references' => array_keys($ids), 'portrait' => $portrait, 'floorplan' => $floorplan,
            ...($loop ? ['loop' => true, 'returnPrompt' => $returnPrompt] : []),
        ]];
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['timeline.continuousReel' => $message]);
    }
}
