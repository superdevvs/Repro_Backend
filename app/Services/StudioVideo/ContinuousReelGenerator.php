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
        $key = 'muse-'.$fingerprint;
        $checkpoint = $state->get($key);
        if (! empty($checkpoint['submitting'])) {
            throw new StudioProviderException('The Reel submission was not confirmed. An administrator must reconcile the existing request before another attempt.', true);
        }

        try {
            $disk = ContinuousReelFiles::disk();
            if ($disk->exists(ClipPlanner::clipPath($workspace, $fingerprint))
                && $disk->exists(ClipPlanner::framePath($workspace, $fingerprint))) {
                $this->authorize($workspace);

                return true;
            }
            if (! isset($checkpoint['id'])) {
                if (! ContinuousReel::available()) {
                    throw new StudioProviderException('Continuous generation is paused. Your photos and approved direction are saved.');
                }
                if ($reservation['reuse']) {
                    throw new StudioProviderException('The saved take is missing. Review the updated order before generating it again.');
                }
                $this->authorize($workspace);
                $state->assertSubmissionAllowed();
                ContinuousReelFiles::prepare($workspace);
                $references = $this->references($workspace, $spec);
                $state->assertSubmissionAllowed();
                $receipt = (string) Str::uuid();
                $state->put($key, ['submitting' => true, 'receiptId' => $receipt]);
                try {
                    $id = $this->fal->submitModel(ContinuousReel::MODEL, [
                        'duration' => ContinuousReel::SECONDS, 'aspect_ratio' => '9:16', 'resolution' => '720p',
                        'prompt' => $spec['prompt'], 'reference_image_urls' => $references,
                    ]);
                } catch (FalTerminalException $exception) {
                    // A definitive rejection is safe to revisit on a new user-approved checkout.
                    $state->put($key, null);
                    throw $exception;
                }
                $checkpoint = ['id' => $id, 'model' => ContinuousReel::MODEL];
                // An independent receipt can recover an accepted request if SQLite is contended.
                $state->saveReceipt($key, $receipt, $checkpoint);
                $state->put($key, $checkpoint);

                return false;
            }
            $id = $checkpoint['id'];
            $model = $checkpoint['model'];
            $status = $this->fal->modelStatus($model, $id);
            if (in_array($status, ['IN_QUEUE', 'IN_PROGRESS', 'QUEUED', 'PENDING'], true)) {
                return false;
            }
            if ($status !== 'COMPLETED') {
                throw new StudioProviderException('The provider did not complete this Reel. Review the source photos before ordering another take.');
            }
            $url = $this->fal->modelVideoResult($model, $id);
            // A rep's assignment or a release may have changed while the order was running.
            $this->authorize($workspace);
            $this->delivery->receive($workspace, $state, $fingerprint, $url);

            return true;
        } catch (FalTerminalException $exception) {
            throw new StudioProviderException('The Reel could not be generated. '.$exception->getMessage());
        }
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
