<?php

namespace Tests\Unit;

use App\Services\LightboxAi\EditComposite;
use GdImage;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Tests\TestCase;

class LightboxEditCompositeTest extends TestCase
{
    private function photo(): GdImage
    {
        $im = imagecreatetruecolor(560, 400);
        imagefill($im, 0, 0, 0x677780);
        $rng = new Randomizer(new Mt19937(7021));
        for ($i = 0; $i < 650; $i++) {
            $x = $rng->getInt(0, 559);
            $y = $rng->getInt(0, 399);
            $color = $rng->getInt(40, 220) << 16 | $rng->getInt(40, 220) << 8 | $rng->getInt(40, 220);
            imagefilledellipse($im, $x, $y, $rng->getInt(3, 25), $rng->getInt(3, 15), $color);
        }

        return $im;
    }

    private function png(GdImage $im): string
    {
        ob_start();
        imagepng($im);
        return ob_get_clean();
    }

    public function test_only_overlapping_selected_regions_change_even_when_the_guide_moves_and_is_larger(): void
    {
        $photo = $this->photo();
        $native = $this->png($photo);
        $changed = imagecreatefromstring($native);
        imagefilledrectangle($changed, 116, 103, 335, 221, 0xCC6633);
        // A provider can also disturb an unselected fixture and translate its entire frame.
        imagefilledrectangle($changed, 430, 40, 457, 67, 0x112211);
        $guide = imagecreatetruecolor(840, 600);
        imagecopyresampled($guide, $changed, 6, -3, 0, 0, 840, 600, 560, 400);

        $regions = [
            [[.2, .25], [.50, .25], [.50, .56], [.2, .56]],
            [[.43, .35], [.60, .35], [.60, .52], [.43, .52]],
        ];
        $output = imagecreatefromstring((new EditComposite)->regions($native, $this->png($guide), $regions));
        $this->assertSame([560, 400], [imagesx($output), imagesy($output)]);
        $this->assertSame(0xCC6633, imagecolorat($output, 252, 150), 'Overlapping selected polygons must remain selected.');
        $this->assertSame(0xCC6633, imagecolorat($output, 320, 160));

        $outsideDifferences = 0;
        for ($y = 0; $y < 400; $y++) {
            for ($x = 0; $x < 560; $x++) {
                $first = $x >= 112 && $x <= 280 && $y >= 100 && $y <= 223;
                $second = $x >= 240 && $x <= 335 && $y >= 140 && $y <= 207;
                if (! $first && ! $second && imagecolorat($photo, $x, $y) !== imagecolorat($output, $x, $y)) {
                    $outsideDifferences++;
                }
            }
        }
        $this->assertSame(0, $outsideDifferences);
    }

    public function test_lighting_uses_the_original_fine_pattern_and_not_an_invented_guide_pattern(): void
    {
        $photo = $this->photo();
        imagefilledrectangle($photo, 170, 120, 290, 200, 0x606060);
        for ($x = 186; $x < 275; $x += 2) {
            imageline($photo, $x, 137, $x, 182, 0x888888);
        }
        $guide = imagecreatefromstring($this->png($photo));
        imagefilter($guide, IMG_FILTER_COLORIZE, 30, 12, -10);
        imagefilledrectangle($guide, 172, 122, 288, 198, 0xA18466);
        for ($y = 131; $y < 190; $y += 2) {
            imageline($guide, 179, $y, 280, $y, 0x987C5E);
        }

        $output = imagecreatefromstring((new EditComposite)->lighting($this->png($photo), $this->png($guide)));
        $red = fn (int $x, int $y) => (imagecolorat($output, $x, $y) >> 16) & 255;
        $this->assertGreaterThan(20, $red(212, 151) - $red(213, 151), 'Keep photographed vertical texture.');
        $this->assertLessThan(4, abs($red(212, 151) - $red(212, 152)), 'Exclude synthetic horizontal texture.');
        $this->assertGreaterThan(147, $red(212, 151), 'The real source still acquires the new illumination.');
    }

    public function test_excessive_reframing_is_rejected_even_with_many_matching_landmarks(): void
    {
        $photo = $this->photo();
        $guide = imagecreatetruecolor(560, 400);
        imagecopy($guide, $photo, 85, 0, 0, 0, 475, 400);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not align');
        (new EditComposite)->lighting($this->png($photo), $this->png($guide));
    }

