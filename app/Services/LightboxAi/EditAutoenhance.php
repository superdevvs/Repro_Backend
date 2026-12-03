<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use App\Exceptions\StudioProviderException;
use App\Services\AutoenhanceDownload;
use App\Services\Studio\PhotoPresetOptions;
use App\Services\Studio\StudioProviderSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class EditAutoenhance
{
    public function __construct(private StudioProviderSettings $settings, private AutoenhanceDownload $downloads) {}

    public static function payload(string $tool, array $options, string $apiVersion): array
    {
        $preset = $tool === 'twilight' ? 'listing-ready' : $tool;
        $enhanceOptions = match ($tool) {
            'twilight' => ['enhanceType' => 'neutral'],
            default => [],
        };
        $payload = PhotoPresetOptions::autoenhance($preset, $enhanceOptions);
        if ($tool === 'sky-replacement') {
            $payload['cloud_type'] = $options['sky'] ?? 'CLEAR';
            $payload['lens_correction'] = false;
            $payload['perspective_correction'] = false;
        }
        if ($apiVersion >= '2026-07-01') {
            if ($payload['sky_replacement']) $payload['restage']['sky'] = $payload['cloud_type'];
            unset($payload['sky_replacement'], $payload['cloud_type']);
        }
        return $payload;
    }

    public function prepare(EditProgress $progress, string $source, bool $preview): ?string
    {
        $edit = $progress->edit;
        $key = 'autoenhance';
        $saved = $progress->get($key);
        $credential = $this->credential((bool) $saved);
        $account = hash('sha256', $credential);
        $progress->verifyAccount($key, $account);
        $version = $saved['version'] ?? config('services.autoenhance.api_version', '2026-09-02');
        $api = $this->api($credential, $version);
        if (empty($saved['id'])) {
            $payload = self::payload($edit->tool, $edit->options ?? [], $version);
            $progress->begin($key, 'autoenhance', 'v3', $account);
            $response = $api->post($this->base().'/v3/images/', $payload + [
                'image_name' => 'edit-'.$edit->id.'.jpg', 'metadata' => ['lightbox_edit_id' => (string) $edit->id],
            ]);
            if ($response->clientError() && ! in_array($response->status(), [408, 409, 425], true)) {
                throw new EnhancementInputException('The photo service declined this request.');
            }
            $id = $response->json('image_id');
            $url = $response->json('upload_url');
            if (! $response->successful() || ! is_string($id) || $id === '' || ! is_string($url)) {
                throw new StudioProviderException('The photo service has not confirmed this request.', true);
            }
            $progress->confirm($key, ['id' => $id, 'upload' => $url, 'version' => $version]);
            $saved = $progress->get($key);
        }
        if (isset($saved['upload'])) {
            $url = $saved['upload'];
            $host = parse_url($url, PHP_URL_HOST);
            $internal = $host === parse_url($this->base(), PHP_URL_HOST);
            if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_PORT)
                || (! $internal && ! preg_match('/^[a-z0-9.-]+\.s3(?:-accelerate|[.-][a-z0-9-]+)?\.amazonaws\.com$/i', (string) $host))) {
                throw new EnhancementInputException('The photo service returned an unsupported upload location.');
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $upload = $internal ? $api : Http::timeout(120)->withOptions(['allow_redirects' => false]);
            $response = $upload->withBody(EditFiles::disk()->get($source), $internal ? 'application/octet-stream' : ($query['content-type'] ?? 'application/octet-stream'))->put($url);
            if (! $response->successful()) throw new RuntimeException('Could not upload to the existing photo request.');
            unset($saved['upload']);
            $progress->receipt($key, $saved);
        }
        $response = $api->get($this->base().'/v3/images/'.rawurlencode($saved['id']));
        if (! $response->successful()) throw new RuntimeException('Photo status is unavailable.');
        $status = strtolower((string) $response->json('status'));
        if (in_array($status, ['failed', 'error', 'cancelled', 'rejected'], true)) {
            throw new EnhancementInputException('The photo service could not complete this edit.');
        }
        if (! in_array($status, ['processed', 'completed', 'ready', 'downloaded', 'finished', 'done', 'success'], true)) return null;
        app(EditAccess::class)->assertCurrent($edit);
        return $this->download($saved, $preview);
    }

    public function download(array $receipt, bool $preview): string
    {
        if (! $preview && config('services.autoenhance.dev_mode')) {
            throw new EnhancementInputException('Clean photo exports require a production Autoenhance account.');
        }
        $credential = $this->credential(true);
        if (empty($receipt['id']) || ! hash_equals($receipt['account'] ?? '', hash('sha256', $credential))) {
            throw new StudioProviderException('Restore the original photo account to retrieve the edit.', true);
        }
        $api = $this->api($credential, $receipt['version']);
        $response = $api->get($this->base().'/v3/images/'.rawurlencode($receipt['id']).'/enhanced', [
            'format' => 'jpeg', 'quality' => 90, 'preview' => $preview ? 'true' : 'false',
        ]);
        $response = $this->downloads->resolve($response);
        if (! $response->successful()) throw new RuntimeException('The saved provider image could not be downloaded.');
        return EditFiles::jpeg($response->body());
    }

    private function credential(bool $existing): string
    {
        $key = (string) ($this->settings->credentials('autoenhance')['api_key'] ?? '');
        if ($key === '' && $existing) throw new StudioProviderException('Restore the original photo account to resume this edit.', true);
        if ($key === '') throw new EnhancementInputException('Photo editing needs a configured Autoenhance account.');
        return $key;
    }

    private function api(string $credential, string $version): PendingRequest
    {
        $request = Http::timeout(120)->withOptions(['allow_redirects' => false])
            ->withHeaders(['x-api-key' => $credential, 'x-api-version' => $version]);
        return config('services.autoenhance.dev_mode') ? $request->withHeaders(['x-dev-mode' => 'true']) : $request;
    }

    private function base(): string
    {
        return rtrim(config('services.autoenhance.base_url', 'https://api.autoenhance.ai'), '/');
    }
}
