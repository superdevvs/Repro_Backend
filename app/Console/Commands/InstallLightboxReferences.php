<?php

namespace App\Console\Commands;

use App\Services\LightboxAi\{EditFiles, EditRecipes};
use Illuminate\Console\Command;
use Intervention\Image\ImageManager;

class InstallLightboxReferences extends Command
{
    protected $signature = 'lightbox-ai:install-references {--twilight=} {--golden-interior=} {--golden-exterior=} {--green-grass=}';
    protected $description = 'Provision the approved private photo-edit references from local server files';

    public function handle(): int
    {
        $prepared = [];
        foreach (EditRecipes::REFERENCES as $name => $fingerprint) {
            $source = $this->option($name);
            if (! $source) {
                if (EditFiles::disk()->exists(EditRecipes::referencePath($name))) continue;
                $this->error('Missing source file for '.$name);
                return self::FAILURE;
            }
            if (! is_file($source) || ! is_readable($source) || ! hash_equals($fingerprint, hash_file('sha256', $source))) {
                $this->error('Supply the approved '.$name.' reference file.');
                return self::FAILURE;
            }
            $bytes = file_get_contents($source);
            $prepared[$name] = str_starts_with($name, 'golden-') ? (string) ImageManager::gd()->read($bytes)->orient()->toJpeg(96) : EditFiles::jpeg($bytes, 2048);
        }
        foreach ($prepared as $name => $bytes) EditFiles::put(EditRecipes::referencePath($name), $bytes);
        $this->info('The approved references are ready on the private Studio disk.');
        return self::SUCCESS;
    }
}
