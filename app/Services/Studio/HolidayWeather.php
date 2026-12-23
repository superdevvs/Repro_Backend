<?php

namespace App\Services\Studio;

use App\Models\Setting;
use App\Support\LockedWrite;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** One seasonal window and one deterministic edit recipe for Listing Studio and the photo lightbox. */
final class HolidayWeather
{
    public const DEFAULTS = ['snow' => 'light', 'decorations' => 'medium', 'style' => 'classic'];

    private const SNOW = [
        'none' => 'Remove outdoor snow, slush, ice and frost from the ground, plants and buildings. Continue the texture and color of adjacent exposed shingles, grass, mulch and paving into the cleared areas. Keep dormant vegetation natural. Leave already clear surfaces untouched.',
        'light' => 'Reduce heavy snow or add a trace to bare surfaces. Leave scattered thin patches in shaded grass, along planting edges and on the upper sides of branches. Most grass and roof texture must remain visible. No continuous white blanket or snowbanks.',
        'natural' => 'Show freshly settled snow, a soft shallow layer on exposed lawn and roof planes with fine ridges on upper branches. Follow the contours of the terrain, vary depth under trees and taper at edges. Retain texture in the whites and soft reflected color in shaded snow.',
    ];

    private const DECORATIONS = [
        'off' => 'Adjust weather only. Leave all existing decor and lighting untouched. Add no decorations.',
        'minimal' => 'Add exactly one quiet Christmas accent. Choose a hand-tied evergreen wreath about a third of the width of the visible front door. If unsuitable, choose one short garland on an existing rail or mantel instead. Use one small ribbon accent. Leave everything else bare of new decor, including lights.',
        'medium' => 'Create one coordinated Christmas focal area. Pair a tailored wreath with one gently draped evergreen garland, small matching bows and sparse warm-white pin lights. Follow the existing entry trim or rail, or a mantel indoors. Leave the rest of the facade, garden and room unchanged.',
        'maximum' => 'Create a festive, generously layered Christmas display. Anchor it with a full wreath and lush garlands with repeated ribbons and small ornament clusters. Trace existing eaves and rails with a single precise strand of warm-white bulbs. Carry the same accents to a few nearby shrubs. Indoors, use only existing mantels or rails. Keep open space between accents so the property remains the focus.',
    ];

    private const STYLES = [
        'classic' => 'Deep green fir, cranberry velvet ribbon and restrained brushed brass.',
        'champagne' => 'Silver fir, ivory satin ribbon, soft pearl and champagne gold with fine metallic highlights.',
        'nordic' => 'Nordic spruce, natural linen ribbon, pale birch and matte white star motifs.',
        'woodland' => 'Rustic cedar, woven flax ribbon, small pinecones and dried orange slices.',
        'jewel' => 'Emerald foliage, burgundy velvet ribbon, sapphire glass and fine antique gold trim.',
    ];

    private const SCULPTURES = [
        'classic' => 'a snowman with a simple scarf and a smaller snowman beside it',
        'champagne' => 'a graceful resting deer and a smaller curled fawn',
        'nordic' => 'a pair of sculpted fir trees of unequal height with crisp tiered branches',
        'woodland' => 'a sitting fox with a curled tail and a smaller woodland hare',
        'jewel' => 'two carved gift boxes of different sizes with gently folded bows sculpted in relief',
    ];

    /** Exclusive cutoff for new requests. Never consult the clock when resuming an accepted job. */
    public static function availableUntil(): ?CarbonImmutable
    {
        $until = self::windowEndsAt();

        return $until && ! self::paused() ? $until : null;
    }

    public static function windowEndsAt(): ?CarbonImmutable
    {
        $start = self::date(config('listing-studio.holiday.starts_on'));
        $end = self::date(config('listing-studio.holiday.ends_on'))?->addDay();
        $now = CarbonImmutable::now();

        return $start && $end && $now->gte($start) && $now->lt($end) ? $end : null;
    }

    private static function pauseKey(): string
    {
        return 'marketing.holiday.paused.'.config('listing-studio.holiday.starts_on');
    }

    public static function paused(): bool
    {
        // Catalog, scene and quote checks share one lookup per HTTP request.
        $key = self::pauseKey();
        $attributes = request()->attributes;
        if (! $attributes->has($key)) {
            $attributes->set($key, Setting::where('key', $key)->value('value') === '1');
        }

        return (bool) $attributes->get($key);
    }

