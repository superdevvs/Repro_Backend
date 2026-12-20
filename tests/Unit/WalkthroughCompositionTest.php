<?php

namespace Tests\Unit;

use App\Services\Studio\ReelCompositionService;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class WalkthroughCompositionTest extends TestCase
{
    #[TestWith(['none'])]
    #[TestWith(['fade'])]
    public function test_walkthrough_retimes_24_fps_without_stutter_and_respects_the_selected_transition(string $transition): void
    {
        $directory = sys_get_temp_dir().'/walkthrough-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);

        try {
            // The upper half gets brighter every frame. The lower half stays solid
            // so a genuine crossfade can be distinguished from a pixel wipe.
            foreach (['dark' => 16, 'light' => 235] as $name => $luma) {
                $this->ffmpeg(['-f', 'lavfi', '-i',
                    "color=c=black:s=96x96:r=24:d=2,geq=lum='if(lt(Y,H/2),24+4*N,{$luma})':cb=128:cr=128",
                    '-c:v', 'libx264', '-crf', '0', '-pix_fmt', 'yuv420p', "{$directory}/{$name}.mp4"]);
            }

            $dark = $directory.'/dark.mp4';
            $output = $directory.'/output.mp4';
            (new ReelCompositionService)->compose([$dark, $directory.'/light.mp4', $dark], $output, $directory, [
                'studioWorkspace' => true, 'presetId' => 'walkthrough', 'resolution' => '720p', 'ratio' => '1:1',
                'duration' => 6, 'transition' => $transition, 'transitionDuration' => 0.4,
            ]);

            // Decode a narrow center strip without filling any missing frames.
            $strip = $this->ffmpeg(['-i', $output, '-vf', 'crop=2:720:360:0,format=gray',
                '-vsync', '0', '-f', 'rawvideo', 'pipe:1']);
            $this->assertSame(180 * 720 * 2, strlen($strip));
            $pixel = static fn (int $frame, int $y): int => ord($strip[($frame * 720 + $y) * 2]);

            // Exclude the transitions and the final frame, which may be padded.
            foreach ([[0, 53], [67, 113], [127, 178]] as [$start, $end]) {
                for ($frame = $start + 1; $frame <= $end; $frame++) {
                    $step = $pixel($frame, 180) - $pixel($frame - 1, 180);
                    $this->assertTrue($step > 0 && $step <= 6, "Uneven motion at frame {$frame}, luma step {$step}");
                }
            }

            // No effect must never mix any pixels of the next room into the current shot.
            if ($transition === 'none') {
                for ($frame = 0; $frame < 180; $frame++) {
                    $expected = $frame >= 60 && $frame < 120 ? 255 : 0;
                    $this->assertEqualsWithDelta($expected, $pixel($frame, 540), 3, "Unexpected blend at frame {$frame}");
                }

                return;
            }

            // At 30 fps, each 0.4-second blend spans twelve steps centered on its cut.
            foreach ([60, 120] as $cut) {
                for ($step = 0; $step <= 12; $step++) {
                    $frame = $cut - 6 + $step;
                    $expected = 255 * ($cut === 60 ? $step : 12 - $step) / 12;
                    $this->assertEqualsWithDelta($expected, $pixel($frame, 540), 8, "Abrupt transition at frame {$frame}");
                }
            }
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function ffmpeg(array $args): string
    {
        return (new Process([config('studio.ffmpeg_path'), '-nostdin', '-v', 'error', '-threads', '2', ...$args]))
            ->setTimeout(120)->mustRun()->getOutput();
    }
}
