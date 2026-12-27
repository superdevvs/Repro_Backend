<?php

namespace App\Services\StudioVideo;

use App\Exceptions\FalTerminalException;
use App\Exceptions\StudioProviderException;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\FalService;
use App\Services\Studio\WorkspaceMediaService;
use App\Services\Studio\WorkspaceProviderState;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Advance the existing Studio queue once. Never wait for fal or retry a paid POST in the worker. */
final class ContinuousReelGenerator
{
    public function __construct(
        private FalService $fal,
        private WorkspaceMediaService $media,
        private ContinuousReelMedia $delivery,
    ) {}

    public function advance(StudioWorkspace $workspace, WorkspaceProviderState $state, array $spec): bool
    {
        $fingerprint = $spec['fingerprint'];
        $reservation = $workspace->operation['continuous'] ?? [];
        if (($reservation['fingerprint'] ?? null) !== $fingerprint) {
            throw new StudioProviderException('The approved take has changed. Reopen the Reel and review the photos before ordering.');
        }
        $loop = $spec['loop'] ?? false;
        $key = 'muse-'.$fingerprint;
        $returnKey = 'muse-return-'.$fingerprint;
        $body = $this->checkpoint($state, $key, ContinuousReel::MODEL);
        $ending = $loop ? $this->checkpoint($state, $returnKey, ContinuousReel::RETURN_MODEL) : null;
        if ($ending && ! $body) {
            throw new StudioProviderException('The original Reel receipt is missing. An administrator must check the existing order.', true);
        }

        try {
            $disk = ContinuousReelFiles::disk();
            if ($disk->exists(ClipPlanner::clipPath($workspace, $fingerprint))
                && $disk->exists(ClipPlanner::framePath($workspace, $fingerprint))) {
                $this->authorize($workspace);

                return true;
            }
            if (! $body) {
                $this->preflight($workspace, $state, $reservation);
                $this->submit($state, $key, ContinuousReel::MODEL, [
                    'duration' => $loop ? ContinuousReel::BODY_SECONDS : ContinuousReel::SECONDS,
                    'aspect_ratio' => '9:16', 'resolution' => '720p',
                    'prompt' => $spec['prompt'], 'reference_image_urls' => $this->references($workspace, $spec),
                ]);

                return false;
            }
            if ($ending) {
                // Once the return has a receipt, only poll it. Resolve fresh delivery URLs
                // when both jobs are complete instead of storing signed URLs in checkpoints.
                $endingUrl = $this->result($ending);
                if ($endingUrl === null) {
                    return false;
                }
                $url = $this->fal->modelVideoResult($body['model'], $body['id']);
                $this->authorize($workspace);
                $this->delivery->receiveLoop($workspace, $state, $fingerprint, $url, $endingUrl);

                return true;
            }
            $url = $this->result($body);
            if ($url === null) {
                return false;
            }
            if ($loop) {
                $this->preflight($workspace, $state, $reservation);
                [$first, $last] = $this->delivery->loopFrames($url);
                $state->assertSubmissionAllowed();
                $this->submit($state, $returnKey, ContinuousReel::RETURN_MODEL, [
                    'start_image_url' => $this->fal->uploadImage($last, 'image/jpeg'),
                    'end_image_url' => $this->fal->uploadImage($first, 'image/jpeg'),
                    'duration' => (string) ContinuousReel::RETURN_SECONDS, 'prompt' => $spec['returnPrompt'],
                ]);

                return false;
            }
            // A rep's assignment or a release may have changed while the order was running.
            $this->authorize($workspace);
            $this->delivery->receive($workspace, $state, $fingerprint, $url);

            return true;
        } catch (FalTerminalException $exception) {
            throw new StudioProviderException('The Reel could not be generated. '.$exception->getMessage());
        }
    }

    private function checkpoint(WorkspaceProviderState $state, string $key, string $model): ?array
    {
        $saved = $state->get($key);
        if ($saved !== null && (! empty($saved['submitting']) || ($saved['model'] ?? null) !== $model
            || ! is_string($saved['id'] ?? null) || $saved['id'] === '')) {
            throw new StudioProviderException('The Reel submission was not confirmed. An administrator must reconcile the existing request before another attempt.', true);
        }

        return $saved;
    }

    private function preflight(StudioWorkspace $workspace, WorkspaceProviderState $state, array $reservation): void
    {
        if (! ContinuousReel::available()) {
            throw new StudioProviderException('Continuous generation is paused. Your photos and approved direction are saved.');
        }
        if ($reservation['reuse']) {
            throw new StudioProviderException('The saved take is missing. Review the updated order before generating it again.');
        }
        $this->authorize($workspace);
        $state->assertSubmissionAllowed();
        ContinuousReelFiles::prepare($workspace);
    }

    private function submit(WorkspaceProviderState $state, string $key, string $model, array $payload): void
    {
        $state->assertSubmissionAllowed();
        $receipt = (string) Str::uuid();
        $state->put($key, ['submitting' => true, 'receiptId' => $receipt]);
        try {
            $id = $this->fal->submitModel($model, $payload);
        } catch (FalTerminalException $exception) {
            // Only a definitive rejection is safe to revisit on a new user-approved checkout.
            $state->put($key, null);
            throw $exception;
        }
        $checkpoint = ['id' => $id, 'model' => $model];
        // Write each accepted request independently before updating the workspace in SQLite.
        $state->saveReceipt($key, $receipt, $checkpoint);
        $state->put($key, $checkpoint);
    }

    private function result(array $checkpoint): ?string
    {
        $status = $this->fal->modelStatus($checkpoint['model'], $checkpoint['id']);
        if (in_array($status, ['IN_QUEUE', 'IN_PROGRESS', 'QUEUED', 'PENDING'], true)) {
            return null;
        }
        if ($status !== 'COMPLETED') {
            throw new StudioProviderException('The provider did not complete this Reel. Review the source photos before ordering another take.');
        }

        return $this->fal->modelVideoResult($checkpoint['model'], $checkpoint['id']);
    }

    private function authorize(StudioWorkspace $workspace): void
    {
        try {
            $owner = User::findOrFail($workspace->created_by);
            if (! $owner->isAccountEligibleForAuthentication()) {
                throw new AuthorizationException;
            }
            $this->media->authorizeWorkspace($workspace);
            ContinuousReel::assertSources($workspace->config['timeline'], $workspace->media, $owner);
        } catch (AuthorizationException|ValidationException|ModelNotFoundException|HttpExceptionInterface) {
            throw new StudioProviderException('The Reel photos are no longer available to this account. Review the selection and access.');
        }
    }

    private function references(StudioWorkspace $workspace, array $spec): array
    {
        $images = [];
        if ($spec['portrait']) {
            $images[] = $this->fal->uploadImage(VideoPresenter::image($workspace->created_by, $spec['portrait']), 'image/jpeg');
        }
        $items = collect($workspace->media)->keyBy('id');
        foreach ($spec['references'] as $id) {
            // Send whole, orientation-corrected photos. A center crop hides the openings connecting adjacent rooms.
            $images[] = $this->fal->uploadImage(SourceFrame::whole($this->media->bytes($items->get($id))), 'image/jpeg');
        }

        if ($spec['floorplan']) {
            $bytes = $this->media->bytes(['fileId' => $spec['floorplan'], 'kind' => 'image']);
            $images[] = $this->fal->uploadImage(SourceFrame::whole($bytes), 'image/jpeg');
        }

        return $images;
    }
}
