<?php

namespace Tests\Unit;

use App\Exceptions\LawnSelectionRequired;
use App\Services\IguideLab\LabMachineSegmentationTransport;
use App\Services\LightboxAi\LawnMask;
use Tests\TestCase;

class LightboxLawnMaskTest extends TestCase
{
    public function test_confident_lawn_regions_are_combined_without_coloring_the_walk_between_them(): void
    {
        $fixture = function (int $left, int $right) {
            $mask = imagecreatetruecolor(100, 80);
            imagefilledrectangle($mask, $left, 40, $right, 79, 0xffffff);
            ob_start(); imagepng($mask); return ob_get_clean();
        };
        $transport = $this->mock(LabMachineSegmentationTransport::class);
        $transport->shouldReceive('mask')->once()->with('first')->andReturn($fixture(5, 40));
        $transport->shouldReceive('mask')->once()->with('second')->andReturn($fixture(60, 95));
        $result = (new LawnMask($transport))->coverage(['masks' => [['url' => 'first'], ['url' => 'second'], ['url' => 'ambiguous']],
            'scores' => [.93, .88, .4]], 100, 80);
        $image = imagecreatefromstring($result);
        imagepalettetotruecolor($image);
        foreach ([[10,60,255], [80,60,255], [50,60,0], [50,20,0]] as [$x, $y, $value]) {
            $this->assertSame($value, imagecolorat($image, $x, $y) & 255);
        }
    }

    public function test_ambiguous_masks_require_an_explicit_selection(): void
    {
        $transport = $this->mock(LabMachineSegmentationTransport::class);
        $transport->shouldNotReceive('mask');
        $this->expectException(LawnSelectionRequired::class);
        (new LawnMask($transport))->coverage(['masks' => [['url' => 'low-score']], 'scores' => [.29]], 100, 80);
    }
}
