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
        5 => 'Alligator',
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
