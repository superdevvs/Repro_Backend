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
