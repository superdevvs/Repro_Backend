<?php

namespace App\Services\Shoots;

class WalkthroughPhotoSorter
{
    private const ROOMS = ['living', 'dining', 'kitchen', 'bedroom', 'bathroom', 'office', 'laundry', 'garage'];

    /**
     * @param  list<int>  $orderedIds  The existing capture or delivery sequence.
     * @param  array<int, array{scene: string, confidence: string, room_match?: array{anchor: int, between: int}}>  $labels
     * @param  array<int, int>  $sourceIds  Candidate variant ID to source ID.
     * @return list<int>
     */
    public function sort(array $orderedIds, array $labels, array $sourceIds = []): array
    {
        $eligible = array_fill_keys($orderedIds, true);
        $variants = [];
        $variantIds = [];
        foreach ($orderedIds as $id) {
            if (! isset($sourceIds[$id])) {
                continue;
            }
            $source = $this->eligibleSource($id, $sourceIds, $eligible);
            if ($source !== $id) {
                $variants[$source][] = $id;
                $variantIds[$id] = true;
            }
        }

        $opening = [];
        $approach = [];
        $walkthrough = [];
        $closing = [];
        foreach ($orderedIds as $id) {
            if (isset($variantIds[$id])) {
                continue;
            }

            $group = [$id, ...($variants[$id] ?? [])];
            $scene = $this->confidentScene($labels[$id] ?? []);
            match ($scene) {
                'front_exterior', 'aerial' => array_push($opening, ...$group),
                'front_approach' => array_push($approach, ...$group),
                'rear_exterior', 'yard', 'patio', 'supporting_aerial' => array_push($closing, ...$group),
                default => $walkthrough[] = $group,
            };
        }

        return [...$opening, ...$approach, ...$this->keepConfirmedRoomAnglesTogether($walkthrough, $labels), ...$closing];
    }

    /** Preserve the capture run except for an explicitly matched room separated by a single unrelated shot. */
    private function keepConfirmedRoomAnglesTogether(array $groups, array $labels): array
    {
        $walkthrough = [];
        foreach ($groups as $group) {
            $id = $group[0];
            $count = count($walkthrough);
            if ($count >= 2 && $this->isConfirmedRoomInterruption($walkthrough[$count - 2][0], $walkthrough[$count - 1][0], $id, $labels)) {
                $interruption = array_pop($walkthrough);
                $walkthrough[] = $group;
                $walkthrough[] = $interruption;
            } else {
                $walkthrough[] = $group;
            }
        }

        return array_merge(...$walkthrough);
    }

    private function isConfirmedRoomInterruption(int $anchor, int $between, int $id, array $labels): bool
    {
        $match = $labels[$id]['room_match'] ?? [];
        if (($match['anchor'] ?? null) !== $anchor || ($match['between'] ?? null) !== $between) {
            return false;
        }

        $room = $this->confidentScene($labels[$id] ?? []);
        $otherRoom = $this->confidentScene($labels[$between] ?? []);

        return in_array($room, self::ROOMS, true)
            && $room === $this->confidentScene($labels[$anchor] ?? [])
            && in_array($otherRoom, self::ROOMS, true)
            && $otherRoom !== $room;
    }

    private function confidentScene(array $label): ?string
    {
        return ($label['confidence'] ?? null) === 'high' ? ($label['scene'] ?? null) : null;
    }

    private function eligibleSource(int $id, array $sourceIds, array $eligible): int
    {
        $current = $id;
        $seen = [$id => true];
        while (isset($sourceIds[$current], $eligible[$sourceIds[$current]])) {
            $current = $sourceIds[$current];
            if (isset($seen[$current])) {
                return $id;
            }
            $seen[$current] = true;
        }

        return $current;
    }
}
