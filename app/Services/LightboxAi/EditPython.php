<?php

namespace App\Services\LightboxAi;

use RuntimeException;
use Symfony\Component\Process\{ExecutableFinder, Process};

final class EditPython
{
    public static function run(string $script, array $arguments, string $workspace, int $timeout, #[\SensitiveParameter] ?string $input = null): Process
    {
        $python = config('lightbox-ai.composite_python') ?: config('iguide-lab.staging_support_python_path')
            ?: (new ExecutableFinder)->find(PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
        if (! $python) throw new RuntimeException('The photo processing runtime is unavailable.');

        $process = new Process([$python, '-E', '-B', resource_path('lightbox-ai/'.$script), ...$arguments], $workspace, [
            'PYTHONDONTWRITEBYTECODE' => '1',
            'OMP_NUM_THREADS' => '1', 'OPENBLAS_NUM_THREADS' => '1', 'MKL_NUM_THREADS' => '1',
        ], $input, $timeout);
        $process->run();
        return $process;
    }
}
