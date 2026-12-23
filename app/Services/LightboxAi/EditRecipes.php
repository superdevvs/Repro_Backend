<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use App\Models\LightboxAiEdit;
use App\Services\Studio\HolidayWeather;
use Intervention\Image\ImageManager;

final class EditRecipes
{
    public const FLARE = 'openai/gpt-image-2.5/flare/edit';
    public const NANO_21 = 'google/nano-banana-2.1/edit';
    public const DECLUTTER = 'lightbox-declutter-v3';

    private const DECLUTTER_PROMPT = <<<'PROMPT'
Edit Image 1, the original listing photograph. Image 2 identifies the loose items to remove with magenta outlines. An outline indicates a target, not the contour of a physical object or a boundary in the lighting. Remove only the selected items.

Reconstruct the surfaces revealed behind each item. Follow the visible evidence on the same surface: continue wall planes, tile and grout lines, trim, tub rims, texture and grain in their original perspective. Keep actual corners and architectural edges crisp. First identify fixed hardware protruding from behind the selected item, including towel rails, bars, brackets and hooks. Keep every visible endpoint and mount in its original position, color and thickness, even when enclosed by the selection. Where the two visible ends of the same rail line up across the removed item, reconnect them behind it in perspective. Where there is no such evidence, do not invent hardware. Preserve a curtain's fixed rod, separate wall-mounted rails and unselected window coverings.

Use the existing light sources to infer how each exposed surface would be lit with the item gone. Remove that item's cast shadow, reflection and reflected color spill, including on adjacent walls, glossy tile or a tub just outside the outline where visible. Match the light gradient and specular highlights of the neighboring material. Do not leave a cutout silhouette, hard patch edge, repeated texture or a flat painted-over area. Retain shadows and reflections cast by objects still present.

Keep the camera, crop, exposure, white balance, built-in features and unselected objects as photographed. Outside the target, change only its own local lighting effects. Deliver one clean photograph without selection marks.
PROMPT;

    /** Fingerprints of the privately supplied source photographs used in the approved comparison. */
    public const REFERENCES = [
        'twilight' => 'fd2dac983e12befd602592e736c23adaf8b9b7526d121a3efc7973a7a9331ffa',
        'golden-interior' => 'bffe3333d44f2f0d1bb1483f7e479bc67934f8b14448320089f22620eaface1e',
        'golden-exterior' => '80cd447144195885fb996e7355d9c3f5792a567f23dbdff9de2fdcb7f36f595a',
        'green-grass' => '29d09231babfed7ebab9a88cae80469010dfdfd769b4fad32d4dc761fb014c61',
    ];

    public static function referencePath(string $name): string
    {
        return 'lightbox-reference-v2-'.$name.'-'.self::REFERENCES[$name].'.jpg';
    }

    public static function referencesReady(string $tool, ?string $scene = null): bool
    {
        $names = match ($tool) {
            'twilight', 'green-grass' => [$tool],
            'golden-hour' => match ($scene) {
                'interior' => ['golden-interior'],
                'exterior' => ['golden-exterior'],
                default => ['golden-interior', 'golden-exterior'],
            },
            default => [],
        };
        foreach ($names as $name) {
            if (! EditFiles::disk()->exists(self::referencePath($name))) return false;
        }
        return true;
    }

    public static function model(LightboxAiEdit $edit): string
    {
        return match ($edit->tool) {
            'twilight', 'green-grass' => self::FLARE,
            'golden-hour' => match ($edit->options['source_scene'] ?? null) {
                'interior' => self::FLARE,
                'exterior' => self::NANO_21,
                default => throw new EnhancementInputException('The room or exterior could not be identified for Golden hour.'),
            },
            'declutter', 'holiday' => EditGeneration::NANO,
            'extend-vertically' => EditGeneration::OUTPAINT,
            default => throw new EnhancementInputException('This photo edit is currently unavailable.'),
        };
    }

    public static function payload(LightboxAiEdit $edit, string $source, string $model): array
    {
        $source = EditFiles::jpeg($source, $edit->tool === 'golden-hour' ? 3504 : 3072);
        $input = self::data($source);
        if ($edit->tool === 'holiday') {
            return ['image_urls' => [$input], 'prompt' => HolidayWeather::prompt($edit->options ?? []),
                'num_images' => 1, 'aspect_ratio' => 'auto', 'resolution' => '2K', 'output_format' => 'png', 'limit_generations' => true];
        }
        if ($edit->tool === 'declutter') {
            $regions = $edit->options['regions'] ?? [];
            if (! $regions) throw new EnhancementInputException('Select the loose items to remove first.');
            $prompt = $edit->recipe_version === self::DECLUTTER ? self::DECLUTTER_PROMPT :
                'Edit Image 1. Image 2 is a copy showing each user-selected region with a magenta outline. Within those regions, remove the selected loose, movable clutter and fill each vacated surface with its matching original texture, grain, pattern and shadows. Preserve built-in structure, taps, pipes, appliances, shelf supports, counters, trim, mirrors, fixed lighting and intentional decor. Leave every area outside the outlines unchanged. Preserve the framing, lens, colors, grain and exposure of Image 1. Never include outlines, labels, graphics or marks in the output.';
            return ['image_urls' => [$input, self::data(self::markRegions($source, $regions))], 'prompt' => $prompt,
                'num_images' => 1, 'aspect_ratio' => 'auto', 'resolution' => '2K', 'output_format' => 'png', 'limit_generations' => true];
        }

        $interior = ($edit->options['source_scene'] ?? null) === 'interior';
        $reference = $edit->tool === 'golden-hour' ? ($interior ? 'golden-interior' : 'golden-exterior') : $edit->tool;
        $path = self::referencePath($reference);
        if (! EditFiles::disk()->exists($path)) throw new EnhancementInputException('The reference photo for this edit is unavailable.');
        $payload = ['image_urls' => [$input, self::data(EditFiles::disk()->get($path))], 'num_images' => 1, 'output_format' => 'png',
            'prompt' => self::prompt($reference)];
        if ($model === self::NANO_21) {
            return $payload + ['resolution' => '4K', 'thinking_level' => 'high', 'aspect_ratio' => 'auto'];
        }
        [$width, $height] = EditFiles::dimensions($source);
        $edge = $interior ? 3504 : 2496;
        $scale = $edge / max($width, $height);
        $size = static fn (int $side) => max(16, (int) round($side * $scale / 16) * 16);
        return $payload + ['image_size' => ['width' => $size($width), 'height' => $size($height)], 'quality' => 'high'];
    }

