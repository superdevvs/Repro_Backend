<?php

namespace App\Jobs;

use App\Models\{Shoot, ShootFile, User};
use App\Services\LightboxAi\{EditAccess, EditFiles, EditSources};
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\{ShouldBeUnique, ShouldQueue};
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

class PrepareLightboxSelection implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;
    public int $uniqueFor = 1900;
    public int $tries = 3;
    public array $backoff = [5, 15];

    public function __construct(public int $actorId, public int $shootId, public int $fileId, public string $signature)
    {
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
    }

    public function uniqueId(): string
    {
        return $this->actorId.'|'.$this->shootId.'|'.$this->signature;
    }

    public function failureKey(): string
    {
        return 'lightbox:selection:failed:'.$this->uniqueId();
    }

    public function handle(EditAccess $access, EditSources $sources): void
    {
        $actor = User::find($this->actorId);
        if (! $actor || ! $actor->isAccountEligibleForAuthentication()) return;
        $shoot = Shoot::findOrFail($this->shootId);
        $file = ShootFile::findOrFail($this->fileId);
        $members = $access->members($actor, $shoot, $file);
        if ($access->snapshot($members)['signature'] !== $this->signature) return;
        $path = EditSources::selectionPath($this->shootId, $this->signature);
        if (EditFiles::disk()->exists($path)) return;
        $neutral = $sources->prepare($this->shootId, $this->signature, $members);
        EditFiles::put($path, EditFiles::jpeg(EditFiles::disk()->get($neutral), 1600));
    }

    public function failed(?Throwable $exception): void
    {
        Cache::store('database')->put($this->failureKey(), true, now()->addMinutes(2));
    }
}