    public static function setPaused(bool $paused, int $actorId): void
    {
        $key = self::pauseKey();
        LockedWrite::run(fn () => Setting::upsert([[
            'key' => $key, 'type' => 'boolean', 'value' => $paused ? '1' : '0',
            'description' => 'Christmas weather availability last changed by staff account '.$actorId,
        ]], ['key'], ['value', 'type', 'description', 'updated_at']), 'marketing.holiday');
        request()->attributes->set($key, $paused);
    }

    public static function hasLaunched(): bool
    {
        return self::date(config('listing-studio.holiday.starts_on'))?->lte(now()) ?? false;
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::createMidnightDate((int) $parts[1], (int) $parts[2], (int) $parts[3], 'America/New_York');
    }

    public static function options(array $input, string $field = 'options'): array
    {
        $output = [];
        foreach (['santa', 'video'] as $flag) {
            if (array_key_exists($flag, $input) && ! is_bool($input[$flag])) {
                throw ValidationException::withMessages([$field => 'Choose whether to include Santa or video.']);
            }
            if (! empty($input[$flag])) {
                $output[$flag] = true;
            }
            unset($input[$flag]);
        }
        // Santa always includes motion. Equivalent requests share the same reservation.
        if (isset($output['santa'])) {
            unset($output['video']);
        }
        $options = array_replace(self::DEFAULTS, $input);
        foreach ($options as $key => $value) {
            $choices = match ($key) {
                'snow' => self::SNOW,
                'decorations' => self::DECORATIONS,
                'style' => self::STYLES,
                default => [],
            };
            if (! is_string($value) || ! isset($choices[$value])) {
                throw ValidationException::withMessages([$field => 'Choose a supported snow level, Christmas decoration amount and style.']);
            }
        }

        // Unused palettes must not create additional preview reservations.
        if ($options['decorations'] === 'off') {
            $options['style'] = self::DEFAULTS['style'];
        }

        return $options + $output;
    }

    public static function includesVideo(array $options): bool
    {
        return ($options['santa'] ?? false) === true || ($options['video'] ?? false) === true;
    }

    public static function motionPrompt(array $options = []): string
    {
        $options = self::options($options);
        $shot = 'One uninterrupted five-second real estate shot starting exactly on the supplied frame. Locked tripod, unchanged lens and exposure. Hold the property, roof silhouette, window grid, porch, paths, signs and all permanent objects perfectly still. Keep the exact snow cover, decoration count, placement, colors and time of day.';
        if ($options['santa'] ?? false) {
            return $shot.' Follow the ONE Santa and sleigh already in frame. Continue only the action suggested by their position. If low over a clear forecourt, ease forward and down onto the runners, settle gently with a small suspension bounce, then hold. If the gift is already airborne, the sleigh flies on while its single parcel descends gently on the existing parachute. Move the parcel vertically down the same clear side of the frame and away from the roof. Keep its apparent size almost constant throughout. No movement toward the lens. Reach open ground by four seconds and settle, or keep it aloft if there is no clear landing spot. Never land on a building. Otherwise glide across open sky above the roof. Follow the original heading and exit fully by the last frame. Keep the reindeer in formation with natural leg cycles, taut reins and a slight trailing scarf movement. Respect foreground occlusion, scale and contact shadows. Never cross through a solid surface or hide the home. No cuts or duplicate figures.';
        }

        $motion = match ($options['decorations']) {
            'maximum' => 'A soft breeze stirs ribbon ends and evergreen tips. Warm bulbs shimmer very gently in sequence. Keep every carved snow sculpture motionless and sharply detailed.',
            'medium' => 'Ease a small ripple through the garland tips and bows. Let the existing warm bulbs glimmer subtly, keeping natural brightness.',
            'minimal' => 'Animate just the loose ribbon tip and nearby leaves in a soft breeze. Keep the single accent anchored.',
            'off' => 'Use only slight motion in existing outdoor branches, clouds or reflections. Leave the property untouched.',
        };

        return $shot.' '.$motion.' Keep motion natural, quiet and continuous. No new people, figures, parcels, props or weather. End on a composed, steady frame.';
    }