    public function test_small_guide_translation_does_not_leave_a_daylight_frame(): void
    {
        $photo = $this->photo();
        imagefilledrectangle($photo, 0, 0, 45, 399, 0x707070);
        $guide = imagecreatefromstring($this->png($photo));
        imagefilter($guide, IMG_FILTER_COLORIZE, -35, -35, -35);
        $shifted = imagecreatetruecolor(560, 400);
        imagecopy($shifted, $guide, -6, 0, 0, 0, 560, 400);
        $output = imagecreatefromstring((new EditComposite)->lighting($this->png($photo), $this->png($shifted)));
        $outer = (imagecolorat($output, 2, 180) >> 16) & 255;
        $inner = (imagecolorat($output, 21, 180) >> 16) & 255;
        $this->assertLessThan(90, $outer);
        $this->assertLessThan(4, abs($inner - $outer));
    }

    public function test_images_with_no_stable_correspondence_are_rejected(): void
    {
        $im = imagecreatetruecolor(320, 240);
        imagefill($im, 0, 0, 0x746472);
        $this->expectExceptionMessage('does not align');
        (new EditComposite)->regions($this->png($im), $this->png($im), [[[.2, .2], [.6, .2], [.4, .5]]]);
    }

    public function test_invalid_coordinates_are_rejected_before_composition(): void
    {
        $this->expectExceptionMessage('outside the photo');
        (new EditComposite)->regions('', '', [[[0, 0], [1, 0], [INF, 1]]]);
    }

    public function test_grass_changes_color_keeps_source_detail_and_honors_automatic_and_manual_selection(): void
    {
        $base = $this->photo();
        imagefilledrectangle($base, 115, 133, 360, 269, 0x8F843B);
        for ($x = 130; $x < 350; $x += 4) {
            imageline($base, $x, 138, $x, 260, 0xB0A14D);
        }
        $guide = imagecreatefromstring($this->png($base));
        imagefilledrectangle($guide, 115, 133, 360, 269, 0x42752D);
        imagefilledrectangle($guide, 26, 18, 61, 43, 0xCCCCCC);
        $mask = imagecreatetruecolor(280, 200);
        imagefilledrectangle($mask, 62, 70, 175, 128, 0xFFFFFF);
        $service = new EditComposite;
        $source = $this->png($base);
        $donor = $this->png($guide);
        $auto = imagecreatefromstring($service->grass($source, $donor, [], $this->png($mask)));
        $this->assertSame([560, 400], [imagesx($auto), imagesy($auto)]);

        $this->assertSame(imagecolorat($base, 38, 24), imagecolorat($auto, 38, 24));
        $this->assertSame(imagecolorat($base, 120, 150), imagecolorat($auto, 120, 150));
        $this->assertSame(imagecolorat($base, 160, 260), imagecolorat($auto, 160, 260));
        $greenMinusRed = static fn ($rgb) => (($rgb >> 8) & 255) - (($rgb >> 16) & 255);
        $this->assertGreaterThan(30, $greenMinusRed(imagecolorat($auto, 213, 175)) - $greenMinusRed(imagecolorat($base, 213, 175)));
        $this->assertNotSame(imagecolorat($auto, 214, 175), imagecolorat($auto, 215, 175), 'Photographed blade pattern survives a uniform model guide.');
        $outsideDifferences = 0;
        for ($y = 0; $y < 400; $y++) {
            for ($x = 0; $x < 560; $x++) {
                if (imagecolorat($mask, intdiv($x, 2), intdiv($y, 2)) === 0
                    && imagecolorat($base, $x, $y) !== imagecolorat($auto, $x, $y)) {
                    $outsideDifferences++;
                }
            }
        }
        $this->assertSame(0, $outsideDifferences);

        $region = [[[.25, .39], [.49, .39], [.49, .57], [.25, .57]]];
        $manual = imagecreatefromstring($service->grass($source, $donor, $region));
        $this->assertSame(imagecolorat($base, 310, 196), imagecolorat($manual, 310, 196));
        $this->assertGreaterThan(30, $greenMinusRed(imagecolorat($manual, 213, 175)) - $greenMinusRed(imagecolorat($base, 213, 175)));

        $rightLawn = imagecreatetruecolor(280, 200);
        imagefilledrectangle($rightLawn, 112, 70, 175, 128, 0xFFFFFF);
        $combined = imagecreatefromstring($service->grass($source, $donor, $region, $this->png($rightLawn)));
        foreach (['manual only' => 165, 'overlap' => 251, 'automatic only' => 311] as $selection => $x) {
            $this->assertGreaterThan(30, $greenMinusRed(imagecolorat($combined, $x, 185)) - $greenMinusRed(imagecolorat($base, $x, 185)), $selection);
        }
        // This is photographed turf recolored by the guide, but outside both selections.
        $this->assertSame(imagecolorat($base, 125, 185), imagecolorat($combined, 125, 185));
    }