    private static function prompt(string $reference): string
    {
        if ($reference === 'green-grass') {
            return 'Image 1 is the exact listing photograph to deliver. Make every part of the existing mown lawn visibly, convincingly healthy spring-to-summer green. Image 2 shows only real turf and guides hue, depth and natural midtone variation. Bring yellow, straw-colored and olive grass blades into rich leafy greens, cooler in shade and slightly warmer in sunlight. Retain the photographed blade texture, thin and worn patches, original grass density, cast shadows, light gradients and precise boundaries. Keep all dirt, mulch, fallen leaves, planting beds and shrubs as photographed. Leave the house, sky, trees, pathways, pavement, exposure, camera and crop identical. Do not grow blades across the edges or introduce mowing stripes, a uniformly green carpet, artificial lime or teal. Never transfer geometry, texture patterns or objects from Image 2.';
        }
        $preserve = 'Image 1 is the original property and the exact photograph to deliver. Image 2 is solely the approved lighting, color and photographic exposure reference. Do not borrow objects, geometry, planting, architecture or framing from Image 2. Preserve the original camera position, materials, fixtures, window divisions, doors, building details, trees and ground boundaries. ';
        return $preserve.match ($reference) {
            'twilight' => 'Photograph the original scene ten minutes after sunset. The upper sky is blue-lavender with soft rose and coral clouds toward the true horizon. Keep the house and landscaping readable in cool ambient dusk. Replace all hard sun-cast shadows on the lawn, paths, drive and facade with diffuse open-sky light; retain the real objects, branches, surface textures and soft contact shadows. Ground exposure should sit below the warm windows. Use restrained interior light behind existing glass and existing fixtures only. Preserve original vegetation, season, actual door and shutter divisions, asphalt texture and path seams. No sun disk, daylight foreground or new light fixtures.',
            'golden-exterior' => 'Create moderate, natural late-afternoon directional sunlight from one low sun, favoring the front-right where consistent with the real scene. Shadows extend coherently from the photographed objects in the opposite direction. Keep the sky softly blue and the shaded whites neutral or cool. Warm only the actual sunlit surfaces. Retain highlights, readable facade detail and natural green vegetation. Use only real gaps between branches for subtle shafts. No sunset-orange cast, new trees, fog, starburst, added shadows from invented objects, silhouettes or replacement landscaping.',
            'golden-interior' => 'Create a moderate golden-hour architectural lighting guide for the original room. Use one low sun entering through a real existing exterior window or glazed door; place a coherent gently softened patch of warm light and the shadows of the actual mullions on the real floor. Follow the shape, direction and location of the existing opening. Preserve neutral shaded walls and ceiling, wood grain and legible shadow detail. Protect framing, wall boundaries, grilles, doors, hardware, vents, outlets, decor and furnishings. No added windows, second light grid, new furnishing, mock sun, textured paint, fog, orange cast or clipped highlights.',
        };
    }

    private static function markRegions(string $source, array $regions): string
    {
        $image = imagecreatefromstring(EditFiles::jpeg($source, 1600));
        $width = imagesx($image);
        $height = imagesy($image);
        $stroke = imagecolorallocate($image, 255, 0, 176);
        imagesetthickness($image, max(2, (int) round(max($width, $height) / 400)));
        foreach ($regions as $polygon) {
            if (! is_array($polygon) || count($polygon) < 3) throw new EnhancementInputException('Select a valid area to edit.');
            $points = [];
            foreach ($polygon as $pair) {
                if (! is_array($pair) || count($pair) !== 2 || ! is_numeric($pair[0]) || ! is_numeric($pair[1])
                    || min($pair) < 0 || max($pair) > 1) throw new EnhancementInputException('Select a valid area to edit.');
                $points[] = (int) round($pair[0] * ($width - 1));
                $points[] = (int) round($pair[1] * ($height - 1));
            }
            imagepolygon($image, $points, $stroke);
        }
        return (string) ImageManager::gd()->read($image)->toJpeg(95);
    }

    private static function data(string $jpeg): string
    {
        return 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }
}
