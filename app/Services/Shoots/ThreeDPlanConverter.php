<?php

namespace App\Services\Shoots;

use App\Models\ShootFile;
use App\Models\ShootThreeDPlan;
use App\Services\Media\MediaStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

class ThreeDPlanConverter
{
    public function __construct(private MediaStorage $media, private ThreeDPlanSources $sources, private ThreeDPlanModel $model) {}

    /** @return array{status: string, error: ?string, artifact?: string} */
    public function convert(ShootFile $file, ?array $svg = null): array
    {
        return $this->withWorkspace(fn (string $directory) => $this->convertStaged($file, $directory, $svg));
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
            if (config('shoot_3d_plans.sandbox_mode') === 'landlock') {
                return $this->withWorkspace(function (string $directory) {
                    $stage = $directory.'/work';
                    if (! mkdir($stage, 0700) || file_put_contents($directory.'/outside.probe', 'sandbox boundary probe') === false) {
                        return false;
                    }

                    return $this->sandbox($stage, ['--probe'])->run() === 0;
                });
            }

            return $this->withWorkspace(fn (string $directory) => $this->sandbox($directory, ['-c', $probe])->run() === 0);
        } catch (Throwable) {
            return false;
        }
    }

    private function convertStaged(ShootFile $file, string $directory, ?array $svg): array
    {
        $source = $directory.DIRECTORY_SEPARATOR.'source.pdf';
        $key = $this->sources->key($file);
        try {
            $data = $key ? $this->media->diskFor($key)?->readStream($key) : null;
        } catch (Throwable) {
            throw new RuntimeException('three_d_plan_source_unavailable');
        }
        if (! $this->stage($data, $source)) {
            return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'source_too_large'];
        }

        if (($expected = $this->sources->contentHash($file)) !== null && ! hash_equals($expected, (string) hash_file('sha256', $source))) {
            return ['status' => ShootThreeDPlan::FAILED, 'error' => 'source_changed'];
        }

        if ($svg !== null && $this->stageNative($svg, $directory)) {
            $native = $this->runConversion($directory, [
                '--input', '/work/source-svg.zip', '--metadata', '/work/svg-metadata.json',
            ], 'native-model.json', 'iguide-svg', true);
            if ($native['status'] === ShootThreeDPlan::READY) {
                return $native;
            }
        }

        return $this->runConversion($directory, ['--input', '/work/source.pdf'], 'model.json', 'iguide-vector-pdf');
    }

    private function stageNative(array $svg, string $directory): bool
    {
        try {
            $source = $directory.DIRECTORY_SEPARATOR.'source-svg.zip';
            $data = Storage::disk('shoot_3d_plans')->readStream($svg['path']);
            if (! $this->stage($data, $source) || ! hash_equals($svg['sha256'], (string) hash_file('sha256', $source))) {
                return false;
            }

            $metadata = json_encode($svg['metadata'], JSON_THROW_ON_ERROR);

            return strlen($metadata) <= 2 * 1024 * 1024
                && file_put_contents($directory.DIRECTORY_SEPARATOR.'svg-metadata.json', $metadata) === strlen($metadata);
        } catch (Throwable) {
            return false;
        }
    }

    private function runConversion(string $directory, array $sourceArgs, string $outputName, string $sourceType, bool $optional = false): array
    {
        $output = $directory.DIRECTORY_SEPARATOR.$outputName;
        $process = $this->sandbox($directory, ['/converter/convert.py', ...$sourceArgs, '--output', '/work/'.$outputName]);
        if ($optional) {
            $process->setTimeout(min(20, (int) config('shoot_3d_plans.timeout_seconds')));
        }
        try {
            $exit = $process->run();
        } catch (ProcessTimedOutException $error) {
            if (! $optional) {
                throw $error;
            }

            return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'insufficient_geometry'];
        }

        if ($exit === 4) {
            throw new RuntimeException('three_d_plan_sandbox_unavailable');
        }
        if ($exit === 2) {
            return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'insufficient_geometry'];
        }
        if ($exit === 3) {
            return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'invalid_geometry'];
        }
        if ($exit !== 0 || is_link($output) || ! is_file($output)) {
            if ($optional) {
                return ['status' => ShootThreeDPlan::UNSUPPORTED, 'error' => 'invalid_geometry'];
            }

            throw new RuntimeException('three_d_plan_converter_failed');
        }

        $limit = (int) config('shoot_3d_plans.max_artifact_bytes');
        $artifact = file_get_contents($output, false, null, 0, $limit + 1);
        $model = is_string($artifact) ? $this->model->decode($artifact) : null;
        if (($model['sourceType'] ?? null) !== $sourceType) {
            return ['status' => ShootThreeDPlan::FAILED, 'error' => 'invalid_geometry'];
        }

        return ['status' => ShootThreeDPlan::READY, 'error' => null, 'artifact' => $artifact];
    }

    private function stage(mixed $data, string $destination): bool
    {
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
        $python = (string) config('shoot_3d_plans.python');
        if (PHP_OS_FAMILY !== 'Linux' || ! str_starts_with($python, '/') || ! is_executable($python)) {
            throw new RuntimeException('three_d_plan_sandbox_unavailable');
        }

        $command = match (config('shoot_3d_plans.sandbox_mode')) {
            'bwrap' => $this->bubblewrapCommand($python, $directory, $arguments),
            'landlock' => $this->landlockCommand($python, $directory, $arguments),
            default => throw new RuntimeException('three_d_plan_sandbox_unavailable'),
        };
        $environment = array_fill_keys(array_keys(array_merge(getenv(), $_ENV, $_SERVER)), false);
        $environment['PYTHONDONTWRITEBYTECODE'] = '1';
        $process = new Process($command, $directory, $environment);
        $process->setTimeout((int) config('shoot_3d_plans.timeout_seconds'));
        $process->disableOutput();

        return $process;
    }

    private function landlockCommand(string $python, string $directory, array $arguments): array
    {
        $binary = realpath($python);
        if (! $binary || ! in_array(dirname($binary), ['/usr/bin', '/usr/local/bin'], true)
            || ! preg_match('/^python3(?:\.\d+)?$/D', basename($binary))) {
            throw new RuntimeException('three_d_plan_sandbox_unavailable');
        }

        $roots = [realpath(storage_path('app/private/floorplan-3d-runtime'))];
        foreach (['/opt/repro-floorplan-runtime', '/home/maverick/repro-floorplan-runtime'] as $root) {
            if (realpath($root) === $root) {
                $roots[] = $root;
            }
        }
        $dependencies = realpath((string) config('shoot_3d_plans.python_path'));
        if (! $dependencies || ! is_dir($dependencies) || ! in_array(dirname($dependencies), $roots, true)) {
            throw new RuntimeException('three_d_plan_sandbox_unavailable');
        }

        $command = [$binary, '-I', '-B', '-S', base_path('scripts/floorplan_3d/linux_sandbox.py'), '--stage', $directory, '--dependencies', $dependencies];

        return array_merge($command, $arguments === ['--probe'] ? $arguments : ['--', ...$arguments]);
    }

    private function bubblewrapCommand(string $python, string $directory, array $arguments): array
    {
        $sandbox = (string) config('shoot_3d_plans.sandbox');
        if (! is_executable($sandbox)) {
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

        return array_merge($command, [
            '--ro-bind', base_path('scripts/floorplan_3d'), '/converter', '--bind', $directory, '/work', '--chdir', '/work',
            '--setenv', 'PATH', '/usr/bin', '--setenv', 'LANG', 'C.UTF-8', '--setenv', 'HOME', '/nonexistent',
            '--setenv', 'TMPDIR', '/work', '--setenv', 'PYTHONNOUSERSITE', '1', '--setenv', 'PYTHONHASHSEED', '0',
            '--setenv', 'PYTHONDONTWRITEBYTECODE', '1', '--', $python, '-B',
        ], $arguments);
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