    public function test_invalid_automatic_lawn_mask_is_rejected_even_with_a_valid_manual_region(): void
    {
        $this->expectExceptionMessage('The automatic lawn selection is invalid');
        (new EditComposite)->grass('', '', [[[.2, .2], [.6, .2], [.4, .5]]], 'invalid mask bytes');
    }

    public function test_unrestricted_grass_selection_asks_for_a_clear_lawn(): void
    {
        $photo = $this->png($this->photo());
        $mask = imagecreatetruecolor(280, 200);
        imagefill($mask, 0, 0, 0xFFFFFF);
        $this->expectExceptionMessage('Select a clear area of existing grass');
        (new EditComposite)->grass($photo, $photo, [], $this->png($mask));
    }

    public function test_exterior_lighting_keeps_photographed_plaque_marks_and_requested_window_glow(): void
    {
        $source = $this->photo();
        imagefilledrectangle($source, 100, 85, 455, 305, 0xB5ABA1);
        for ($y = 95; $y < 305; $y += 13) imageline($source, 100, $y, 455, $y, 0x79716D);
        imagefilledrectangle($source, 271, 122, 339, 200, 0xF2F0E7);
        imagefilledrectangle($source, 276, 127, 334, 195, 0x3C4142);
        imagefilledrectangle($source, 304, 127, 307, 195, 0xADB4AC);
        imagefilledrectangle($source, 352, 185, 386, 201, 0xF8F1DA);
        imagefilledrectangle($source, 357, 189, 359, 197, 0x302D28);
        imagefilledrectangle($source, 366, 189, 368, 197, 0x302D28);
        imagefilledrectangle($source, 377, 189, 379, 197, 0x302D28);
        $original = $this->png($source);
        $guide = imagecreatefromstring($original);
        imagefilter($guide, IMG_FILTER_COLORIZE, 14, 1, -13);
        imagefilledrectangle($guide, 352, 185, 386, 201, 0xFEE1B7);
        imagefilledrectangle($guide, 364, 191, 374, 197, 0x684E3E);
        $golden = imagecreatefromstring((new EditComposite)->exteriorLighting($original, $this->png($guide), false));
        $red = static fn ($image, $x, $y) => (imagecolorat($image, $x, $y) >> 16) & 255;
        $this->assertGreaterThan(60, $red($golden, 362, 193) - $red($golden, 358, 193));
        $this->assertSame(imagecolorat($guide, 40, 362), imagecolorat($golden, 40, 362));

        imagefilledrectangle($guide, 276, 127, 334, 195, 0xE4AA66);
        imagefilledellipse($guide, 320, 163, 13, 19, 0x9B552A);
        $twilight = imagecreatefromstring((new EditComposite)->exteriorLighting($original, $this->png($guide), true));
        $this->assertLessThan(24, abs($red($twilight, 320, 163) - $red($twilight, 313, 150)));
        $this->assertGreaterThan(95, $red($twilight, 320, 163) - $red($source, 320, 163));
        $this->assertSame(imagecolorat($guide, 40, 362), imagecolorat($twilight, 40, 362));
    }

    public function test_missing_lawn_mask_cannot_return_an_unrestricted_generation(): void
    {
        $this->expectExceptionMessage('Select the lawn area');
        (new EditComposite)->grass('', '');
    }
}
