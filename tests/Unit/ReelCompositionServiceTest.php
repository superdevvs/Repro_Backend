<?php

namespace Tests\Unit;

use App\Services\Studio\ReelCompositionService;
use Tests\TestCase;

class ReelCompositionServiceTest extends TestCase
{
    public function test_scene_durations_preserve_total_with_weighted_storyboard(): void
    {
        $renderer = new ReelCompositionService;
        $durations = $renderer->durations(6, 30, array_fill(0, 6, ['duration' => 5]));
        $this->assertSame([5.0, 5.0, 5.0, 5.0, 5.0, 5.0], $durations);
        $this->assertSame(array_fill(0, 300, 5.0), $renderer->durations(300, 1500, array_fill(0, 300, ['duration' => 5])));
        $this->assertSame(30.0, array_sum($renderer->durations(2, 30, [['duration' => 5], ['duration' => 10]])));
    }

    public function test_rejects_more_than_a_full_workspace_of_clips_before_probing_any_files(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('A reel supports at most 300 selected source photos.');
        (new ReelCompositionService)->compose(array_fill(0, 301, 'unused.mp4'), 'unused-output.mp4', sys_get_temp_dir(), []);
    }

    public function test_none_text_adds_no_rendering_filters(): void
    {
        $this->assertSame([], (new ReelCompositionService)->textFilters(['style' => 'none', 'title' => 'Hidden'], 1080, 1920, [5, 5], sys_get_temp_dir()));
    }
}
