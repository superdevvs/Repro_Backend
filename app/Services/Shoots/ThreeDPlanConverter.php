<?php

namespace App\Services\Shoots;

use App\Models\ShootFile;
use App\Models\ShootThreeDPlan;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class ThreeDPlanConverter
{
    public function __construct(private MediaStorage $media, private ThreeDPlanSources $sources, private ThreeDPlanModel $model) {}

    /** @return array{status: string, error: ?string, artifact?: string} */
    public function convert(ShootFile $file): array
    {
        return $this->withWorkspace(fn (string $directory) => $this->convertStaged($file, $directory));
    }

    public function verifyRuntime(): bool
    {
        $probe = <<<'PYTHON'
import os
import sys
from pathlib import Path

sys.path.insert(0, '/converter')
import convert
import pypdfium2

interfaces = {line.split(':', 1)[0].strip() for line in Path('/proc/net/dev').read_text().splitlines()[2:]}
assert interfaces <= {'lo'}
assert not Path('/var/www/backend').exists() and not Path('/app').exists()
assert os.access('/work', os.W_OK) and not os.access('/converter', os.W_OK)
PYTHON;
        try {
            return $this->withWorkspace(fn (string $directory) => $this->sandbox($directory, [
                '-c', $probe,
            ])->run() === 0);
        } catch (Throwable) {
            return false;
        }
    }

    private function convertStaged(ShootFile $file, string $directory): array
    {
        $source = $directory.DIRECTORY_SEPARATOR.'source.pdf';
        if (! $this->stage($file, $source)) {
            return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'source_too_large'];
        }

        if (($expected = $this->sources->contentHash($file)) !== null && ! hash_equals($expected, (string) hash_file('sha256', $source))) {
            return ['status' => ShootThreeDPlan::FAILED, 'error' => 'source_changed'];
        }

        $output = $directory.DIRECTORY_SEPARATOR.'model.json';
        $exit = $this->sandbox($directory, ['/converter/convert.py', '--input', '/work/source.pdf', '--output', '/work/model.json'])->run();

        if ($exit === 2) {
            return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'insufficient_geometry'];
        }
        if ($exit === 3) {
            return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'invalid_geometry'];
        }
        if ($exit !== 0 || is_link($output) || ! is_file($output)) {
            throw new RuntimeException('three_d_plan_converter_failed');
        }

        $limit = (int) config('shoot_3d_plans.max_artifact_bytes');
        $artifact = file_get_contents($output, false, null, 0, $limit + 1);
        if (! is_string($artifact) || $this->model->decode($artifact) === null) {
            return ['status' => ShootThreeDPlan::FAILED, 'error' => 'invalid_geometry'];
        }

        return ['status' => ShootThreeDPlan::READY, 'error' => null, 'artifact' => $artifact];
    }

    private function stage(ShootFile $file, string $destination): bool
    {
        $key = $this->sources->key($file);
        try {
            $disk = $key ? $this->media->diskFor($key) : null;
            $data = $disk?->readStream($key);
        } catch (Throwable) {
            throw new RuntimeException('three_d_plan_source_unavailable');
        }
        if (! is_resource($data)) {
            throw new RuntimeException('three_d_plan_source_unavailable');
        }

        try {
            $local = fopen($destination, 'xb');
            if (! is_resource($local)) {
                throw new RuntimeException('three_d_plan_stage_unavailable');
            }
            try {
                $limit = (int) config('shoot_3d_plans.max_source_bytes');
                $length = stream_copy_to_stream($data, $local, $limit + 1);
                if ($length === false || $length === 0) {
                    throw new RuntimeException('three_d_plan_source_unavailable');
                }

                return $length <= $limit;
            } finally {
                fclose($local);
            }
        } finally {
            fclose($data);
        }
    }

    private function sandbox(string $directory, array $arguments): Process
    {
        $sandbox = (string) config('shoot_3d_plans.sandbox');
        $python = (string) config('shoot_3d_plans.python');
        if (PHP_OS_FAMILY !== 'Linux' || ! is_executable($sandbox) || ! is_executable($python)) {
            throw new RuntimeException('three_d_plan_sandbox_unavailable');
        }

        $command = [$sandbox, '--unshare-all', '--die-with-parent', '--new-session', '--clearenv', '--cap-drop', 'ALL',
            '--proc', '/proc', '--dev', '/dev', '--ro-bind', '/usr', '/usr'];
        foreach (['/lib', '/lib64', '/etc/ld.so.cache'] as $path) {
            if (is_link($path)) {
                $command = array_merge($command, ['--symlink', readlink($path), $path]);
            } elseif (file_exists($path)) {
                $command = array_merge($command, ['--ro-bind', $path, $path]);
            }
        }

        if (! str_starts_with($python, '/usr/bin/') && ! str_starts_with($python, '/usr/local/bin/')) {
            $venv = realpath(dirname($python, 2));
            if (! $venv || ! str_starts_with($venv, '/opt/') || ! is_file($venv.'/pyvenv.cfg')) {
                throw new RuntimeException('three_d_plan_sandbox_unavailable');
            }
            $command = array_merge($command, ['--ro-bind', $venv, $venv]);
            $python = $venv.'/bin/'.basename($python);
        }

        $command = array_merge($command, [
            '--ro-bind', base_path('scripts/floorplan_3d'), '/converter', '--bind', $directory, '/work', '--chdir', '/work',
            '--setenv', 'PATH', '/usr/bin', '--setenv', 'LANG', 'C.UTF-8', '--setenv', 'HOME', '/nonexistent',
            '--setenv', 'TMPDIR', '/work', '--setenv', 'PYTHONNOUSERSITE', '1', '--setenv', 'PYTHONHASHSEED', '0',
            '--setenv', 'PYTHONDONTWRITEBYTECODE', '1', '--', $python,
        ], $arguments);
        $process = new Process($command, $directory, array_fill_keys(array_keys(array_merge(getenv(), $_ENV, $_SERVER)), false));
        $process->setTimeout((int) config('shoot_3d_plans.timeout_seconds'));
        $process->disableOutput();

        return $process;
    }

    private function withWorkspace(callable $callback): mixed
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'repro-3d-plan-'.Str::uuid();
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('three_d_plan_stage_unavailable');
        }

        try {
            return $callback($directory);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
