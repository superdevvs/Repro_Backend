<?php

namespace App\Console\Commands;

use App\Services\StudioVideo\ContinuousReel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Idempotent, content-addressed installation from the frontend's private release bundle. */
final class InstallReelPreviews extends Command
{
    protected $signature = 'studio:reel-previews
        {manifest : Path to the staged manifest.json}
        {--install : Install verified assets into private Studio storage}
        {--installed : Verify installed files instead of the staged assets}
        {--group=www-data : Unix reader group for newly installed files}';

    protected $description = 'Verify or install the approved Studio preview MP4 files without deleting previous releases';

    public function handle(): int
    {
        try {
            $manifest = $this->argument('manifest');
            if ($this->option('install') && $this->option('installed')) {
                throw new RuntimeException('Select one of --install or --installed.');
            }
            $target = config('studio_videos.reel_previews');
            $source = $this->option('installed') ? $target : dirname($manifest);
            $files = $this->files($manifest);
            // Complete the whole preflight first. A bad final file must not leave a partial release.
            foreach ($files as $relative => $bytes) {
                $this->verify($source.'/'.$relative, $bytes);
            }
            $this->info(sprintf('Verified %d previews (%d bytes).', count($files), array_sum($files)));
            if ($this->option('install')) {
                $this->directory($target);
                $installed = 0;
                foreach ($files as $relative => $bytes) {
                    $installed += (int) $this->install($source.'/'.$relative, $target.'/'.$relative, $bytes);
                }
                $this->info(sprintf('Installed %d previews. Reused %d.', $installed, count($files) - $installed));
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /** Never use paths supplied by the manifest. Resolve only canonical ID/digest combinations. */
    private function files(string $manifest): array
    {
        $data = json_decode(File::get($manifest), true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! $data) {
            throw new RuntimeException('The Reel manifest is empty or invalid.');
        }
        $files = [];
        foreach ($data as $id => $entries) {
            if (! is_int($id) || ! ContinuousReel::known($id) || ! is_array($entries) || ! $entries || ! array_is_list($entries)) {
                throw new RuntimeException('Expected supported Reel IDs with lists of previews.');
            }
            foreach ($entries as $entry) {
                $sha = $entry['sha256'] ?? null;
                $size = $entry['bytes'] ?? null;
                if (! is_string($sha) || ! preg_match('/^[0-9a-f]{64}$/D', $sha) || ! is_int($size) || $size < 1
                    || isset($files["{$id}/{$sha}.mp4"])) {
                    throw new RuntimeException("Invalid size, digest or duplicate preview for Reel {$id}.");
                }
                $files["{$id}/{$sha}.mp4"] = $size;
            }
        }

        return $files;
    }

    private function verify(string $path, int $bytes, ?string $sha = null): void
    {
        $sha ??= basename($path, '.mp4');
        if (is_link(dirname($path)) || is_link($path) || ! is_file($path) || ! is_readable($path)
            || filesize($path) !== $bytes || hash_file('sha256', $path) !== $sha) {
            throw new RuntimeException("Preview missing, unreadable, linked or mismatched: {$path}");
        }
    }

    private function directory(string $path): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Choose a private preview directory without symlinks.');
        }
        if (! is_dir($path)) {
            File::ensureDirectoryExists($path, 0770);
            $this->share($path, 02770);
        }
    }

    private function share(string $path, int $mode): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && (! chgrp($path, $this->option('group')) || ! chmod($path, $mode))) {
            throw new RuntimeException('Check ownership and the Studio web group before installing previews.');
        }
    }

    private function install(string $source, string $target, int $bytes): bool
    {
        $this->directory(dirname($target));
        if (is_file($target) || is_link($target)) {
            $this->verify($target, $bytes);

            return false;
        }
        $temporary = $target.'.'.Str::uuid().'.tmp';
        try {
            if (! copy($source, $temporary)) {
                throw new RuntimeException('Preview copy failed.');
            }
            $this->share($temporary, 0660);
            $this->verify($temporary, $bytes, basename($target, '.mp4'));
            if (! rename($temporary, $target)) {
                throw new RuntimeException('Preview installation failed.');
            }

            return true;
        } finally {
            File::delete($temporary);
        }
    }
}
