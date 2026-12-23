<?php

namespace App\Jobs;

use App\Exceptions\FalTerminalException;
use App\Models\StudioHolidayVideo;
use App\Services\Studio\HolidayVideo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use UnexpectedValueException;

class RenderHolidayVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 120;
    public int $timeout = 360;

    public function __construct(public int $videoId)
    {
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
    }

    public function handle(HolidayVideo $service): void
    {
        $lock = Cache::store('database')->lock('holiday-video:'.$this->videoId, $this->timeout + 30);
        if (! $lock->get()) {
            $this->release(15);
            return;
        }
        try {
            $video = StudioHolidayVideo::find($this->videoId);
            if (! $video || ! in_array($video->status, ['queued', 'processing'], true)) {
                return;
            }
            if (! $service->advance($video)) {
                $this->release(15);
            }
        } catch (HttpExceptionInterface) {
            StudioHolidayVideo::stop($this->videoId, 'source_unavailable');
        } catch (FalTerminalException) {
            StudioHolidayVideo::stop($this->videoId, 'provider_rejected');
        } catch (UnexpectedValueException) {
            StudioHolidayVideo::stop($this->videoId, 'invalid_video');
        } catch (Throwable) {
            // Transient status checks or downloads retry the same receipt. Never serialize
            // provider URLs, request bodies or credentials into the failed job exception.
            if ($this->attempts() >= $this->tries) {
                StudioHolidayVideo::stop($this->videoId, 'render_unavailable');
            } else {
                $this->release(20);
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        StudioHolidayVideo::stop($this->videoId, 'worker_interrupted');
    }
}
