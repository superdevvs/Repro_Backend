<?php

namespace Tests\Unit;

use App\Services\Shoots\WalkthroughPhotoSorter;
use PHPUnit\Framework\TestCase;

class WalkthroughPhotoSorterTest extends TestCase
{
    public function test_sort_establishes_property_then_preserves_the_walkthrough_before_rear_and_yard(): void
    {
        $order = [70, 34, 35, 36, 80, 82, 81, 37, 79, 72, 31];
        $labels = $this->labels([
            70 => 'patio',
            34 => 'living',
            35 => 'living',
            36 => 'kitchen',
            80 => 'front_approach',
            82 => 'supporting_aerial',
            81 => 'aerial',
            37 => 'bathroom',
            79 => 'front_exterior',
            72 => 'rear_exterior',
            31 => 'yard',
        ]);

        $this->assertSame([81, 79, 80, 34, 35, 36, 37, 70, 82, 72, 31], (new WalkthroughPhotoSorter)->sort($order, $labels));
    }

    public function test_room_types_nearby_transitions_and_uncertain_views_keep_their_order(): void
    {
        $order = [9, 1, 6, 3, 4, 5, 8, 101, 102];
        $labels = $this->labels([9 => 'bedroom', 1 => 'bedroom', 6 => 'entry', 4 => 'kitchen', 5 => 'bedroom', 8 => 'other_exterior']);
        $labels[3] = ['scene' => 'front_exterior', 'confidence' => 'medium'];
        $labels[101] = ['scene' => 'yard', 'confidence' => 'low'];

        $this->assertSame($order, (new WalkthroughPhotoSorter)->sort($order, $labels));
    }

    public function test_a_confirmed_return_to_the_same_room_can_join_across_one_unrelated_photo(): void
    {
        $order = [1, 2, 3, 4, 5, 6];
        $labels = $this->labels([1 => 'kitchen', 2 => 'office', 3 => 'kitchen', 4 => 'kitchen', 5 => 'entry', 6 => 'kitchen']);
        $labels[3]['room_match'] = ['anchor' => 1, 'between' => 2];
        $labels[6]['room_match'] = ['anchor' => 4, 'between' => 5];

        $this->assertSame([1, 3, 2, 4, 5, 6], (new WalkthroughPhotoSorter)->sort($order, $labels));
    }

    public function test_matches_do_not_move_rooms_when_context_or_confidence_has_changed(): void
    {
        $order = [1, 2, 3, 4, 5, 6];
        $labels = $this->labels([1 => 'bedroom', 2 => 'bathroom', 3 => 'bedroom', 4 => 'kitchen', 5 => 'bathroom', 6 => 'kitchen']);
        $labels[3]['room_match'] = ['anchor' => 1, 'between' => 9];
        $labels[6]['room_match'] = ['anchor' => 4, 'between' => 5];
        $labels[6]['confidence'] = 'medium';

        $this->assertSame($order, (new WalkthroughPhotoSorter)->sort($order, $labels));
    }

    public function test_known_variants_travel_with_their_original_even_with_a_conflicting_label(): void
    {
        $order = [8, 3, 5, 7, 9, 2, 11];
        $labels = $this->labels([2 => 'front_exterior', 3 => 'bedroom', 7 => 'yard', 11 => 'patio']);

        $this->assertSame([2, 7, 9, 8, 3, 5, 11], (new WalkthroughPhotoSorter)->sort($order, $labels, [7 => 2, 9 => 7]));
    }

    public function test_unavailable_sources_and_cycles_do_not_add_or_drop_photos(): void
    {
        $order = [9, 3, 4, 8];
        $sourceIds = [9 => 1002, 3 => 4, 4 => 3, 8 => 8];

        $this->assertSame($order, (new WalkthroughPhotoSorter)->sort($order, [], $sourceIds));
        $this->assertSame([], (new WalkthroughPhotoSorter)->sort([], [], $sourceIds));
    }

    private function labels(array $scenes): array
    {
        return array_map(fn (string $scene): array => ['scene' => $scene, 'confidence' => 'high'], $scenes);
    }
}
