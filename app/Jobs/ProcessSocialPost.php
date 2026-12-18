<?php

namespace App\Jobs;

use App\Services\SocialStudio\SocialDispatch;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessSocialPost implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public int $timeout = 420;

    public function __construct(public readonly string $id) {}

    public function uniqueId(): string
    {
        return $this->id;
    }

    public function handle(SocialDispatch $dispatch): void
    {
        $dispatch->run($this->id);
    }
}
