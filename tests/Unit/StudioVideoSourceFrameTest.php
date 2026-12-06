<?php

namespace Tests\Unit;

use App\Exceptions\StudioProviderException;
use App\Services\StudioVideo\SourceFrame;
use PHPUnit\Framework\TestCase;

/** The frame of a photo that an AI clip is generated from: the video's shape, at full resolution. */
class StudioVideoSourceFrameTest extends TestCase
{
    public function test_a_reel_takes_the_full_height_centre_of_a_landscape_photo(): void
    {
        // 6000x4000 camera photo: the 9:16 frame is the middle 2250 columns, top to bottom.
        $this->assertSame([1875, 0, 2250, 4000], SourceFrame::region(6000, 4000, 9 / 16));
        // The same photo for a 16:9 video loses only a strip top and bottom.
        $this->assertSame([0, 313, 6000, 3375], SourceFrame::region(6000, 4000, 16 / 9));
    }

    public function test_the_clip_crop_narrows_the_frame_and_keeps_the_video_shape(): void
    {
        [$x, $y, $w, $h] = SourceFrame::region(6000, 4000, 9 / 16, ['x' => 0.5, 'y' => 0.5, 'width' => 0.5, 'height' => 0.5]);

        $this->assertEqualsWithDelta(9 / 16, $w / $h, 0.002);
        $this->assertSame([3000, 2000, 1125, 2000], [$x, $y, $w, $h]);
    }

    public function test_the_cut_is_a_vertical_jpeg_with_even_sides_and_is_not_enlarged(): void
    {
        $small = getimagesizefromstring(SourceFrame::cut($this->photo(1200, 800, [200, 30, 30]), 'portrait'));
        $this->assertSame([450, 800], [$small[0], $small[1]]);
        $this->assertSame(IMAGETYPE_JPEG, $small[2]);

        // A full-size photo is brought down to the size the video model keeps.
        $large = getimagesizefromstring(SourceFrame::cut($this->photo(6000, 4000, [20, 20, 20]), 'portrait'));
        $this->assertSame([1440, 2560], [$large[0], $large[1]]);
    }

    public function test_the_cut_keeps_the_middle_of_the_photo(): void
    {
        // Red on the left, green across the middle, blue on the right: a reel keeps only the green middle.
        $image = imagecreatetruecolor(900, 600);
        imagefilledrectangle($image, 0, 0, 249, 599, imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 250, 0, 649, 599, imagecolorallocate($image, 0, 255, 0));
        imagefilledrectangle($image, 650, 0, 899, 599, imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagejpeg($image, null, 100);
        $cut = imagecreatefromstring(SourceFrame::cut((string) ob_get_clean(), 'portrait'));

        foreach ([[4, 300], [imagesx($cut) - 5, 300], [(int) (imagesx($cut) / 2), 10]] as [$x, $y]) {
            $rgb = imagecolorsforindex($cut, imagecolorat($cut, $x, $y));
            $this->assertGreaterThan(200, $rgb['green'], "pixel {$x},{$y}");
            $this->assertLessThan(60, $rgb['red'] + $rgb['blue'], "pixel {$x},{$y}");
        }
    }

    public function test_an_unreadable_photo_is_reported_in_plain_words(): void
    {
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('could not be read');

        SourceFrame::cut('not an image', 'portrait');
    }

    private function photo(int $width, int $height, array $rgb): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }
}