    public static function motionNegativePrompt(array $options = []): string
    {
        return 'camera movement, zoom, cuts, timelapse, warping, morphing buildings, bending roof lines, changing doors or windows, relighting, flicker, added text, logo, duplicate objects, falling snow, snow accumulation, melting, floating architecture, motion blur on house, animation of sculptures, '.
            (($options['santa'] ?? false) ? 'duplicate Santa, extra sleigh, disconnected reins, extra limbs, collisions, clipped antlers, vanishing gifts, enlarging parcels, ballooning parachute, landing on a roof' : 'Santa, sleigh, reindeer, new people, new decorations');
    }

    public static function prompt(array $input): string
    {
        $options = self::options($input);

        $level = $options['decorations'];
        $style = $options['style'];
        $santa = $options['santa'] ?? false;
        $directions = [
            'Retouch this real estate photograph in place. Preserve the exact property, framing, lens perspective, camera angle and image proportions. Change only outdoor snow cover and the requested temporary decorations'.($santa ? ' plus one visiting Santa in a sleigh.' : '.'),
            self::SNOW[$options['snow']],
            'Keep paths, driveways, steps and sheltered surfaces clear. No airborne flakes, haze or indoor snow. For an interior photo, confine weather to the real view through existing glass and preserve reflections.',
            $santa && $level === 'off' ? 'Keep all existing decorations and lights as they are. Add no decor to the property.' : self::DECORATIONS[$level],
        ];
        if ($level !== 'off') {
            $directions[] = 'Use these materials only within the chosen accents. '.self::STYLES[$style];
            $directions[] = 'Fit greenery to visible supports with believable weight, drape and contact shadows. Keep windows, hardware, signage and house numbers legible and entrances fully usable. Skip placements that lack a suitable surface.';
        }
        if (in_array($level, ['medium', 'maximum'], true)) {
            $directions[] = 'Match the original exposure. Show tiny light points by day and gentle local glow at dusk, without changing the ambient light or clipping highlights.';
        }
        if ($level === 'maximum') {
            $directions[] = 'Include hand-carved snow sculptures depicting '.self::SCULPTURES[$style].'. Use matte packed snow with fine grain, subtle tool marks and softly shaded contours, never living figures or plastic props.';
            $directions[] = 'Place this compact group on a visible level patch of the property beside the entry, clear of paths, vehicles and plantings. Keep it below waist height at the correct distance and perspective. Match the direction and softness of existing shadows. Use one figure if space is tight. Omit only if no safe outdoor ground is visible.';
            $directions[] = match ($options['snow']) {
                'none' => 'The sculptures are the only snow. Give them neat, self-contained bases on clear ground, with no loose snow, white halo or icy patches around them.',
                'light' => 'Rest the sculptures on the sparse dusting, keeping nearby grass visible. Do not build up a snow mound.',
                'natural' => 'Nest each base slightly into the fresh snow with a shallow compression line and a soft contact shadow for separation.',
            };
        }
        if ($santa) {
            $directions[] = 'Compose one small outdoor vignette of a traditional Santa Claus with a white beard, red wool coat and fur trim riding a wooden sleigh drawn by a pair of reindeer. Choose exactly ONE moment from the visible space in this photograph. Leave room ahead for motion.';
            $directions[] = 'If there is a wide unobstructed foreground lawn or forecourt, show the runners just above the ground approaching a gentle landing to one side of the entrance. Otherwise, if both open sky and a clear delivery spot are visible, show the sleigh passing above the roof with one small wrapped gift suspended beneath on a tiny fabric parachute above that spot. For a tight, aerial or obstructed view, use a distant flyover entirely within a clear gap in the sky, high enough to separate from the roofline. Keep all figures outdoors and frame them through existing glass for an interior view. Never invent sky or an opening.';
            $directions[] = 'Keep the team together, anatomically plausible, facing into the frame, with two continuous reins. Match lens scale, focus, sun direction, shadow softness and atmospheric depth. Keep clear of architecture, signs, vehicles, walkways, trees and sculptures. No added snow trail, captions, duplicate Santa or other people.';
        }
        $directions[] = 'Preserve every roofline, opening, fixture, finish, landscape boundary, tree, furnishing, vehicle and neighboring building. Keep the sky, time of day, white balance, focus and grain unchanged. No remodel, new structures, '.($santa ? '' : 'added people, ').'text or graphics. Return one photorealistic listing photo.';

        return implode(' ', $directions);
    }
}
