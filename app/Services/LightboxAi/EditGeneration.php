<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use App\Exceptions\FalTerminalException;
use App\Exceptions\StudioProviderException;
use App\Services\FalService;
use App\Services\ListingStudio\ListingStudioPaidRecipe;
use App\Services\Studio\OutpaintComposite;
use App\Services\Studio\Providers\OpenAiImageProvider;
use App\Services\Studio\Providers\VirtualStagingAiClient;
use App\Services\Studio\StudioProviderSettings;
use App\Services\Studio\VirtualStagingOptions;
use Illuminate\Support\Facades\Http;
use Intervention\Image\ImageManager;
use RuntimeException;

class EditGeneration
{
    public const TIME_OF_DAY = 'fal-ai/image-editing/time-of-day';
    public const NANO = 'fal-ai/nano-banana-pro/edit';
    public const OUTPAINT = 'fal-ai/flux-2-pro/outpaint';

    public function __construct(private FalService $fal, private StudioProviderSettings $settings, private OpenAiImageProvider $openai) {}

    public function run(EditProgress $progress, string $source): ?string
    {
        $edit = $progress->edit;
        $tool = $edit->tool;
        if ($tool === 'virtual-staging') return $this->stage($progress, $source);
        $extend = $tool === 'extend-vertically';
        $approved = $edit->recipe_version === 'lightbox-v2' || ($tool === 'declutter' && $edit->recipe_version === EditRecipes::DECLUTTER);
        $route = $extend && ! $approved ? $this->settings->route('outpaint') : [];
        $fallback = $extend && ($route['fallback']['provider'] ?? null) === 'openai' && $this->openai->configured();
        $account = (string) ($this->settings->credentials('fal')['api_key'] ?? '');
        $saved = $progress->get('generation');
        if ($extend && (($saved['provider'] ?? null) === 'openai' || ($progress->get('fal_rejection') && ! $saved) || (! $saved && (($route['provider'] ?? null) === 'openai' || ($account === '' && $fallback))))) {
            return $this->backup($progress, $source);
        }
        if ($account === '' && ! $saved) throw new EnhancementInputException('The image generation account needs configuration.');
        $progress->verifyAccount('generation', hash('sha256', $account));
        // Resume the exact model from its receipt even across a recipe or deployment change.
        $model = $saved['model'] ?? ($approved ? EditRecipes::model($edit) : match ($tool) {
            'golden-hour' => self::TIME_OF_DAY,
            'extend-vertically' => self::OUTPAINT,
            'green-grass', 'twilight', 'declutter' => self::NANO,
            default => throw new EnhancementInputException('Unknown photo edit.'),
        });
        if (empty($saved['id'])) {
            if ($saved) throw new StudioProviderException('The image service has not confirmed this request.', true);
            $bytes = EditFiles::disk()->get($source);
            if ($extend) {
                [$image, $expansion] = $this->layout($bytes, $edit->options['ratio'], $approved);
                $payload = $expansion + ['image_url' => $this->data((string) $image->toJpeg(95)), 'auto_crop' => false, 'output_format' => 'jpeg', 'mode' => 'high'];
            } elseif ($approved) {
                $payload = EditRecipes::payload($edit, $bytes, $model);
            } else {
                $input = $this->data(EditFiles::jpeg($bytes, 3072));
                $payload = $model === self::TIME_OF_DAY
                    ? ['image_url' => $input, 'prompt' => 'golden hour', 'output_format' => 'jpeg']
                    : ['image_urls' => [$input], 'prompt' => match ($tool) {
                        'green-grass' => ListingStudioPaidRecipe::GRASS_PROMPT, 'twilight' => ListingStudioPaidRecipe::TWILIGHT_PROMPT,
                        'declutter' => ListingStudioPaidRecipe::DECLUTTER_PROMPT,
                    }, 'num_images' => 1, 'aspect_ratio' => 'auto', 'resolution' => '2K', 'output_format' => 'png', 'limit_generations' => true];
            }
            $progress->begin('generation', 'fal', $model, hash('sha256', $account));
            try {
                $id = $this->fal->submitModel($model, $payload);
            } catch (FalTerminalException $e) {
                if (! $fallback || ! in_array($e->httpStatus, [401, 402], true)) throw $e;
                // An explicit account rejection before any request ID permits the configured backup.
                $progress->write(['provider_state' => array_replace($edit->provider_state, [
                    'fal_rejection' => $progress->get('generation') + ['http_status' => $e->httpStatus], 'generation' => [],
                ])]);
                return $this->backup($progress, $source);
            }
            $progress->confirm('generation', ['id' => $id]);
            $saved = $progress->get('generation');
        }
        $generated = EditFiles::path($edit->id, 'generated');
        if ($extend && EditFiles::disk()->exists($generated)) {
            return $this->restoreSource(EditFiles::disk()->get($generated), $source, $edit->options['ratio']);
        }
        $status = $this->fal->modelStatus($model, $saved['id']);
        if (in_array($status, ['FAILED', 'CANCELLED', 'ERROR'], true)) throw new EnhancementInputException('The image service could not render this edit.');
        if ($status !== 'COMPLETED') return null;
        $url = $this->fal->modelImageResult($model, $saved['id']);
        $bytes = $this->falImage($url);
        if (! $extend) return $bytes;
        EditFiles::put($generated, $bytes);
        return $this->restoreSource($bytes, $source, $edit->options['ratio']);
    }

