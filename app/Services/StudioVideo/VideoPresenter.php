<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Reference images are private Social Studio assets, never client-supplied URLs. */
final class VideoPresenter
{
    private const CAST = [
        1 => 'Male presenter',
        2 => 'Female presenter',
        69 => 'Medieval king',
        3 => 'Golden retriever',
        4 => 'Tabby cat',
        5 => 'Gus, a calm living olive-grey pet crocodile',
        6 => 'Santa',
        7 => 'Zeus',
        8 => 'Italian chef',
        9 => 'Astronaut',
        10 => 'Cowboy',
        11 => 'Stage magician',
        12 => 'Medieval knight',
        13 => 'Private detective',
        49 => 'Penguin',
        50 => 'Giraffe',
        51 => 'Sloth',
        52 => 'Piglet',
        53 => 'Kangaroo',
        54 => 'Magpie',
        55 => 'Otter pair',
        56 => 'Night owl',
        57 => 'Flamingo',
        58 => 'Flying squirrel',
        79 => 'Gentleman thief',
        80 => 'Undercover agent',
        81 => 'Sibling rivals',
        82 => 'Alien pilot',
        83 => 'Noir reporter',
        84 => 'Silent-film star',
        85 => 'Interstellar courier',
        86 => 'Pajama explorer',
        87 => 'Backyard survivalist',
        88 => 'Garden movie star',
        59 => 'Poseidon',
        60 => 'Medusa',
        61 => 'Pocket dragon',
        62 => 'Mermaid',
        63 => 'Hercules',
        64 => 'Vampire',
        65 => 'Garden fairies',
        66 => 'Gentle giant',
        67 => 'Genie',
        68 => 'Phoenix',
        70 => 'Jazz Age flapper',
        71 => 'Victorian lamplighter',
        72 => 'Future archaeologist',
        73 => 'Disco skater',
        74 => 'Sepia carpenter',
        75 => 'Roman emperor',
        76 => '1950s homemaker',
        77 => 'Impressionist painter',
        78 => 'Resident ghost',
    ];

    private const OPTIONS = [
        'wardrobe' => ['As pictured', 'Tailored suit', 'Smart casual', 'Linen', 'Evening wear', 'Outdoor'],
        'delivery' => ['Warm', 'Understated', 'Enthusiastic', 'Playful', 'Dramatic'],
        'age' => ['Adult', 'Young adult', 'Middle aged', 'Older adult'],
        'hair' => ['Natural', 'Short', 'Wavy', 'Curly', 'Long', 'Shaved'],
        'skin' => ['Natural', 'Fair', 'Light', 'Medium', 'Olive', 'Brown', 'Deep'],
        'framing' => ['Waist up', 'Full length', 'Close up'],
    ];

    public static function validate(mixed $value, string $path, ?int $owner): array
    {
        $error = fn (string $message) => throw ValidationException::withMessages([$path => $message]);
        if (! is_array($value) || ! in_array($value['mode'] ?? null, ['character', 'male', 'female', 'portrait'], true)) {
            $error('Choose a presenter type.');
        }
        $mode = $value['mode'];
        $clean = ['mode' => $mode];
        if ($mode === 'character') {
            if (! is_int($value['character'] ?? null) || ! isset(self::CAST[$value['character']])) {
                $error('Choose an available character.');
            }
            $clean['character'] = $value['character'];
        }
        if ($mode === 'portrait') {
            $id = $value['assetId'] ?? null;
            if (($value['consent'] ?? null) !== true || ! is_string($id) || ! $owner || ! self::portraitAvailable($owner, $id)) {
                $error('Choose your own portrait and confirm permission to use it.');
            }
            $clean += ['assetId' => $id, 'consent' => true];
        } elseif (isset($value['assetId'])) {
            $error('Only a photo presenter can reference an upload.');
        }
        foreach (self::OPTIONS as $key => $allowed) {
            if (isset($value[$key]) && ! in_array($value[$key], $allowed, true)) {
                $error("Choose an available presenter {$key}.");
            }
            if (in_array($key, ['age', 'hair', 'skin'], true) && ! in_array($mode, ['male', 'female'], true)) {
                continue;
            }
            $clean[$key] = $value[$key] ?? $allowed[0];
        }

        return $clean;
    }

