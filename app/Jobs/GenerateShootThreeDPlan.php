<?php

namespace App\Jobs;

use App\Services\Shoots\GeneratedThreeDPlans;
use App\Services\Shoots\ThreeDPlanConverter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

class GenerateShootThreeDPlan implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 150;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 600;

    public array $backoff = [30, 120];

    public function __construct(public int $shootId, public string $generationId)
    {
        $this->onQueue(config('shoot_3d_plans.queue'));
    }

    public function uniqueId(): string
    {
        return $this->shootId.':'.$this->generationId;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('database');
    }

    public function handle(GeneratedThreeDPlans $plans, ThreeDPlanConverter $converter): void
    {
        $plans->generate($this->shootId, $this->generationId, $converter);
    }

    public function failed(): void
    {
        app(GeneratedThreeDPlans::class)->markFailed($this->shootId, $this->generationId);
    }
}
