<?php

namespace App\Services\StudioVideo;

use App\Exceptions\FalTerminalException;
use App\Exceptions\StudioProviderException;
use App\Models\StudioWorkspace;
use App\Services\FalService;
use App\Services\Studio\WorkspaceMediaService;
use App\Services\Studio\WorkspaceProviderState;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * One non-blocking step of AI clip generation: submit what can be submitted, collect what has
 * finished, and report progress. Request ids are checkpointed so a retry never pays twice; an
 * unconfirmed submission stops for an administrator instead of guessing.
 */
class ClipGenerator
{
    public function __construct(private FalService $fal, private WorkspaceMediaService $media, private ClipPlanner $planner, private FitFrameCheck $fitCheck) {}

    /** @return array{done: bool, total: int, submitted: int, completed: int} */
    public function advance(StudioWorkspace $workspace, WorkspaceProviderState $state): array
    {
        $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
        $specs = $this->planner->plan($workspace);
        if (isset($workspace->config['timeline']['continuousReel'])) {
            $done = app(ContinuousReelGenerator::class)->advance($workspace, $state, reset($specs));

            return ['done' => $done, 'total' => 1, 'submitted' => 1, 'completed' => (int) $done];
        }
        $total = count($specs);
        $submitted = $completed = 0;
        $number = 0;
        foreach ($specs as $fingerprint => $spec) {
            $number++;
            if ($disk->exists(ClipPlanner::clipPath($workspace, $fingerprint))) {
                $submitted++;
                $completed++;

                continue;
            }
            $ready = true;
            foreach (['start', 'end'] as $side) {
                if (isset($spec[$side]['fit']) && ! $this->fitReady($workspace, $state, $spec[$side], $number)) {
                    $ready = false;

                    continue;
                }
                if (isset($spec[$side]['frame']) && ! $this->frameReady($workspace, $state, $spec[$side], $spec['format'], $number)) {
                    $ready = false;
                }
            }
            if (! $ready) {
                continue;
            }
            $key = 'clip-'.$fingerprint;
            $model = (string) config('studio_videos.clip_model');
            $id = $this->once($state, $key, $number, fn () => $this->fal->submitModel($model, ClipPlanner::clipPayload(
                $spec,
                $this->reachable($workspace, $spec['start'], $spec['format']),
                $spec['end'] ? $this->reachable($workspace, $spec['end'], $spec['format']) : null,
            )));
            $submitted++;
            if ($this->finished($state, $key, $number, $model, $id)) {
                $url = $this->guard($state, $key, $number, fn () => $this->fal->modelVideoResult($model, $id));
                $disk->put(ClipPlanner::clipPath($workspace, $fingerprint), $this->download($url, $number));
                $state->saveRequest($key, null);
                $completed++;
            }
        }

        // Plain photos in a full-width reel: one extended frame per photo, however many clips show it.
        $stills = [];
        foreach ($this->planner->stills($workspace) as $side) {
            $stills[$side['fit']['key']] ??= $side;
        }
        foreach ($stills as $side) {
            $total++;
            $number++;
            if ($this->fitReady($workspace, $state, $side, $number)) {
                $submitted++;
                $completed++;
            } elseif ($state->requestId('fit-'.$side['fit']['key'])) {
                $submitted++;
            }
        }

        return ['done' => $completed === $total, 'total' => $total, 'submitted' => $submitted, 'completed' => $completed];
    }

    private function frameReady(StudioWorkspace $workspace, WorkspaceProviderState $state, array $side, string $format, int $number): bool
    {
        $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
        $path = ClipPlanner::framePath($workspace, $side['frame']['key']);
        if ($disk->exists($path)) {
            return true;
        }
        $key = 'frame-'.$side['frame']['key'];
        $model = (string) config('studio_videos.frame_model');
        $id = $this->once($state, $key, $number, function () use ($workspace, $side, $format, $model) {
            $portrait = $side['frame']['presenter']['assetId'] ?? null;
            $reference = $portrait ? VideoPresenter::image($workspace->created_by, $portrait) : null;
            $images = [$this->fal->uploadImage($this->photo($workspace, $side, $format), 'image/jpeg')];
            if ($reference !== null) {
                $images[] = $this->fal->uploadImage($reference, 'image/jpeg');
            }

            return $this->fal->submitModel($model, [
                'prompt' => $side['frame']['prompt'],
                'image_urls' => $images,
                'num_images' => 1,
                'output_format' => 'jpeg',
            ]);
        });
        if (! $this->finished($state, $key, $number, $model, $id)) {
            return false;
        }
        $url = $this->guard($state, $key, $number, fn () => $this->fal->modelImageResult($model, $id));
        $disk->put($path, $this->download($url, $number));
        $state->saveRequest($key, null);

        return true;
    }

