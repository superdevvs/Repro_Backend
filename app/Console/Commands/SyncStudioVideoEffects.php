<?php

namespace App\Console\Commands;

use App\Services\StudioVideo\EffectPresetDefinitions;
use Illuminate\Console\Command;

class SyncStudioVideoEffects extends Command
{
    protected $signature = 'studio-videos:sync-effects';

    protected $description = 'Upsert the built-in video effect presets, keeping staff enable flags and samples.';

    public function handle(): int
    {
        $this->info('Synced '.EffectPresetDefinitions::sync().' effect presets.');

        return self::SUCCESS;
    }
}