    private function restoreSource(string $bytes, string $source, string $ratio): string
    {
        [$image, $padding] = $this->layout(EditFiles::disk()->get($source), $ratio);
        $width = $image->width() + $padding['expand_left'] + $padding['expand_right'];
        $height = $image->height() + $padding['expand_top'] + $padding['expand_bottom'];
        $canvas = ImageManager::gd()->read($bytes)->cover($width, $height);
        return (string) app(OutpaintComposite::class)->apply($canvas, $image, $padding['expand_left'], $padding['expand_top'])->toPng();
    }

    private function stage(EditProgress $progress, string $source): ?string
    {
        $credentials = $this->settings->credentials('virtualstagingai');
        $saved = $progress->get('generation');
        if (empty($credentials['api_key']) && ! $saved) throw new EnhancementInputException('The virtual staging account needs configuration.');
        $client = app()->makeWith(VirtualStagingAiClient::class, ['configuration' => $credentials]);
        $progress->verifyAccount('generation', $client->accountFingerprint());
        $options = $progress->edit->options;
        $normalized = VirtualStagingOptions::normalize(['roomType' => $options['room_type'], 'style' => $options['style'],
            'removal' => 'off', 'addFurniture' => true, 'variationCount' => 1, 'watermark' => false]);
        $config = VirtualStagingOptions::config($normalized, null, null);
        if (empty($saved['id'])) {
            if (StagingQualityReview::appliesTo($progress->edit->recipe_version) && ! StagingQualityReview::configured()) {
                throw new EnhancementInputException('Furniture quality review is unavailable. Your use was returned.');
            }
            $input = $this->data(EditFiles::jpeg(EditFiles::disk()->get($source), 3072));
            $progress->begin('generation', 'virtualstagingai', 'v2', $client->accountFingerprint());
            $render = $client->createRender($input, $config, 1);
            if (! is_string($render['id'] ?? null) || $render['id'] === '') throw new StudioProviderException('Staging submission could not be confirmed.', true);
            $progress->confirm('generation', ['id' => $render['id']]);
            $saved = $progress->get('generation');
        }
        $render = $client->render($saved['id']);
        $variations = $render['variations']['items'] ?? [];
        $receiptKey = 'generation';
        if (StagingQualityReview::replacement($progress)) {
            $receiptKey = 'staging_replacement';
            $checkpoint = $progress->get($receiptKey);
            if (! $checkpoint) {
                // Only one variation on the original render. Save every existing ID before the request.
                if (empty($saved['variation_id'])) throw new EnhancementInputException('The original furniture arrangement could not be identified. Your use was returned.');
                $known = array_values(array_unique([$saved['variation_id'], ...array_column($variations, 'id')]));
                $progress->write(['phase' => 'rendering']);
                $progress->receipt($receiptKey, ['render_id' => $saved['id'], 'known' => $known]);
                $client->createVariations($saved['id'], $config, 1);
                return null;
            }
            $variations = array_values(array_filter($variations, fn ($variation) =>
                ($variation['type'] ?? 'staging') === 'staging' && is_string($variation['id'] ?? null)
                && ! in_array($variation['id'], $checkpoint['known'], true)));
            if (count($variations) > 1) throw new EnhancementInputException('The replacement arrangement could not be identified. Your use was returned.');
        }
        foreach ($variations as $variation) {
            if (($variation['type'] ?? 'staging') !== 'staging') continue;
            if (isset($progress->get($receiptKey)['variation_id']) && $progress->get($receiptKey)['variation_id'] !== ($variation['id'] ?? null)) continue;
            if (in_array($variation['status'] ?? '', ['error', 'deleted'], true)) throw new EnhancementInputException('The staging provider could not stage this room.');
            if (($variation['status'] ?? '') !== 'done') continue;
            $url = $variation['result']['url'] ?? $variation['result'][0]['url'] ?? null;
            if (! is_string($url)) throw new RuntimeException('The staged image is temporarily unavailable.');
            $progress->confirm($receiptKey, ['variation_id' => $variation['id']]);
            return $client->download($url);
        }
        return null;
    }

