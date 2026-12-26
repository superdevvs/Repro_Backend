<?php

namespace App\Services\StudioVideo;

use App\Exceptions\StudioProviderException;

/** Inspect the same downscaled frames used for decode and freeze checks. No second video pass. */
final class ContinuousReelMotion
{
    public static function check(string $metadata): void
    {
        $scores = self::values($metadata, 'scene_score');
        $change = self::values($metadata, 'signalstats.YDIF');
        $brightness = self::values($metadata, 'signalstats.YAVG');
        if (count($scores) < 600 || count($scores) !== count($change) || count($scores) !== count($brightness)) {
            throw new StudioProviderException('The full Reel could not be checked. The take was held for review.');
        }
        if (str_contains($metadata, 'lavfi.freezedetect.freeze_start') || self::cuts($scores, $change, $brightness)) {
            throw new StudioProviderException('A possible camera cut or frozen section was detected. Review the route before ordering another take.');
        }
    }

    private static function values(string $metadata, string $field): array
    {
        preg_match_all('/^lavfi\.'.preg_quote($field, '/').'=([0-9.eE+-]+)/m', $metadata, $matches);

        return array_map('floatval', $matches[1]);
    }

    /** @return list<int> zero-based frame numbers with an abrupt change in scene structure */
    public static function cuts(array $scores, array $change, array $brightness): array
    {
        $hits = [];
        $count = count($scores);
        foreach ($scores as $i => $score) {
            if ($score >= 0.60) {
                $hits[] = $i;

                continue;
            }
            // Frame one often spikes because the first frame has no prior motion. Smaller changes
            // need evidence on both sides, including an isolated peak above the two adjacent steps.
            $delta = $change[$i];
            if ($i < 2 || $i >= $count - 2 || $score < 0.08 || $delta < 10
                || $delta <= 1.6 * (0.6 + max($change[$i - 1], $change[$i + 1]))) {
                continue;
            }
            // A light switching on can score like a cut. When almost every pixel moves in the
            // same direction, the change in mean luma explains the absolute frame difference.
            if (abs($brightness[$i] - $brightness[$i - 1]) >= 0.95 * $delta) {
                continue;
            }
            $local = [];
            for ($j = max(1, $i - 5); $j <= min($count - 1, $i + 5); $j++) {
                if ($j !== $i) {
                    $local[] = $change[$j];
                }
            }
            sort($local, SORT_NUMERIC);
            $mid = intdiv(count($local), 2);
            $median = ($local[$mid] + $local[intdiv(count($local) - 1, 2)]) / 2;
            $ratio = $delta / (0.6 + $median);
            // A strong jump can still be distinct in a fast-moving shot with a high baseline.
            if ($ratio > 2.6 || ($delta >= 28 && $score >= 0.18 && $ratio > 1.9)) {
                $hits[] = $i;
            }
        }

        return $hits;
    }
}
