<?php

namespace App\Console\Commands;

use App\Models\Shoot;
use App\Services\Shoots\GeneratedThreeDPlans;
use App\Services\Shoots\ThreeDPlanConverter;
use App\Services\Shoots\ThreeDPlanSources;
use Illuminate\Console\Command;

class BackfillShootThreeDPlans extends Command
{
    protected $signature = 'shoots:3d-plans {--shoot-id=* : Shoot IDs to check} {--apply : Queue eligible plans} {--check-worker : Verify the isolated parser runtime}';

    protected $description = 'Check specified shoots for 3D Plan generation and optionally queue them';

    public function handle(ThreeDPlanSources $sources, GeneratedThreeDPlans $plans, ThreeDPlanConverter $converter): int
    {
        if ($this->option('check-worker')) {
            return $this->checkWorker($converter);
        }
        $ids = array_values(array_unique($this->option('shoot-id')));
        if ($ids === [] || count($ids) > 100 || array_filter($ids, fn (string $id) => ! preg_match('/^[1-9]\d{0,15}$/D', $id))) {
            $this->error('Provide one to 100 shoot IDs via --shoot-id.');

            return self::INVALID;
        }

        foreach ($ids as $id) {
            $shoot = Shoot::find((int) $id);
            if (! $shoot) {
                $this->line("#{$id} Shoot unavailable");
                continue;
            }

            if (! $sources->enabledFor((int) $id)) {
                $this->line("#{$id} 3D Plan generation disabled");
                continue;
            }

            if ($this->option('apply')) {
                $status = $plans->refresh((int) $id)?->status ?? 'no eligible source';
            } else {
                $selection = $sources->select($shoot);
                $status = $selection ? ($selection['error'] ?? 'eligible') : 'no eligible source';
            }
            $this->line("#{$id} {$status}");
        }

        return self::SUCCESS;
    }

    private function checkWorker(ThreeDPlanConverter $converter): int
    {
        if (! $converter->verifyRuntime()) {
            $this->error('The 3D Plan parser could not start inside its sandbox. Check Bubblewrap, the Python runtime and PDFium.');

            return self::FAILURE;
        }

        $this->info('3D Plan parser sandbox and PDFium are ready.');

        return self::SUCCESS;
    }
}
