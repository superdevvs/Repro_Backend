<?php

namespace App\Services\StudioVideo;

use Illuminate\Validation\ValidationException;

/**
 * Draw a new, unlabeled schematic. Only the positions of long, intersecting wall
 * runs survive. Source pixels, metadata, room names and logos are never composited.
 * An ambiguous scan stays unavailable. The customer confirms the diagram and places each marker.
 */
final class ReelFloorplanDiagram
{
    public function draw(string $bytes): string
    {
        $size = @getimagesizefromstring($bytes);
        if (! $size || ! in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || min($size[0], $size[1]) < 220 || $size[0] * $size[1] > 24000000) {
            $this->unsupported();
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            $this->unsupported();
        }
        $image = SourceFrame::upright($image, $bytes);
        $scale = min(1, 1024 / max(imagesx($image), imagesy($image)));
        $width = (int) round(imagesx($image) * $scale);
        $height = (int) round(imagesy($image) * $scale);
        $short = min($width, $height);
        if ($short < 200) {
            $this->unsupported();
        }
        $scan = imagecreatetruecolor($width, $height);
        imagefill($scan, 0, 0, 0xFFFFFF);
        imagecopyresampled($scan, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        imagedestroy($image);

        $rows = array_fill(0, $height, str_repeat('0', $width));
        $cols = array_fill(0, $width, str_repeat('0', $height));
        $ink = 0;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($scan, $x, $y);
                $luma = ($rgb >> 16) + 2 * (($rgb >> 8) & 255) + ($rgb & 255);
                if ($luma < 480) {
                    $rows[$y][$x] = $cols[$x][$y] = '1';
                    $ink++;
                }
            }
        }
        imagedestroy($scan);
        if ($ink < $width * $height * 0.004 || $ink > $width * $height * 0.3) {
            $this->unsupported();
        }

        $minimum = max(20, (int) round(max($width, $height) * 0.045));
        $horizontal = $this->runs($rows, $minimum);
        $vertical = $this->runs($cols, $minimum);
        $tolerance = max(3, (int) round($short * 0.01));
        $across = $down = [];
        foreach ($horizontal as $i => [$y, $left, $right]) {
            foreach ($vertical as $j => [$x, $top, $bottom]) {
                if ($x >= $left - $tolerance && $x <= $right + $tolerance
                    && $y >= $top - $tolerance && $y <= $bottom + $tolerance) {
                    $across[$i] = $horizontal[$i];
                    $down[$j] = $vertical[$j];
                }
            }
        }
        $this->assertSpan($down, $width);
        $this->assertSpan($across, $height);
        $out = imagecreatetruecolor($width, $height);
        imagefill($out, 0, 0, 0xFFFFFF);
        imagesetthickness($out, max(2, (int) round($short / 125)));
        foreach ($across as [$y, $left, $right]) {
            imageline($out, $left, $y, $right, $y, 0x182D42);
        }
        foreach ($down as [$x, $top, $bottom]) {
            imageline($out, $x, $top, $x, $bottom, 0x182D42);
        }

        ob_start();
        imagepng($out);
        $png = ob_get_clean();
        imagedestroy($out);

        return $png;
    }

    /** Collapse neighboring runs with aligned ends into a single wall centerline. */
    private function runs(array $rows, int $minimum): array
    {
        $segments = $previous = [];
        foreach ($rows as $axis => $row) {
            preg_match_all('/1{'.$minimum.',}/', $row, $matches, PREG_OFFSET_CAPTURE);
            $current = [];
            foreach ($matches[0] as [$string, $start]) {
                $end = $start + strlen($string) - 1;
                foreach ($previous as $index) {
                    if (abs($segments[$index][1] - $start) <= 3 && abs($segments[$index][2] - $end) <= 3) {
                        $segments[$index][3] = $axis;
                        $current[] = $index;

                        continue 2;
                    }
                }
                if (count($segments) >= 400) {
                    $this->unsupported();
                }
                $current[] = count($segments);
                $segments[] = [$axis, $start, $end, $axis];
            }
            $previous = $current;
        }
        $lines = [];
        foreach ($segments as [$first, $start, $end, $last]) {
            if ($last - $first < count($rows) * 0.035) {
                $lines[] = [(int) round(($first + $last) / 2), $start, $end];
            }
        }

        return $lines;
    }

    private function assertSpan(array $lines, int $dimension): void
    {
        $axes = array_column($lines, 0);
        $bands = array_unique(array_map(fn ($axis) => (int) round($axis / ($dimension * 0.025)), $axes));
        if (count($bands) < 3 || count($bands) > 32 || max($axes) - min($axes) < $dimension * 0.35) {
            $this->unsupported();
        }
    }

    private function unsupported(): never
    {
        throw ValidationException::withMessages(['floorplan' => 'A clear wall diagram could not be extracted. Choose a clearer plan or continue without a map.']);
    }
}