    private function backup(EditProgress $progress, string $source): string
    {
        $id = $progress->edit->id;
        $path = EditFiles::path($id, 'backup.png');
        if (EditFiles::disk()->exists($path)) return EditFiles::disk()->get($path);
        if (! $this->openai->configured()) throw new EnhancementInputException('The backup image account needs configuration.');
        $bytes = EditFiles::disk()->get($source);
        $progress->begin('generation', 'openai', 'gpt-image-2', hash('sha256', (string) $this->settings->credentials('openai')['api_key']));
        $out = $this->openai->outpaint($bytes, $progress->edit->options['ratio'], '', ['model' => 'gpt-image-2']);
        EditFiles::put($path, $out);
        $progress->confirm('generation', ['id' => 'local-'.$id, 'output' => $path]);
        return $out;
    }

    private function layout(string $bytes, string $ratio, bool $verticalOnly = false): array
    {
        [$rw, $rh] = array_map('intval', explode(':', $ratio));
        $target = $rw / $rh;
        $image = ImageManager::gd()->read($bytes)->orient()->scaleDown(width: (int) floor(2560 * $target), height: 2560);
        $dx = max(0, (int) ceil($image->height() * $target) - $image->width());
        $dy = max(0, (int) ceil($image->width() / $target) - $image->height());
        if ($dx <= 1 && $dy <= 1) throw new EnhancementInputException('This photo already has the selected aspect ratio.');
        if ($verticalOnly && $dx > 1) throw new EnhancementInputException('Choose a taller ratio to extend this photo vertically.');
        return [$image, ['expand_left' => intdiv($dx, 2), 'expand_right' => $dx - intdiv($dx, 2), 'expand_top' => intdiv($dy, 2), 'expand_bottom' => $dy - intdiv($dy, 2)]];
    }

    private function falImage(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ($host !== 'fal.media' && ! str_ends_with($host, '.fal.media'))
            || parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_PORT)) {
            throw new EnhancementInputException('The image service returned an unsupported result location.');
        }
        $response = Http::timeout(120)->withOptions(['allow_redirects' => false])->get($url);
        if (! $response->successful()) throw new RuntimeException('The generated photo could not be retrieved.');
        $bytes = $response->body();
        EditFiles::dimensions($bytes);
        return $bytes;
    }

    private function data(string $jpeg): string
    {
        return 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }
}
