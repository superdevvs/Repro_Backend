<?php

namespace Tests\Unit;

use App\Exceptions\StudioProviderException;
use App\Services\StudioVideo\ContinuousReelMotion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContinuousReelMotionTest extends TestCase
{
    /** Rounded 162x288 samples from the reviewed tour batch. */
    public static function peaks(): iterable
    {
        yield 'cut in slow tracking move' => [0.2773, 32.49, 2.69, 4.75, 4.68, true];
        yield 'moderate score but abrupt change' => [0.17, 34.06, 9.1, 17.06, 1.8, true];
        yield 'cut in faster relay' => [0.2044, 32.05, 15.35, 17.0, 0.74, true];
        yield 'strong absolute change' => [0.67, 70.11, 5, 14, 25, true];
        yield '1071 lamp switches on' => [0.4802, 48.46, 0.82, 4.96, 48.36, false];
        yield '1119 porch light' => [0.148, 17.4, 3.6, 4.3, 16.7, false];
        yield '1072 continuous acceleration' => [0.124, 20.8, 9.91, 10.6, 4.1, false];
        yield '1085 turn' => [0.109, 16.9, 7.48, 8.25, 2.03, false];
        yield '1109 roof arc' => [0.122, 36.8, 23.45, 45.64, 2.1, false];
        yield '1117 sustained motion' => [0.128, 21.1, 23.6, 33.9, 1.3, false];
    }

    #[DataProvider('peaks')]
    public function test_isolated_motion_vs_continuous_light_or_camera_changes(
        float $score,
        float $peak,
        float $base,
        float $adjacent,
        float $light,
        bool $hold
    ): void {
        $scores = array_fill(0, 16, 0.01);
        $change = array_fill(0, 16, $base);
        $brightness = array_fill(0, 16, 95);
        $scores[7] = $score;
        $change[7] = $peak;
        $change[6] = $adjacent;
        $brightness[7] += $light;
        $this->assertSame($hold ? [7] : [], ContinuousReelMotion::cuts($scores, $change, $brightness));
    }

    public function test_first_frame_change_does_not_look_like_an_isolated_cut(): void
    {
        $scores = array_fill(0, 16, 0.01);
        $change = array_fill(0, 16, 2.0);
        $scores[1] = 0.19;
        $change[1] = 19.0;
        $this->assertSame([], ContinuousReelMotion::cuts($scores, $change, array_fill(0, 16, 95)));
    }

    public function test_incomplete_telemetry_is_not_a_pass(): void
    {
        $this->expectException(StudioProviderException::class);
        ContinuousReelMotion::check(str_repeat("lavfi.scene_score=0.01\n", 720));
    }

    public function test_freeze_remains_a_hold_with_valid_telemetry(): void
    {
        $metadata = str_repeat("lavfi.scene_score=0.01\nlavfi.signalstats.YDIF=2.5\nlavfi.signalstats.YAVG=95\n", 720);
        ContinuousReelMotion::check($metadata);
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('frozen section');
        ContinuousReelMotion::check($metadata.'lavfi.freezedetect.freeze_start=3.5');
    }
}
