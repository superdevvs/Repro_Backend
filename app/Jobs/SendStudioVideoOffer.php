<?php

namespace App\Jobs;

use App\Services\MarketingStudio\VideoInterestOffer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

final class SendStudioVideoOffer implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $interestId)
    {
        $this->onConnection('database')->onQueue('default');
    }

    public function handle(VideoInterestOffer $offer): void
    {
        $offer->deliver($this->interestId);
    }

    public function failed(?\Throwable $exception): void
    {
        app(VideoInterestOffer::class)->failed($this->interestId);
    }
}
