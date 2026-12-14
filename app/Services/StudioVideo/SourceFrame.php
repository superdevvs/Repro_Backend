<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;

/**
 * The exact frame of a photo that the video shows, cut to the video's shape before any AI clip is
 * generated from it. The video model answers in the shape it is given, so a reel (9:16) gets a
 * native vertical clip at full resolution instead of the middle slice of a landscape one.
 */
class SourceFrame
{
    public const ASPECT = ['landscape' => 16 / 9, 'portrait' => 9 / 16];

    /** Longest side sent to the providers; above what they keep, below what slows uploads. */
    private const LONG_SIDE = 2560;

    /**
     * @param  array{x: float, y: float, width: float, height: float}|null  $crop  the clip's crop,
     *                                                                             as fractions of the frame the video shows
     */
    public static function cut(string $bytes, string $format, ?array $crop = null): string
    {
        $aspect = self::ASPECT[$format] ?? self::ASPECT['landscape'];
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw new StudioProviderException('A photo used in the video could not be read. Replace it or remove it from the timeline.');
        }
        $image = self::upright($image, $bytes);
        [$x, $y, $w, $h] = self::region(imagesx($image), imagesy($image), $aspect, $crop);

        $scale = min(1.0, self::LONG_SIDE / max($w, $h));
        // Even sizes: video encoders refuse odd ones.
        $outW = max(2, (int) (round($w * $scale / 2) * 2));
        $outH = max(2, (int) (round($h * $scale / 2) * 2));
        $out = imagecreatetruecolor($outW, $outH);
        imagecopyresampled($out, $image, 0, 0, $x, $y, $outW, $outH, $w, $h);
        imagedestroy($image);

        ob_start();
        imagejpeg($out, null, 95);
        imagedestroy($out);

        return (string) ob_get_clean();
    }

    /** A photo this much wider than a reel loses its sides when cut to 9:16; it is extended instead. */
    public static function needsExtending(string $bytes): bool
    {
        $size = @getimagesizefromstring($bytes);
        if (! $size) {
            return false;
        }
        [$width, $height] = self::sideways($bytes) ? [$size[1], $size[0]] : [$size[0], $size[1]];

        return $width / max(1, $height) > 0.7;
    }

    /** The whole photo, upright and no larger than the providers keep, for the image model to extend. */
    public static function whole(string $bytes): string
    {
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw new StudioProviderException('A photo used in the video could not be read. Replace it or remove it from the timeline.');
        }
        $image = self::upright($image, $bytes);
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1.0, self::LONG_SIDE / max($w, $h));
        $out = imagecreatetruecolor(max(2, (int) round($w * $scale)), max(2, (int) round($h * $scale)));
        imagecopyresampled($out, $image, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        imagedestroy($image);

        ob_start();
        imagejpeg($out, null, 95);
        imagedestroy($out);

        return (string) ob_get_clean();
    }

    /**
     * How well an extended frame still contains the original photo, edge to edge: the smallest average
     * brightness difference (0 to 255) between the photo and any full-width band of the frame. Small means
     * the photo is in there unchanged; large means the model redrew, zoomed or cut the scene.
     */
    public static function extensionDifference(string $original, string $extended): float
    {
        $photo = @imagecreatefromstring($original);
        $frame = @imagecreatefromstring($extended);
        if (! $photo || ! $frame) {
            return 255.0;
        }
        $photo = self::upright($photo, $original);
        $width = 64;
        $band = max(1, (int) round($width * imagesy($photo) / imagesx($photo)));
        $height = max(1, (int) round($width * imagesy($frame) / imagesx($frame)));
        if ($height < $band) {
            return 255.0;
        }
        $a = self::luma($photo, $width, $band);
        $b = self::luma($frame, $width, $height);
        $count = $width * $band;
        $best = 255.0;
        for ($y = 0; $y <= $height - $band; $y++) {
            $sum = 0;
            $offset = $y * $width;
            for ($i = 0; $i < $count; $i++) {
                $sum += abs($a[$i] - $b[$offset + $i]);
            }
            $best = min($best, $sum / $count);
        }

        return $best;
    }

    /** @return list<int> brightness of the image scaled to the given size, row by row */
    private static function luma(\GdImage $image, int $width, int $height): array
    {
        $small = imagecreatetruecolor($width, $height);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        imagedestroy($image);
        $out = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $out[] = (int) (0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF));
            }
        }
        imagedestroy($small);

        return $out;
    }

    private static function sideways(string $bytes): bool
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return false;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));

        return in_array($exif['Orientation'] ?? 1, [6, 8], true);
    }

    /**
     * The source rectangle [x, y, width, height] in pixels: the centred part of the photo with the
     * video's shape, narrowed to the clip's crop, then trimmed back to the video's shape.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    public static function region(int $width, int $height, float $aspect, ?array $crop = null): array
    {
        [$x, $y, $w, $h] = self::cover(0.0, 0.0, (float) $width, (float) $height, $aspect);
        if ($crop && ($crop['width'] < 0.999 || $crop['height'] < 0.999)) {
            [$x, $y, $w, $h] = self::cover($x + $crop['x'] * $w, $y + $crop['y'] * $h, $crop['width'] * $w, $crop['height'] * $h, $aspect);
        }
        $w = max(2, min($width, (int) round($w)));
        $h = max(2, min($height, (int) round($h)));

        return [max(0, min($width - $w, (int) round($x))), max(0, min($height - $h, (int) round($y))), $w, $h];
    }

    /** The largest centred rectangle of the given shape inside a box. */
    private static function cover(float $x, float $y, float $w, float $h, float $aspect): array
    {
        if ($w / $h > $aspect) {
            $inner = $h * $aspect;

            return [$x + ($w - $inner) / 2, $y, $inner, $h];
        }
        $inner = $w / $aspect;

        return [$x, $y + ($h - $inner) / 2, $w, $inner];
    }

    /** Phones store sideways photos with a rotation note; apply it so the cut matches what people see. */
    private static function upright(\GdImage $image, string $bytes): \GdImage
    {
        if (! function_exists('exif_read_data') || ! str_starts_with($bytes, "\xFF\xD8")) {
            return $image;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $angle = [3 => 180, 6 => -90, 8 => 90][$exif['Orientation'] ?? 1] ?? 0;
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if (! $rotated) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }
}
