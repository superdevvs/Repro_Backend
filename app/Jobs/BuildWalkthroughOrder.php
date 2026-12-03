<?php

namespace App\Jobs;

use App\Services\Shoots\WalkthroughOrderService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Throwable;

class BuildWalkthroughOrder implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 480;

    public bool $failOnTimeout = true;

    public function __construct(public string $proposalId)
    {
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
    }

    public function handle(WalkthroughOrderService $orders): void
    {
        $orders->process($this->proposalId);
    }

    public function failed(Throwable $exception): void
    {
        app(WalkthroughOrderService::class)->fail($this->proposalId, $exception);
    }
}
