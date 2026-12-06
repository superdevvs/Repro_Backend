<?php

namespace App\Services\Shoots;

use Illuminate\Support\Str;

/** Adapts only the geometry of the reviewed scan for the shared tour viewer. */
class ReviewedThreeDPlan
{
    public const SHOOT_ID = 6044;
    public const FLOORPLAN_ID = 263086;
    public const FLOORPLAN_VERSION = 1;

    private const FEET_TO_METRES = 0.3048;

    public function html(): ?string
    {
        $path = storage_path('app/private/shoots/6044/guest/3d-plan-floor-navigator-mobile.html');
        $html = is_file($path) ? @file_get_contents($path) : false;
        $sha256 = config('shoot_guest_3d_plan.sha256');

        return $html !== false && is_string($sha256) && hash_equals($sha256, hash('sha256', $html))
            ? $html : null;
    }

    public function model(string $html): ?array
    {
        if (! preg_match('~<script\b[^>]*\bid=["\x27]model-data["\x27][^>]*>(.*?)</script\s*>~is', $html, $match)) {
            return null;
        }
        $data = json_decode($match[1], true);
        $input = $data['floors'] ?? null;
        if (! is_array($input) || $input === []) {
            return null;
        }

        $floors = [];
        foreach ($input as $floor) {
            $walls = array_map(fn (array $wall): array => [
                'outer' => $wall[0], 'holes' => array_slice($wall, 1),
            ], $floor['solid'] ?? []);
            if ($walls === []) {
                return null;
            }
            $rooms = [];
            $labels = [];
            foreach ($floor['rooms'] ?? [] as $room) {
                $name = Str::limit(trim($room['name'] ?? ''), 70, '');
                $rooms[] = ['name' => $name, 'polygon' => $room['poly'],
                    'category' => in_array('outdoor', $room['cls'] ?? [], true) ? 'outdoor' : 'room'];
                if ($name !== '' && isset($room['labelAt'])) {
                    $labels[] = ['name' => $name, 'point' => $room['labelAt'],
                        'dimensions' => is_string($room['dims'] ?? null) ? Str::limit($room['dims'], 40, '') : null];
                }
            }
            $details = [];
            foreach (['lines' => false, 'counters' => false, 'railings' => false, 'fireplaces' => true, 'halfwalls' => true] as $key => $closed) {
                foreach ($floor[$key] ?? [] as $points) {
                    $details[] = ['kind' => 'fixture', 'points' => $points, 'closed' => $closed];
                }
            }
            foreach ($floor['furniture'] ?? [] as $item) {
                $details[] = ['kind' => ! empty($item['fixture']) ? 'fixture' : 'furniture', 'points' => $item['poly'], 'closed' => true];
            }
            $openings = [];
            foreach ($floor['openings'] ?? [] as $opening) {
                if (! in_array($opening['kind'], ['door', 'window'], true)) {
                    continue;
                }
                [$x, $y] = $opening['c'];
                [$dx, $dy] = $opening['dir'];
                $width = $opening['w'] / 2;
                $depth = $opening['d'] / 2;
                $a = [$x - $dx * $width, $y - $dy * $width];
                $b = [$x + $dx * $width, $y + $dy * $width];
                $record = [
                    'kind' => $opening['kind'],
                    'a' => $a, 'b' => $b,
                    'footprint' => [
                        [$a[0] + $dy * $depth, $a[1] - $dx * $depth],
                        [$b[0] + $dy * $depth, $b[1] - $dx * $depth],
                        [$b[0] - $dy * $depth, $b[1] + $dx * $depth],
                        [$a[0] - $dy * $depth, $a[1] + $dx * $depth],
                    ],
                ];
                $sill = $opening['csv']['Elevation[ft]'] ?? null;
                $height = $opening['csv']['Height[ft]'] ?? null;
                if (is_numeric($sill) && is_numeric($height) && $height > 0 && $sill >= 0) {
                    $record['sillMeters'] = $sill * self::FEET_TO_METRES;
                    $record['heightMeters'] = $height * self::FEET_TO_METRES;
                }
                $openings[] = $record;
            }
            $floors[] = [
                'id' => (string) $floor['key'],
                'name' => $floor['name'],
                'heightMeters' => $floor['hFt'] * self::FEET_TO_METRES,
                'heightEstimated' => false,
                'areaSqft' => $floor['pdfArea'] ?? null,
                'wallSolids' => $walls,
                'rooms' => $rooms,
                'labels' => $labels,
                'details' => $details,
                'openings' => $openings,
            ];
        }

        return ['sourceType' => 'iguide-reviewed', 'defaultFloorId' => '1', 'floors' => $floors];
    }
}
