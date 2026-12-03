<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class EditComposite
{
    /** Copy only the selected parts of a registered render into the photographed scene. */
    public function regions(string $sourceBytes, string $renderBytes, array $regions): string
    {
        $this->validateRegions($regions);
        return $this->compose('regions', $sourceBytes, $renderBytes, $regions);
    }

    /** Apply the guide's grass color only on photographed, selected turf. */
    public function grass(string $sourceBytes, string $guideBytes, array $regions = [], ?string $maskBytes = null): string
    {
        if ($regions !== []) {
            $this->validateRegions($regions);
        } elseif ($maskBytes === null) {
            throw new EnhancementInputException('Select the lawn area to apply green grass.');
        }
        if ($maskBytes !== null && (strlen($maskBytes) > 100 * 1024 * 1024 || ! str_starts_with($maskBytes, "\x89PNG\r\n\x1a\n"))) {
            throw new EnhancementInputException('The automatic lawn selection is invalid. Select the lawn area again.');
        }
        return $this->compose('grass', $sourceBytes, $guideBytes, $regions, $maskBytes);
    }

    public function sky(string $source, string $render, array $regions, ?string $mask, bool $proof): string
    {
        if ($regions) $this->validateRegions($regions);
        if (! $regions && $mask === null) throw new EnhancementInputException('Select a sky area first.');
        return $this->compose($proof ? 'sky-proof' : 'sky', $source, $render, $regions, $mask);
    }

    private function validateRegions(array $regions): void
    {
        if (! array_is_list($regions) || count($regions) < 1 || count($regions) > 32) {
            throw new EnhancementInputException('Select at least one bounded area in the photo.');
        }
        foreach ($regions as $polygon) {
            if (! is_array($polygon) || ! array_is_list($polygon) || count($polygon) < 3 || count($polygon) > 256) {
                throw new EnhancementInputException('An edit area has invalid points.');
            }
            foreach ($polygon as $point) {
                if (! is_array($point) || ! array_is_list($point) || count($point) !== 2) {
                    throw new EnhancementInputException('An edit area has invalid coordinates.');
                }
                foreach ($point as $value) {
                    if ((! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < 0 || $value > 1) {
                        throw new EnhancementInputException('An edit area is outside the photo.');
                    }
                }
            }
        }
    }

    /** Transfer registered, spatially varying illumination onto the source RGB detail. */
    public function lighting(string $sourceBytes, string $guideBytes): string
    {
        return $this->compose('lighting', $sourceBytes, $guideBytes, []);
    }

    /** Keep the guide's exterior lighting and restore registered architectural detail. */
    public function exteriorLighting(string $sourceBytes, string $guideBytes, bool $twilight): string
    {
        return $this->compose($twilight ? 'twilight-exterior' : 'golden-exterior', $sourceBytes, $guideBytes, []);
    }

    private function compose(string $mode, string $source, string $guide, array $regions, ?string $mask = null): string
    {
        EditFiles::dimensions($source);
        EditFiles::dimensions($guide);
        $finder = new ExecutableFinder;
        $python = config('lightbox-ai.composite_python') ?: config('iguide-lab.staging_support_python_path')
            ?: $finder->find(PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
        if (! $python) {
            throw new RuntimeException('The photo composition runtime is unavailable.');
        }

        $scratch = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lightbox-composite-'.bin2hex(random_bytes(12));
        if (! mkdir($scratch, 0700)) {
            throw new RuntimeException('The photo composition workspace is unavailable.');
        }
        $files = array_map(fn ($name) => $scratch.DIRECTORY_SEPARATOR.$name, ['source', 'guide', 'regions.json', 'output.png']);
        try {
            if ($mask !== null) {
                $files[] = $scratch.DIRECTORY_SEPARATOR.'lawn.png';
                if (file_put_contents($files[4], $mask) !== strlen($mask)) {
                    throw new RuntimeException('The private lawn selection could not be saved.');
                }
            }
            foreach ([$source, $guide, json_encode($regions, JSON_THROW_ON_ERROR)] as $index => $bytes) {
                if (file_put_contents($files[$index], $bytes) !== strlen($bytes)) {
                    throw new RuntimeException('The private composition input could not be saved.');
                }
            }
            $process = new Process([$python, '-E', '-B', resource_path('lightbox-ai/composite.py'), $mode, ...$files], $scratch, [
                'PYTHONDONTWRITEBYTECODE' => '1',
                'OMP_NUM_THREADS' => '1', 'OPENBLAS_NUM_THREADS' => '1', 'MKL_NUM_THREADS' => '1',
            ], null, 180);
            $process->run();
            if (! $process->isSuccessful()) {
                $error = trim($process->getOutput());
                $reason = match ($error) {
                    'alignment' => 'The generated edit does not align closely enough with the source photograph.',
                    'lawn' => 'The lawn could not be edited confidently. Select a clear area of existing grass.',
                    'region' => 'The selected area cannot be composited safely.',
                    'format' => 'Composition requires two supported, opaque photos with comparable framing.',
                    default => null,
                };
                if ($reason !== null) {
                    throw new EnhancementInputException($reason);
                }
                throw new RuntimeException('The photo composition runtime could not complete this edit.');
            }
            $png = file_get_contents($files[3]);
            if ($png === false || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
                throw new RuntimeException('The private composition did not produce a PNG.');
            }

            return $png;
        } finally {
            foreach ($files as $path) {
                if (is_file($path)) unlink($path);
            }
            rmdir($scratch);
        }
    }
}
