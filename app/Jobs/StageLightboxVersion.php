<?php

namespace App\Jobs;

use App\Models\LightboxAiEdit;
use App\Services\LightboxAi\EditPublisher;
use App\Support\LockedWrite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class StageLightboxVersion implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 2;
    public int $timeout = 240;
    public int $backoff = 20;

    public function __construct(public int $editId, public int $expected, public bool $undo, public ?int $approvedWidth = null, public ?int $approvedHeight = null)
    {
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
    }

    public function handle(EditPublisher $publisher): void
    {
        $publisher->stage(LightboxAiEdit::findOrFail($this->editId), $this->expected, $this->undo, $this->approvedWidth, $this->approvedHeight);
    }

    public function failed(?\Throwable $exception): void
    {
        LockedWrite::run(fn () => LightboxAiEdit::whereKey($this->editId)->where('status', 'publishing')
            ->where('phase', $this->undo ? 'undoing' : 'saving')->update(['status' => $this->undo ? 'published' : 'ready',
                'phase' => $this->undo ? 'published' : 'ready', 'error' => 'The gallery update could not finish. Reopen the photo to review its current version.']), 'lightbox.stage.failed');
    }
}