    private static function portraitAvailable(int $owner, string $id): bool
    {
        if (! Str::isUuid($id) || ! DB::table('social_assets')->where(['client_id' => $owner, 'id' => $id])
            ->whereIn('mime', ['image/jpeg', 'image/png', 'image/webp'])->whereBetween('size', [1, 10485760])->exists()) {
            return false;
        }
        $disk = Storage::disk('social_studio');
        $path = "{$owner}/{$id}";
        $size = $disk->exists($path) ? @getimagesize($disk->path($path)) : false;

        return $size && min($size[0], $size[1]) >= 256 && $size[0] * $size[1] <= 24000000
            && in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true);
    }

    public static function image(int $owner, string $id): string
    {
        if (! self::portraitAvailable($owner, $id)) {
            throw new StudioProviderException('The presenter photo is unavailable. Select it again before generating.');
        }

        return SourceFrame::whole(Storage::disk('social_studio')->get("{$owner}/{$id}"));
    }

    /** Muse receives a portrait only by consent. Sample homes, sample actors and cover art never travel with an order. */
    public static function continuousDirection(array $presenter, bool $loop = false): string
    {
        $subject = match ($presenter['mode']) {
            'portrait' => 'One adult presenter. Use @Image1 for identity only. Match hair, skin, facial proportions and age. Ignore the portrait background.',
            'character' => match ($presenter['character']) {
                3 => $loop ? 'Milo, one honey-gold retriever in a dark leather collar with one brass tag. He keeps the yellow tennis ball in his mouth.'
                    : 'Milo, one honey-gold retriever in a dark teal collar. Moving fur, alert ears, grounded paws.',
                4 => $loop ? 'One green-eyed silver tabby with dark stripes, fine whiskers and a single gently curling tail.'
                    : 'One curious ginger tabby with fine whiskers, amber eyes and a single gently curling striped tail.',
                9 => $loop ? 'One astronaut in a white pressure suit with a sealed reflective gold visor and a compact life-support pack.'
                    : self::CAST[9].'. Natural physical presence, consistent costume, realistic skin and hair.',
                5 => 'Gus, one friendly living pet crocodile. Weathered matte olive-grey scutes, pale textured lower jaw, blinking amber eyes, breathing flanks and one tapered tail. Real weight, four planted feet, mouth relaxed, no accessories or artificial gloss. In water the tail propels him with a side-to-side wave, leaving a V-shaped wake.',
                7 => 'One silver-haired, bearded Zeus. Hold the original dark sky and outfit until the finger snap. Only after the snap may lightning travel through his hand and illuminate the scene.',
                49 => 'One real penguin with close black and white feathers, balanced weight and alternating webbed feet.',
                50 => 'One adult giraffe outside the building. Distinct patch pattern, fine lashes and believable scale relative to the balcony.',
                51 => 'One slow-moving sloth with coarse fur and curved claws securely gripping its support.',
                52 => 'Gerald, one small muddy pink piglet with a damp snout, soft bristles and four short legs.',
                53 => 'One grey kangaroo with proportionate hind feet, balance through her long tail and natural spring to each landing.',
                54 => 'One black-and-white magpie with iridescent plumage and a delicate beak.',
                55 => 'Exactly two real sea otters. Their wet coats part in the water. Keep each distinct from the other.',
                56 => 'One tawny owl with round amber eyes, layered feathers and small alert head turns.',
                57 => 'One living pink flamingo with fine individual feathers, distinct from any inflatable rings. Keep its two long legs anatomically coherent.',
                58 => 'A single flying squirrel with soft grey fur. Its gliding membrane extends between forelegs and hind legs only in flight.',
                59 => 'One weathered sea king with a grey beard and a brass trident. Preserve his clothing and expression.',
                60 => 'One Medusa with small live green snakes as hair. Keep each attached, distinct and moving subtly.',
                61 => 'One palm-sized dragon with textured matte scales, one tail and finely veined folded wings.',
                62 => 'One mermaid with naturally wet hair and one iridescent fish tail moving fluidly in water.',
                65 => 'Exactly two miniature adult gardeners with translucent wings, convincing weight and human proportions.',
                68 => 'One copper phoenix with real layered feathers and warm golden edges. Feathers bend independently in the breeze.',
                default => self::CAST[$presenter['character']].'. Natural physical presence, consistent costume, realistic skin and hair.',
            },
            default => "{$presenter['age']} {$presenter['mode']} real estate presenter, {$presenter['hair']} hair, {$presenter['skin']} skin tone. Natural skin texture, relaxed expression.",
        };
        $wardrobe = $presenter['wardrobe'] === 'As pictured' ? '' : " {$presenter['wardrobe']} wardrobe for human presenters.";
        $framing = $presenter['mode'] === 'character' ? '' : " Prefer {$presenter['framing']} compositions when facing the host.";

        return "{$subject}{$wardrobe}{$framing} {$presenter['delivery']} demeanor. Keep identity, scale and contact shadows. No duplicates or bystanders.";
    }

    public static function direction(array $presenter): string
    {
        $subject = match ($presenter['mode']) {
            'character' => self::CAST[$presenter['character']],
            'portrait' => 'the adult presenter in image two. Match their facial identity, skin tone, age and hair exactly. Image two supplies only identity, never the background',
            default => sprintf('%s %s real estate presenter, %s hair, %s skin tone', $presenter['age'], $presenter['mode'], $presenter['hair'], $presenter['skin']),
        };
        $wardrobe = $presenter['wardrobe'] === 'As pictured' ? 'Keep clothing consistent with the subject.' : $presenter['wardrobe'].' clothing.';

        return "Place {$subject} in the foreground of image one, naturally scaled and lit. {$wardrobe} {$presenter['delivery']} demeanor. {$presenter['framing']} framing. Preserve all architecture and furnishings. No added text or additional bystanders.";
    }
}