    /**
     * A reel's full-width frame: the image model extends the whole photo above and below. Photos that
     * are already tall are left alone (decided once and remembered). Each result is checked; a wrong one
     * is thrown away and made again, and after the last attempt the photo is cut to the frame instead.
     */
    private function fitReady(StudioWorkspace $workspace, WorkspaceProviderState $state, array $side, int $number): bool
    {
        $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
        $path = ClipPlanner::framePath($workspace, $side['fit']['key']);
        $key = 'fit-'.$side['fit']['key'];
        if ($disk->exists($path) || $state->get('skip-'.$key)) {
            return true;
        }
        $bytes = null;
        if (! $state->requestId($key) && ! $state->get('submitting-'.$key)) {
            $bytes = $this->original($workspace, $side);
            if (! SourceFrame::needsExtending($bytes)) {
                $state->put('skip-'.$key, true);

                return true;
            }
        }
        $model = (string) config('studio_videos.frame_model');
        $id = $this->once($state, $key, $number, fn () => $this->fal->submitModel($model, [
            'prompt' => $side['fit']['prompt'],
            'image_urls' => [$this->fal->uploadImage(SourceFrame::whole($bytes ?? $this->original($workspace, $side)), 'image/jpeg')],
            'num_images' => 1,
            'output_format' => 'jpeg',
            'aspect_ratio' => '9:16',
        ]));
        if (! $this->finished($state, $key, $number, $model, $id)) {
            return false;
        }
        $url = $this->guard($state, $key, $number, fn () => $this->fal->modelImageResult($model, $id));
        $frame = $this->download($url, $number);
        $state->saveRequest($key, null);
        $problem = $this->fitCheck->problem($bytes ?? $this->original($workspace, $side), $frame);
        if ($problem === null) {
            $disk->put($path, $frame);

            return true;
        }
        $tries = (int) ($state->get('tries-'.$key) ?? 0) + 1;
        if ($tries >= max(1, (int) config('studio_videos.fit.attempts', 3))) {
            $state->put('skip-'.$key, $problem);

            return true;
        }
        $state->put('tries-'.$key, $tries);

        return false;
    }

    /** Submit at most once per checkpoint key. */
    private function once(WorkspaceProviderState $state, string $key, int $number, callable $submit): string
    {
        if ($id = $state->requestId($key)) {
            return $id;
        }
        if ($state->get('submitting-'.$key)) {
            throw new StudioProviderException("Clip {$number} was sent to the video service but not confirmed. An administrator must check it before it is sent again.", true);
        }
        $state->assertSubmissionAllowed();
        $state->put('submitting-'.$key, true);
        try {
            $id = $submit();
        } catch (FalTerminalException $exception) {
            $state->put('submitting-'.$key, null);
            throw new StudioProviderException("Clip {$number} could not be created: ".$exception->getMessage());
        }
        $state->saveRequest($key, $id);
        $state->put('submitting-'.$key, null);

        return $id;
    }

    private function finished(WorkspaceProviderState $state, string $key, int $number, string $model, string $id): bool
    {
        return $this->guard($state, $key, $number, fn () => $this->fal->modelStatus($model, $id)) === 'COMPLETED';
    }

    /** A request fal has rejected or lost is dropped so the retry creates a fresh one. */
    private function guard(WorkspaceProviderState $state, string $key, int $number, callable $call): mixed
    {
        try {
            return $call();
        } catch (FalTerminalException $exception) {
            if ($exception->canDiscardRequest()) {
                $state->saveRequest($key, null);
            }
            throw new StudioProviderException("Clip {$number} could not be created: ".$exception->getMessage());
        }
    }

    private function reachable(StudioWorkspace $workspace, array $side, string $format): string
    {
        if (isset($side['frame'])) {
            // The image model may answer in a slightly different shape; cut it back to the video's.
            $bytes = SourceFrame::cut(Storage::disk(config('studio_videos.disk', 'studio_videos'))->get(ClipPlanner::framePath($workspace, $side['frame']['key'])), $format);
        } else {
            $bytes = $this->photo($workspace, $side, $format);
        }

        return $this->fal->uploadImage($bytes, 'image/jpeg');
    }

    /** The photo cut to the frame the video shows, so the clip comes back in the video's shape. */
    private function photo(StudioWorkspace $workspace, array $side, string $format): string
    {
        if (isset($side['fit'])) {
            $disk = Storage::disk(config('studio_videos.disk', 'studio_videos'));
            $path = ClipPlanner::framePath($workspace, $side['fit']['key']);
            if ($disk->exists($path)) {
                return SourceFrame::cut($disk->get($path), $format);
            }
        }

        return SourceFrame::cut($this->original($workspace, $side), $format, $side['crop'] ?? null);
    }

    private function original(StudioWorkspace $workspace, array $side): string
    {
        $item = collect($workspace->media ?? [])->firstWhere('id', $side['mediaId']);
        if (! $item) {
            throw new StudioProviderException('A photo used in the video is no longer in this project. Add it back or remove it from the timeline.');
        }

        return $this->media->bytes($item);
    }

    private function download(string $url, int $number): string
    {
        if (! str_starts_with($url, 'https://')) {
            throw new StudioProviderException("Clip {$number} came back from the video service in an unexpected form. Retry to fetch it again.");
        }
        $response = Http::timeout(180)->retry(2, 1000, throw: false)->get($url);
        if (! $response->successful() || $response->body() === '') {
            throw new \RuntimeException("Clip {$number} finished but could not be downloaded yet.");
        }

        return $response->body();
    }
}
