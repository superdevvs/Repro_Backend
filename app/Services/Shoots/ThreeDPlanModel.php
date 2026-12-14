<?php

namespace App\Services\Shoots;

use JsonException;

/** Validate the versioned, data-only format before storing or rendering a generated model. */
final class ThreeDPlanModel
{
    public function decode(string $json): ?array
    {
        if (strlen($json) > (int) config('shoot_3d_plans.max_artifact_bytes')) {
            return null;
        }

        try {
            $model = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! $this->record($model, ['schemaVersion', 'sourceType', 'source', 'scale', 'alignmentVerified', 'defaultFloorId', 'warnings', 'floors'])
            || ($model['schemaVersion'] ?? null) !== 1
            || ! in_array($model['sourceType'] ?? null, ['iguide-svg', 'iguide-vector-pdf'], true)
            || ! $this->label($model['source'] ?? null)
            || ($model['alignmentVerified'] ?? null) !== false
            || ! $this->label($model['defaultFloorId'] ?? null, 60)
            || ! $this->list($model['floors'] ?? null, 24, 1)
            || ! $this->list($model['warnings'] ?? null, 24)
            || ! $this->scale($model['scale'] ?? null)) {
            return null;
        }

        foreach ($model['warnings'] as $warning) {
            if (! $this->label($warning, 160)) {
                return null;
            }
        }

        $ids = [];
        foreach ($model['floors'] as $floor) {
            if (! $this->floor($floor) || in_array($floor['id'], $ids, true)) {
                return null;
            }
            $ids[] = $floor['id'];
        }

        return in_array($model['defaultFloorId'], $ids, true) ? $model : null;
    }

    private function scale(mixed $scale): bool
    {
        return $this->record($scale, ['unit', 'method']) && ($scale['unit'] ?? null) === 'meters'
            && $this->label($scale['method'] ?? null);
    }

    private function floor(mixed $floor): bool
    {
        if (! $this->record($floor, ['id', 'order', 'name', 'areaSqft', 'areaSource', 'belowGrade', 'heightMeters', 'heightEstimated',
            'heightSource', 'wallSolids', 'walls', 'rooms', 'openings', 'labels', 'details'])
            || ! $this->label($floor['id'] ?? null, 60) || ! $this->label($floor['name'] ?? null)
            || ! is_int($floor['order'] ?? null) || abs($floor['order']) > 100
            || ! is_bool($floor['belowGrade'] ?? null) || ! is_bool($floor['heightEstimated'] ?? null)
            || ! $this->label($floor['heightSource'] ?? null)
            || ! $this->number($floor['heightMeters'] ?? null, 1, 12)
            || (isset($floor['areaSqft']) && ! $this->number($floor['areaSqft'], 0, 1_000_000))
            || (isset($floor['areaSource']) && ! $this->label($floor['areaSource']))) {
            return false;
        }

        $budget = 200_000;
        $collections = ['wallSolids', 'walls', 'rooms', 'openings', 'labels', 'details'];
        foreach ($collections as $kind) {
            if (! $this->list($floor[$kind] ?? null, 40_000, $kind === 'wallSolids' ? 1 : 0)) {
                return false;
            }
            foreach ($floor[$kind] as $item) {
                if (! $this->item($kind, $item, $budget)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function item(string $kind, mixed $item, int &$budget): bool
    {
        return match ($kind) {
            'wallSolids' => $this->solid($item, $budget),
            'walls' => $this->record($item, ['a', 'b']) && $this->segment($item, $budget),
            'rooms' => $this->record($item, ['name', 'category', 'polygon', 'id'])
                && $this->label($item['name'] ?? null) && $this->path($item['polygon'] ?? null, 3, $budget)
                && (! isset($item['category']) || $this->label($item['category']))
                && (! isset($item['id']) || is_int($item['id'])),
            'openings' => $this->record($item, ['kind', 'a', 'b', 'footprint', 'id'])
                && in_array($item['kind'] ?? null, ['door', 'window'], true) && $this->segment($item, $budget)
                && (! isset($item['footprint']) || $this->path($item['footprint'], 3, $budget))
                && (! isset($item['id']) || is_int($item['id'])),
            'labels' => $this->record($item, ['name', 'point', 'dimensions'])
                && $this->label($item['name'] ?? null) && $this->point($item['point'] ?? null, $budget)
                && (! isset($item['dimensions']) || $this->label($item['dimensions'])),
            'details' => $this->record($item, ['kind', 'points', 'closed']) && is_bool($item['closed'] ?? null)
                && in_array($item['kind'] ?? null, ['stair', 'fixture', 'furniture', 'object-line', 'cosmetic-line'], true)
                && $this->path($item['points'] ?? null, 2, $budget),
            default => false,
        };
    }

    private function solid(mixed $item, int &$budget): bool
    {
        if (! $this->record($item, ['outer', 'holes']) || ! $this->path($item['outer'] ?? null, 3, $budget)
            || ! $this->list($item['holes'] ?? null, 5000)) {
            return false;
        }

        foreach ($item['holes'] as $hole) {
            if (! $this->path($hole, 3, $budget)) {
                return false;
            }
        }

        return true;
    }

    private function segment(array $item, int &$budget): bool
    {
        return $this->point($item['a'] ?? null, $budget) && $this->point($item['b'] ?? null, $budget) && $item['a'] !== $item['b'];
    }

    private function path(mixed $points, int $min, int &$budget): bool
    {
        if (! $this->list($points, $budget, $min)) {
            return false;
        }

        foreach ($points as $point) {
            if (! $this->point($point, $budget)) {
                return false;
            }
        }

        return true;
    }

    private function point(mixed $point, int &$budget): bool
    {
        return --$budget >= 0 && $this->list($point, 2, 2)
            && $this->number($point[0], -10_000, 10_000) && $this->number($point[1], -10_000, 10_000);
    }

    private function list(mixed $values, int $max, int $min = 0): bool
    {
        return is_array($values) && array_is_list($values) && count($values) >= $min && count($values) <= $max;
    }

    private function record(mixed $value, array $keys): bool
    {
        return is_array($value) && ! array_is_list($value) && ! array_diff(array_keys($value), $keys);
    }

    private function label(mixed $value, int $max = 128): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max
            && ! preg_match('/[\x00-\x1F\x7F<>]/', $value);
    }

    private function number(mixed $value, int $min, int $max): bool
    {
        return (is_int($value) || is_float($value)) && is_finite($value) && $value >= $min && $value <= $max;
    }
}
