<?php

namespace App\Services\Studio;

use Illuminate\Support\Facades\File;
use Intervention\Image\ImageManager;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class HdrExposureFusion
{
    /** Studio previews are bounded. Pass null to merge the original exposures at their decoded resolution. */
    public function merge(iterable $sources, ?int $maxEdge = 4096): string
    {
        $finder = new ExecutableFinder;
        $align = $finder->find('align_image_stack');
        $enfuse = $finder->find('enfuse');
        if (! $align || ! $enfuse) {
            throw new RuntimeException('HDR merging requires align_image_stack and enfuse on the Studio worker.');
        }
        $directory = sys_get_temp_dir().'/studio-hdr-'.bin2hex(random_bytes(16));
        File::makeDirectory($directory, 0700);
        try {
            $inputs = [];
            $images = ImageManager::gd();
            foreach ($sources as $index => $bytes) {
                $image = $images->read($bytes)->orient();
                if ($maxEdge !== null) $image->scaleDown(width: $maxEdge, height: $maxEdge);
                $path = $directory.'/source-'.$index.'.png';
                $image->toPng()->save($path);
                unset($image);
                $inputs[] = $path;
            }
            $prefix = $directory.'/aligned-';
            $timeout = $maxEdge === null ? 600 : 240;
            $this->run([$align, '-a', $prefix, '-C', '-m', '--use-given-order', ...$inputs], $timeout);
            $aligned = glob($prefix.'*.tif') ?: [];
            sort($aligned);
            if (count($aligned) !== count($inputs)) {
                throw new RuntimeException('HDR alignment did not produce all exposures.');
            }
            $output = $directory.'/merged.png';
            $this->run([$enfuse, '--exposure-weight=1', '--saturation-weight=0.2', '--contrast-weight=0.2', '--output='.$output, ...$aligned], $timeout);

            return (string) $images->read($output)->toJpeg(96);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    protected function run(array $command, int $timeout): void
    {
        (new Process($command, null, ['OMP_NUM_THREADS' => '2'], null, $timeout))->mustRun();
    }
}
