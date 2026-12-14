<?php

namespace App\Jobs;

use App\Services\Shoots\IguideThreeDArchive;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

final class IngestIguideThreeDArchive implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 75;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public array $backoff = [30, 120];

    public function __construct(public readonly int $shootId, public readonly string $revision)
    {
        $this->onQueue(config('shoot_3d_plans.queue'));
    }

    public function uniqueId(): string
    {
        return "{$this->shootId}:{$this->revision}";
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('database');
    }

    public function handle(IguideThreeDArchive $archives): void
    {
        try {
            $archives->ingest($this->shootId, $this->revision);
        } catch (Throwable) {
            // Never include provider authentication or private archive paths in a queue failure.
            throw new RuntimeException('iguide_3d_archive_unavailable');
        }
    }
}
