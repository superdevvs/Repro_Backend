<?php

namespace App\Services\Studio;

use App\Exceptions\FalTerminalException;
use App\Exceptions\OpenAiImageException;
use App\Exceptions\StudioProviderException;
use App\Models\StudioWorkspace;
use App\Services\FalService;
use App\Services\Studio\Providers\OpenAiImageProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class WorkspaceImageOperations
{
    public function __construct(private StudioProviderSettings $settings, private FalService $fal, private OpenAiImageProvider $openai) {}

    public function edit(StudioWorkspace $workspace, string $operationId, array $item, string $source, string $prompt, array $references = [], ?array $routeOverride = null): string
    {
        $state = new WorkspaceProviderState($workspace, $operationId);
        $service = $workspace->operation['type'] === 'revision' ? 'revision' : $workspace->preset_id;
        $route = $routeOverride ?? $state->route($service);
        if (($route['provider'] ?? '') === 'virtualstagingai') {
            throw new StudioProviderException('Virtual staging runs through its own staging service.');
        }
        $referenceRoute = in_array($route['provider'], ['autoenhance', 'fotello'], true) ? $state->route('revision') : $route;
        if ($references && $referenceRoute['provider'] !== 'openai' && $referenceRoute['model'] !== 'fal-ai/nano-banana-pro/edit') {
            throw new StudioProviderException('Reference photos are not supported by the selected editing service. Ask an administrator to choose a compatible service.');
        }
        if ($route['provider'] === 'autoenhance') {
            $enhanced = app(WorkspaceAutoenhance::class)->run($workspace, $operationId, $item, $source, $service);
            if (trim((string) ($workspace->config['prompt'] ?? '')) !== '' || $references || $this->legacyAdjustments($workspace)) {
                $item['id'] .= '-refine';

                return $this->edit($workspace, $operationId, $item, $enhanced, $prompt, $references, $state->route('revision'));
            }

            return $enhanced;
        }
        // Free-text and twilight effects retain their specialist editor after photo enhancement.
        $preciseDeclutter = ($workspace->operation['recipeVersion'] ?? null) === \App\Services\ListingStudio\ListingStudioPaidRecipe::VERSION
            && (($service === 'revision' && ($workspace->operation['payload']['prompt'] ?? null) === \App\Services\ListingStudio\ListingStudioPaidRecipe::DECLUTTER_PROMPT)
                || ($service === 'decluttering' && ($workspace->operation['presetPrompt'] ?? null) === \App\Services\ListingStudio\ListingStudioPaidRecipe::DECLUTTER_PROMPT));
        // A seasonal edit must start with the actual photo, without a sky or lawn replacement.
        if ($routeOverride === null && $route['provider'] !== 'fotello' && ! $workspace->isVideo()
            && empty($workspace->operation['payload']['customEdit']) && ! $preciseDeclutter && $service !== 'holiday') {
            $enhanceService = ($workspace->operation['recipeVersion'] ?? null) === \App\Services\ListingStudio\ListingStudioPaidRecipe::VERSION && $workspace->preset_id === 'green-grass' ? 'green-grass' : 'listing-ready';
            $source = app(WorkspaceAutoenhance::class)->run($workspace, $operationId, $item, $source, $enhanceService);
        }
        if ($route['provider'] === 'fotello') {
            if ($service !== 'full-shoot') {
                throw new StudioProviderException('Start a new photo edit to use the configured photo enhancement service.');
            }
            $enhanced = app(WorkspacePhotoEnhancement::class)->run($workspace, $operationId, $item, $source, $route);

            return $this->refineEnhanced($workspace, $operationId, $item, $enhanced, $prompt, $references);
        }
        if ($route['provider'] === 'openai') {
            return $this->openAiOnce($workspace, $state, $item['id'], $source, $prompt, $route, $references);
        }
        if ($references && $route['model'] !== 'fal-ai/nano-banana-pro/edit') {
            throw new StudioProviderException('Reference photos are not supported by the selected editing service. Ask an administrator to choose a compatible service.');
        }
        $data = fn ($bytes) => 'data:image/jpeg;base64,'.base64_encode($bytes);
        if ($route['model'] === 'fal-ai/nano-banana-pro/edit') {
            $payload = ['image_urls' => array_map($data, [$source, ...$references]), 'prompt' => $prompt, 'num_images' => 1, 'aspect_ratio' => 'auto', 'resolution' => '2K', 'output_format' => 'png', 'limit_generations' => true];
            $url = $this->falOnce($state, $item['id'], $route['model'], $payload);
        } else {
            $legacy = $route['model'] === config('services.fal.image_model', 'fal-ai/flux-kontext/dev') ? ['source' => $source, 'prompt' => $prompt] : null;
            $url = $this->falOnce($state, $item['id'], $route['model'], ['image_url' => $data($source), 'prompt' => $prompt, 'num_images' => 1, 'output_format' => 'jpeg'], $legacy);
        }

        return $this->download($url);
    }

    public function outpaint(StudioWorkspace $workspace, string $operationId, string $mediaId, string $source, string $ratio, array $expansion): string
    {
        $state = new WorkspaceProviderState($workspace, $operationId);
        $route = $state->route('outpaint');
        $fallback = $route['fallback'] ?? null;
        if ($route['provider'] === 'openai' || $state->get('fallback-'.$mediaId)) {
            return $this->openAiOnce($workspace, $state, $mediaId, $source, '', $route['provider'] === 'openai' ? $route : $fallback, [], $ratio);
        }
        // Missing configuration is known before submission and cannot duplicate a charged request.
        if (! filled($this->settings->credentials('fal')['api_key'] ?? null) && ! $state->requestId($mediaId) && ! $state->get('fal-submitting-'.$mediaId) && $fallback && $this->openai->configured()) {
            $state->put('fallback-'.$mediaId, true);

            return $this->openAiOnce($workspace, $state, $mediaId, $source, '', $fallback, [], $ratio);
        }
        try {
            $url = $this->falOnce($state, $mediaId, $route['model'], array_merge(['image_url' => 'data:image/jpeg;base64,'.base64_encode($source), 'auto_crop' => false, 'output_format' => 'jpeg', 'mode' => 'high'], $expansion));

            return $this->download($url);
        } catch (FalTerminalException $exception) {
            // Never send a second paid request after an ambiguous timeout or a content rejection.
            // An authentication/account rejection with no accepted request is safe to route elsewhere.
            if ($fallback && in_array($exception->httpStatus, [401, 402], true) && ! $state->requestId($mediaId) && $this->openai->configured()) {
                $state->put('fallback-'.$mediaId, true);

                return $this->openAiOnce($workspace, $state, $mediaId, $source, '', $fallback, [], $ratio);
            }
            throw $exception;
        }
    }

    public function upscale(StudioWorkspace $workspace, string $operationId, string $mediaId, string $source): string
    {
        $state = new WorkspaceProviderState($workspace, $operationId);
        $route = $state->route('upscale');
        if ($route['provider'] === 'autoenhance') {
            return app(WorkspaceAutoenhance::class)->run($workspace, $operationId, ['id' => $mediaId], $source, 'upscale');
        }
        if ($route['provider'] !== 'fal') {
            throw new StudioProviderException('Upscaling needs a compatible result-retrieval integration before this service can be enabled.');
        }
        $url = $this->falOnce($state, $mediaId, $route['model'], [
            'image_url' => 'data:image/jpeg;base64,'.base64_encode($source), 'upscale_factor' => 2,
            'prompt' => 'Faithfully upscale this real estate photograph. Preserve every architectural line, object, material and texture. Add no new content.',
            'creativity' => 0, 'resemblance' => 1,
        ]);

        return $this->download($url);
    }

    public function refineEnhanced(StudioWorkspace $workspace, string $operationId, array $item, string $enhanced, string $prompt, array $references = []): string
    {
        $state = new WorkspaceProviderState($workspace, $operationId);
        if (trim((string) ($workspace->config['prompt'] ?? '')) !== '' || $references || $this->legacyAdjustments($workspace)) {
            $item['id'] .= '-refine';

            return $this->edit($workspace, $operationId, $item, $enhanced, $prompt, $references, $state->route('revision'));
        }

        return $enhanced;
    }

    /** Resume old persisted recipes/checkpoints; new drafts cannot submit these obsolete keys. */
    private function legacyAdjustments(StudioWorkspace $workspace): bool
    {
        foreach (['brightness' => 0, 'warmth' => 0, 'windows' => 50, 'look' => 'Natural'] as $key => $default) {
            $value = $workspace->config['adjustments'][$key] ?? $default;
            if ($value !== '' && $value !== $default) {
                return true;
            }
        }

        return false;
    }

    private function falOnce(WorkspaceProviderState $state, string $mediaId, string $model, array $payload, ?array $legacy = null): string
    {
        $id = $state->requestId($mediaId);
        if (! $id) {
            if ($state->get('fal-submitting-'.$mediaId)) {
                throw new StudioProviderException('The previous image submission could not be confirmed. An administrator must check it before another submission.', true);
            }
            $state->assertSubmissionAllowed();
            $state->put('fal-submitting-'.$mediaId, true);
            try {
                $id = $legacy
                    ? $this->fal->submitImageEditFromBuffer($legacy['source'], 'property.jpg', 'image/jpeg', 'enhance', ['prompt' => $legacy['prompt']])['request_id']
                    : $this->fal->submitModel($model, $payload);
                $state->saveRequest($mediaId, $id);
                $state->put('fal-submitting-'.$mediaId, null);
            } catch (FalTerminalException $exception) {
                $state->put('fal-submitting-'.$mediaId, null);
                throw $exception;
            }
        }
        $deadline = microtime(true) + (int) config('services.fal.video_poll_timeout', 900);
        do {
            $state->assertActive();
            try {
                $status = $legacy ? strtoupper($this->fal->imageEditStatus($id)['status'] ?? 'PROCESSING') : $this->fal->modelStatus($model, $id);
                if ($status === 'COMPLETED') {
                    return $legacy ? $this->fal->imageEditResult($id)['edited_image_url'] : $this->fal->modelImageResult($model, $id);
                }
            } catch (FalTerminalException $exception) {
                if ($exception->canDiscardRequest()) {
                    $state->saveRequest($mediaId, null);
                }
                throw $exception;
            }
            if (in_array($status, ['FAILED', 'ERROR', 'CANCELLED'], true)) {
                $state->saveRequest($mediaId, null);
                throw new StudioProviderException('The image service could not complete this request. Review the image and settings before retrying.');
            }
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('The image is still processing. Retry to resume its saved request.');
            }
            sleep(max(1, (int) config('services.fal.video_poll_interval', 5)));
        } while (true);
    }

    private function openAiOnce(StudioWorkspace $workspace, WorkspaceProviderState $state, string $mediaId, string $source, string $prompt, array $route, array $references = [], ?string $ratio = null): string
    {
        $key = 'openai-'.hash('sha256', $mediaId);
        $saved = $state->get($key);
        $cacheDisk = $workspace->listing_studio_trial_id ? 'listing_studio_trials' : ($workspace->listing_studio_order_item_id ? 'listing_studio_orders' : 'local');
        if (isset($saved['path']) && Storage::disk($cacheDisk)->exists($saved['path'])) {
            return Storage::disk($cacheDisk)->get($saved['path']);
        }
        if ($saved) {
            throw new StudioProviderException('The previous image submission could not be confirmed. An administrator must check it before another submission.', true);
        }
        $state->assertSubmissionAllowed();
        $state->put($key, ['started' => true]);
        try {
            $options = ['model' => $route['model'], 'reference_images' => $references];
            $bytes = $ratio ? $this->openai->outpaint($source, $ratio, $prompt, $options) : $this->openai->edit($source, $prompt, $options);
        } catch (OpenAiImageException $exception) {
            if (! $exception->ambiguous) {
                $state->put($key, null);
            }
            throw $exception;
        }
        $path = 'studio/workspaces/'.$workspace->id.'/provider-results/'.$workspace->operation['id'].'-'.$key.'.png';
        if ($workspace->listing_studio_trial_id || $workspace->listing_studio_order_item_id) {
            // Keep paid recovery bytes private and serialize against trial expiry just like final outputs.
            $stored = app(WorkspaceMediaService::class)->store($workspace, $bytes, 'provider-results/'.$workspace->operation['id'].'-'.$key, 'png');
            $path = $stored['path'];
        } elseif (! Storage::disk('local')->put($path, $bytes)) {
            throw new StudioProviderException('The generated image could not be saved. Contact an administrator before retrying.', true);
        }
        $state->put($key, ['path' => $path]);

        return $bytes;
    }

    private function download(string $url): string
    {
        if (preg_match('#^data:image/[^;]+;base64,(.+)$#s', $url, $matches)) {
            $bytes = base64_decode($matches[1], true);
        } else {
            if (! str_starts_with($url, 'https://')) {
                throw new StudioProviderException('The image service returned an invalid result location.');
            }
            try {
                $response = Http::timeout(120)->withOptions(['allow_redirects' => false])->get($url);
                $bytes = $response->successful() ? $response->body() : false;
            } catch (\Throwable) {
                throw new RuntimeException('The generated image could not be downloaded. Retry to retrieve the saved result.');
            }
        }
        if (! is_string($bytes) || ! @getimagesizefromstring($bytes)) {
            throw new StudioProviderException('The image service did not return a usable image.');
        }

        return $bytes;
    }
}
