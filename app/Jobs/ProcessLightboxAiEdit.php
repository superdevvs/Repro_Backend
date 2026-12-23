<?php

namespace App\Jobs;

use App\Exceptions\{EnhancementInputException, FalTerminalException, LawnSelectionRequired, OpenAiImageException, StudioProviderException};
use App\Models\LightboxAiEdit;
use App\Services\LightboxAi\{EditProgress, RenderEdit};
use App\Services\Studio\HolidayVideo;
use App\Support\LockedWrite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class ProcessLightboxAiEdit implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 700;
    public int $timeout = 1800;

    public function __construct(public int $editId)
    {
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
    }

    public function handle(RenderEdit $render): void
    {
        $lock = Cache::store('database')->lock('lightbox:render:'.$this->editId, $this->timeout + 30);
        if (! $lock->get()) { $this->release(12); return; }
        try {
            $edit = LightboxAiEdit::find($this->editId);
            // Recover a worker exit between committing the finished still and enqueuing the optional clip.
            if ($edit && $edit->includesHolidayVideo() && $edit->usable() && ! $edit->private_bytes_deleted_at) {
                HolidayVideo::enqueue($edit);
                return;
            }
            if (! $edit || ! in_array($edit->status, LightboxAiEdit::ACTIVE, true)) return;
            $progress = new EditProgress($edit);
            $age = now()->timestamp - $edit->created_at->timestamp;
            if ($age >= 86400) {
                $this->stop($progress, 'The edit could not be confirmed within 24 hours. Your use was returned.');
                return;
            }
            if (! $render->advance($progress)) {
                if ($age > 1800) $this->reconcile($progress);
                else $this->release(10);
            }
        } catch (LockTimeoutException) {
            $this->release(12);
        } catch (HttpExceptionInterface|ModelNotFoundException) {
            if (isset($progress)) $this->stop($progress, 'The source photo or your access has changed.');
        } catch (EnhancementInputException $e) {
            if (isset($progress)) $this->stop($progress, $e->getMessage(), $e instanceof LawnSelectionRequired);
        } catch (FalTerminalException $e) {
            if (! isset($progress)) throw $e;
            if ($progress->get('generation')['id'] ?? null) {
                if (! $e->canDiscardRequest()) { $this->reconcile($progress); return; }
            }
            $this->stop($progress, 'The image service could not complete this edit.');
        } catch (StudioProviderException|OpenAiImageException $e) {
            if (! isset($progress)) throw $e;
            if ($e->ambiguous) $this->reconcile($progress);
            else $this->stop($progress, $e->getMessage());
        } catch (Throwable $e) {
            if (! isset($progress)) throw $e;
            $edit->refresh();
            if (! in_array($edit->status, LightboxAiEdit::ACTIVE, true)) return;
            $hasReceipt = $progress->get('autoenhance') || $progress->get('generation') || $progress->get('lawn_segmentation');
            $failures = ($progress->get('errors')['count'] ?? 0) + 1;
            $progress->receipt('errors', ['count' => $failures]);
            if ($hasReceipt && $failures >= 3) $this->reconcile($progress);
            elseif ($failures >= 5) $this->stop($progress, 'The source could not be prepared. Your use was returned.');
            else $this->release(10 * $failures);
        } finally {
            $lock->release();
        }
    }

    private function stop(EditProgress $progress, string $message, bool $needsRegions = false): void
    {
        $progress->edit->refresh();
        if (in_array($progress->edit->status, LightboxAiEdit::ACTIVE, true)) {
            $failure = ['status' => 'failed', 'phase' => 'failed', 'quota_state' => 'released', 'error' => $message];
            if ($needsRegions) $failure['provider_state'] = array_replace($progress->edit->provider_state ?? [], ['needs_regions' => true]);
            $progress->write($failure);
        }
    }

    private function reconcile(EditProgress $progress): void
    {
        $progress->write(['status' => 'reconciling', 'phase' => 'reconciling',
            'error' => 'Checking the existing provider request. You can close the viewer and return later.']);
        $this->release(300);
    }

    public function failed(?Throwable $exception): void
    {
        $row = LightboxAiEdit::find($this->editId);
        if (! $row || ! in_array($row->status, LightboxAiEdit::ACTIVE, true)) return;
        $state = $row->provider_state ?? [];
        $pending = (isset($state['autoenhance']) || isset($state['generation']) || isset($state['lawn_segmentation'])) && $row->created_at->gt(now()->subDay());
        LockedWrite::run(fn () => LightboxAiEdit::whereKey($row->id)->whereIn('status', LightboxAiEdit::ACTIVE)
            ->update(['status' => $pending ? 'reconciling' : 'failed', 'phase' => $pending ? 'reconciling' : 'failed',
                'quota_state' => $pending ? 'reserved' : 'released', 'error' => $pending
                    ? 'The provider request is being reconciled.' : 'The edit could not finish. Your use was returned.']), 'lightbox-ai.failed');
    }
}
