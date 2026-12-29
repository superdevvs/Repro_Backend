<?php

namespace App\Jobs;

use App\Exceptions\StudioProviderException;
use App\Jobs\Middleware\StudioWorkspaceLock;
use App\Models\StudioVideoRender;
use App\Models\StudioWorkspace;
use App\Services\Studio\WorkspaceProviderState;
use App\Services\StudioVideo\ClipGenerator;
use App\Services\StudioVideo\VideoBilling;
use App\Services\StudioVideo\VideoRenderer;
use App\Support\LockedWrite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Creates the videos for a video-editor workspace in short steps: generate AI clips (polling by
 * re-releasing, never sleeping, so the single studio worker stays free), then render each
 * variant/branding pair one per step. Every step is resumable from server-side checkpoints.
 */
class ProcessStudioVideo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    public int $tries = 900;

    private const POLL_SECONDS = 10;

    private const MAX_ERRORS = 5;

    private const MAX_HOURS = 6;

    // A user-approved retry keeps its provider receipts and operation ID but opens a
    // new order. Old queue messages must never finish or refund the newer attempt.
    private ?int $operationAttempt = null;

    public function __construct(public string $workspaceId, public string $operationId, ?int $operationAttempt = null)
    {
        $this->operationAttempt = $operationAttempt;
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'));
        $this->onQueue('studio');
    }

    public function middleware(): array
    {
        return [(new StudioWorkspaceLock('studio-workspace:'.$this->workspaceId))->releaseAfter(15)->expireAfter($this->timeout + 60)];
    }

    public function handle(ClipGenerator $clips, VideoRenderer $renderer): void
    {
        $workspace = StudioWorkspace::find($this->workspaceId);
        if (! $this->active($workspace)) {
            return; // Gone, replaced, or a card payment that has not been confirmed yet.
        }
        $state = new WorkspaceProviderState($workspace, $this->operationId);
        try {
            $started = $state->get('video-started') ?? tap(now()->toIso8601String(), fn ($at) => $state->put('video-started', $at));
            if (now()->diffInHours($started, true) >= self::MAX_HOURS) {
                throw new StudioProviderException('Creating the video took too long. Retry to continue; finished clips are kept.');
            }

            $progress = $clips->advance($workspace, $state);
            if (! $progress['done']) {
                $this->progress($state, 'generating', $progress, 0, 0);
                $this->release(self::POLL_SECONDS);

                return;
            }

            $renders = $this->renders($workspace);
            $pending = $renders->firstWhere('status', '!=', 'completed');
            if ($pending) {
                $done = $renders->where('status', 'completed')->count();
                $this->progress($state, 'rendering', $progress, $done, $renders->count());
                $pending->update(['status' => 'rendering', 'error' => null]);
                $meta = $renderer->render($workspace->fresh(), $pending);
                $pending->update(['status' => 'completed', 'output_path' => $meta['outputPath'], 'poster_path' => $meta['posterPath'],
                    'width' => $meta['width'], 'height' => $meta['height'], 'duration_seconds' => $meta['durationSeconds']]);
                if ($renders->where('status', '!=', 'completed')->count() > 0) {
                    $state->put('video-errors', null);
                    $this->release(1);

                    return;
                }
            }
            $this->finish($workspace, $renders->map->fresh());
        } catch (StudioProviderException $exception) {
            $this->failWorkspace($exception->getMessage());
        } catch (\Throwable $exception) {
            report($exception);
            try {
                $errors = (int) ($state->get('video-errors') ?? 0) + 1;
            } catch (StudioProviderException) {
                return; // Cancelled or replaced while this step ran.
            }
            if ($errors >= self::MAX_ERRORS) {
                $this->failWorkspace($exception instanceof \RuntimeException && str_contains($exception->getMessage(), 'Retry')
                    ? $exception->getMessage() : 'The video could not be finished. Retry to resume; finished clips are kept.');

                return;
            }
            $state->put('video-errors', $errors);
            $this->release(30 * $errors);
        }
    }

    private function active(?StudioWorkspace $workspace): bool
    {
        return $workspace && $workspace->isBusy() && ($workspace->operation['id'] ?? null) === $this->operationId
            && empty($workspace->operation['awaitingPayment'])
            && ($this->operationAttempt === null || $this->operationAttempt === ($workspace->operation['attempt'] ?? 1));
    }

    /** The queue can fail before handle() runs or exhaust its own retries. */
    public function failed(?\Throwable $exception): void
    {
        $this->failWorkspace('The video could not be processed. Retry to resume with your saved progress.');
    }

    /** One render per variant, or two when branding is "both"; created once per operation. */
    private function renders(StudioWorkspace $workspace)
    {
        $existing = StudioVideoRender::query()->where('workspace_id', $workspace->id)->where('operation_id', $this->operationId)->orderBy('variant')->orderBy('branding')->get();
        if ($existing->isNotEmpty()) {
            return $existing;
        }
        $timeline = $workspace->config['timeline'];
        $brandings = ($timeline['branding'] ?? 'unbranded') === 'both' ? ['branded', 'unbranded'] : [$timeline['branding'] ?? 'unbranded'];
        foreach (array_keys($timeline['variants']) as $index) {
            if (empty($timeline['variants'][$index]['clips'])) {
                continue;
            }
            foreach ($brandings as $branding) {
                StudioVideoRender::create([
                    'workspace_id' => $workspace->id, 'operation_id' => $this->operationId, 'variant' => $index,
                    'format' => $timeline['format'] ?? 'landscape', 'branding' => $branding,
                    'resolution' => $timeline['resolution'] ?? '1080p', 'status' => 'queued',
                ]);
            }
        }

        return $this->renders($workspace);
    }

    private function progress(WorkspaceProviderState $state, string $phase, array $clips, int $rendered, int $renders): void
    {
        $clipShare = $clips['total'] ? (15 * $clips['submitted'] + 55 * $clips['completed']) / $clips['total'] : 70;
        $state->put('video-progress', [
            'phase' => $phase === 'rendering' ? 'rendering' : ($clips['submitted'] < $clips['total'] ? 'submitting' : 'generating'),
            'total' => $clips['total'], 'submitted' => $clips['submitted'], 'completed' => $clips['completed'],
            'rendered' => $rendered, 'renders' => $renders,
            'progress' => (int) min(99, round($phase === 'rendering' ? 70 + 29 * $rendered / max(1, $renders) : $clipShare)),
        ]);
    }

    private function finish(StudioWorkspace $workspace, $renders): void
    {
        $this->mutate(function (StudioWorkspace $record) use ($renders): void {
            $history = $record->history ?? [];
            $history[] = ['id' => $this->operationId, 'type' => 'generate', 'payload' => $record->operation['payload'] ?? [],
                'completedAt' => now()->toIso8601String(), 'renderIds' => $renders->pluck('id')->all()];
            $record->history = array_slice($history, -100);
            $record->outputs = $renders->map(fn (StudioVideoRender $render) => [
                'id' => $render->id, 'mediaId' => 'video', 'kind' => 'video', 'status' => 'completed',
                'variant' => $render->variant, 'branding' => $render->branding, 'format' => $render->format,
                'resolution' => $render->resolution, 'width' => $render->width, 'height' => $render->height,
                'durationSeconds' => $render->duration_seconds, 'renderId' => $render->id,
                'version' => $record->version + 1,
            ])->values()->all();
            $record->status = 'completed';
            $record->progress = 100;
            $record->error = null;
            // Same transaction: the client is charged exactly when the videos are delivered.
            app(VideoBilling::class)->complete($record->id, $this->operationId, $renders->pluck('id')->all());
        });
    }

    private function failWorkspace(string $message): void
    {
        $this->mutate(function (StudioWorkspace $record) use ($message): void {
            StudioVideoRender::query()->where('workspace_id', $this->workspaceId)->where('operation_id', $this->operationId)
                ->where('status', '!=', 'completed')->update(['status' => 'failed', 'error' => $message]);
            $record->status = 'failed';
            $record->error = $message;
            // A retry of this operation starts a fresh time and error budget; clip checkpoints stay.
            $operation = $record->operation;
            unset($operation['providerState']['video-started'], $operation['providerState']['video-errors'], $operation['providerState']['video-progress']);
            $record->operation = $operation;
            // Release the reservation or queue the card refund in the same transaction
            // as failure. A retry must not encounter a stranded live order.
            app(VideoBilling::class)->stop($this->workspaceId, $this->operationId, 'failed');
        });
    }

    private function mutate(callable $change): void
    {
        LockedWrite::run(fn () => DB::transaction(function () use ($change): void {
            $record = StudioWorkspace::lockForUpdate()->find($this->workspaceId);
            if (! $this->active($record)) {
                return;
            }
            $change($record);
            if ($record->video_notification && in_array($record->status, ['completed', 'failed'], true)) {
                $record->video_notification = $record->video_notification + ['finishedAt' => now()->toIso8601String()];
            }
            $record->version = $record->version + 1;
            $record->save();
        }), 'studio.video.finish');
    }
}
