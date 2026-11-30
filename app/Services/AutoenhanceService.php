<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AutoenhanceService
{
    private string $apiKey;
    private string $baseUrl;
    private int $timeout;
    private int $retryAttempts;
    private bool $enabled;
    private bool $devMode;
    private ?string $apiVersion;

    public function __construct()
    {
        try {
            $settings = $this->loadSettings('integrations.autoenhance');
            $this->apiKey = app(\App\Services\Studio\StudioProviderSettings::class)->credentials('autoenhance')['api_key'] ?: ($settings['apiKey'] ?? '');
            $this->baseUrl = rtrim($settings['baseUrl'] ?? config('services.autoenhance.base_url', 'https://api.autoenhance.ai') ?? 'https://api.autoenhance.ai', '/');
            $this->timeout = (int) ($settings['timeout'] ?? config('services.autoenhance.timeout', 120) ?? 120);
            $this->enabled = (bool) ($settings['enabled'] ?? env('AUTOENHANCE_ENABLED', true));
            $this->retryAttempts = (int) ($settings['retryAttempts'] ?? config('services.autoenhance.retry_attempts', 3) ?? 3);
            $this->devMode = (bool) ($settings['devMode'] ?? config('services.autoenhance.dev_mode', false) ?? false);
            $this->apiVersion = $settings['apiVersion'] ?? config('services.autoenhance.api_version', env('AUTOENHANCE_API_VERSION', '2025-05-05'));
        } catch (\Exception $e) {
            Log::warning('AutoenhanceService constructor error, using defaults', [
                'error' => $e->getMessage(),
            ]);
            $this->apiKey = config('services.autoenhance.api_key') ?? env('AUTOENHANCE_API_KEY') ?? '';
            $this->baseUrl = rtrim(config('services.autoenhance.base_url', 'https://api.autoenhance.ai'), '/');
            $this->timeout = (int) config('services.autoenhance.timeout', 120);
            $this->enabled = (bool) env('AUTOENHANCE_ENABLED', true);
            $this->retryAttempts = (int) config('services.autoenhance.retry_attempts', 3);
            $this->devMode = (bool) config('services.autoenhance.dev_mode', false);
            $this->apiVersion = config('services.autoenhance.api_version', env('AUTOENHANCE_API_VERSION', '2025-05-05'));
        }
    }

    public function isConfigured(): bool
    {
        return $this->enabled && $this->apiKey !== '';
    }

    private function loadSettings(string $key): array
    {
        try {
            if (!DB::getSchemaBuilder()->hasTable('settings')) {
                return [];
            }
            $setting = DB::table('settings')->where('key', $key)->first();
            if ($setting && isset($setting->type) && $setting->type === 'json') {
                return json_decode($setting->value, true) ?? [];
            }
        } catch (\Exception $e) {
            Log::warning('Could not load Autoenhance settings from database', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
        }
        return [];
    }

    public function submitEditingJob(string $imageUrl, string $editingType, array $params = []): ?array
    {
        try {
            if (!$this->apiKey) {
                Log::error('Autoenhance API key not configured');
                return null;
            }

            $imageName = $params['image_name'] ?? basename(parse_url($imageUrl, PHP_URL_PATH) ?: 'image.jpg');
            $contentType = $params['content_type'] ?? $params['mime_type'] ?? $this->guessContentType($imageName);
            $createPayload = $this->buildCreateImagePayload($imageName, $editingType, $params);

            Log::info('Autoenhance: Creating image job', [
                'editing_type' => $editingType,
                'image_url' => $imageUrl,
            ]);

            $createResponse = Http::timeout($this->timeout)
                ->withHeaders($this->headers())
                ->post($this->baseUrl . '/v3/images/', $createPayload);

            if (!$createResponse->successful()) {
                $failure = $this->failureFromResponse('create_image', $createResponse, [
                    'editing_type' => $editingType,
                    'request_payload' => $createPayload,
                ]);
                Log::error('Autoenhance: Image creation failed', [
                    'status' => $createResponse->status(),
                    'body' => $createResponse->body(),
                    'editing_type' => $editingType,
                    'request_payload' => $createPayload,
                    'error' => $failure['error'],
                ]);
                return $failure;
            }

            $data = $createResponse->json() ?? [];
            $imageId = $data['image_id'] ?? $data['id'] ?? null;
            $uploadUrl = $data['upload_url'] ?? $data['s3PutObjectUrl'] ?? null;
            $usesLegacyUpload = !isset($data['upload_url']) && isset($data['s3PutObjectUrl']);
            $apiUpload = $uploadUrl && $this->isApiUploadUrl($uploadUrl);

            if ($uploadUrl) {
                $uploaded = $this->uploadSourceImage($imageUrl, $uploadUrl, $usesLegacyUpload ? $contentType : 'application/octet-stream', $apiUpload);
                if (!($uploaded['success'] ?? false)) {
                    return $uploaded;
                }
            }

            Log::info('Autoenhance: Image job submitted', [
                'image_id' => $imageId,
                'order_id' => $data['order_id'] ?? null,
            ]);

            return [
                'job_id' => $imageId,
                'image_id' => $imageId,
                'order_id' => $data['order_id'] ?? null,
                'status' => $data['status'] ?? 'processing',
                'data' => $data,
            ];
        } catch (\Exception $e) {
            Log::error('Autoenhance: Exception submitting job', [
                'error' => $e->getMessage(),
                'editing_type' => $editingType,
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }

    /**
     * Submit an editing job using an already-loaded binary buffer instead of a remote URL.
     *
     * This is used for ad-hoc/quick uploads (e.g. images attached directly in chat) where the
     * source image is local-only and not reachable by Autoenhance over the public internet.
     *
     * @param  string  $contents Raw binary contents of the image.
     * @param  string  $imageName Filename (used for content type guess + provider naming).
     * @param  string|null  $contentType Optional explicit MIME type.
     * @param  string  $editingType Editing pipeline (enhance, sky_replace, etc).
     * @param  array<string, mixed>  $params Extra provider parameters.
     */
    public function submitEditingJobFromBuffer(
        string $contents,
        string $imageName,
        ?string $contentType,
        string $editingType,
        array $params = []
    ): ?array {
        return $this->submitBody($contents, $imageName, $contentType, $editingType, $params);
    }

    /** Stream full-resolution images and RAW files without loading them into PHP memory. */
    public function submitEnhancementFile(string $path, string $imageName, ?string $contentType): ?array
    {
        if (! $this->enabled) {
            throw new \RuntimeException('Photo enhancement is unavailable.');
        }
        $stream = \GuzzleHttp\Psr7\Utils::streamFor(\GuzzleHttp\Psr7\Utils::tryFopen($path, 'rb'));
        try {
            return $this->submitBody($stream, $imageName, $contentType, 'enhance', ['privacy' => true]);
        } finally {
            $stream->close();
        }
    }

    private function submitBody(string|\Psr\Http\Message\StreamInterface $contents, string $imageName, ?string $contentType, string $editingType, array $params): ?array
    {
        try {
            if (!$this->apiKey) {
                Log::error('Autoenhance API key not configured');
                return null;
            }

            $resolvedContentType = $contentType ?: $this->guessContentType($imageName);
            $createPayload = $this->buildCreateImagePayload($imageName, $editingType, $params);

            Log::info('Autoenhance: Creating image job (buffer)', [
                'editing_type' => $editingType,
                'image_name' => $imageName,
                'bytes' => is_string($contents) ? strlen($contents) : $contents->getSize(),
            ]);

            $createResponse = Http::timeout($this->timeout)
                ->withHeaders($this->headers())
                ->post($this->baseUrl . '/v3/images/', $createPayload);

            if (!$createResponse->successful()) {
                $failure = $this->failureFromResponse('create_image', $createResponse, [
                    'editing_type' => $editingType,
                    'request_payload' => $createPayload,
                ]);
                Log::error('Autoenhance: Image creation failed (buffer)', [
                    'status' => $createResponse->status(),
                    'body' => $createResponse->body(),
                    'editing_type' => $editingType,
                    'request_payload' => $createPayload,
                    'error' => $failure['error'],
                ]);
                return $failure;
            }

            $data = $createResponse->json() ?? [];
            $imageId = $data['image_id'] ?? $data['id'] ?? null;
            $uploadUrl = $data['upload_url'] ?? $data['s3PutObjectUrl'] ?? null;
            $usesLegacyUpload = !isset($data['upload_url']) && isset($data['s3PutObjectUrl']);
            $apiUpload = $uploadUrl && $this->isApiUploadUrl($uploadUrl);

            if ($uploadUrl) {
                // For the legacy s3PutObjectUrl path, the signed URL embeds the
                // exact Content-Type S3 will validate against. Use it verbatim,
                // otherwise RAW formats (NEF/CR3) get rejected with HTTP 403
                // SignatureDoesNotMatch.
                $effectiveContentType = $apiUpload ? 'application/octet-stream'
                    : $this->contentTypeFromSignedUrl($uploadUrl, $usesLegacyUpload ? $resolvedContentType : 'application/octet-stream');

                $uploadHeaders = ['Content-Type' => $effectiveContentType];
                if ($apiUpload) {
                    $uploadHeaders['x-api-key'] = $this->apiKey;
                }

                $uploadResponse = Http::timeout($this->timeout)
                    ->withOptions(['allow_redirects' => false])
                    ->withHeaders($uploadHeaders)
                    ->withBody($contents, $effectiveContentType)
                    ->put($uploadUrl);

                if (!$uploadResponse->successful()) {
                    $failure = $this->failureFromResponse('upload_source_image', $uploadResponse);
                    Log::error('Autoenhance: Buffer upload to signed URL failed', [
                        'status' => $uploadResponse->status(),
                        'body' => $uploadResponse->body(),
                        'sent_content_type' => $effectiveContentType,
                        'error' => $failure['error'],
                    ]);
                    return $failure;
                }
            }

            Log::info('Autoenhance: Image job submitted (buffer)', [
                'image_id' => $imageId,
                'order_id' => $data['order_id'] ?? null,
            ]);

            return [
                'job_id' => $imageId,
                'image_id' => $imageId,
                'order_id' => $data['order_id'] ?? null,
                'status' => $data['status'] ?? 'processing',
                'data' => $data,
            ];
        } catch (\Exception $e) {
            Log::error('Autoenhance: Exception submitting buffer job', [
                'error' => $e->getMessage(),
                'editing_type' => $editingType,
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }

    public function getJobStatus(string $autoenhanceImageId): ?array
    {
        try {
            if (!$this->apiKey) {
                Log::error('Autoenhance API key not configured');
                return null;
            }

            $response = Http::timeout($this->timeout)
                ->withHeaders($this->headers())
                ->get($this->baseUrl . '/v3/images/' . $autoenhanceImageId);

            if (!$response->successful()) {
                Log::warning('Autoenhance: Failed to get image status', [
                    'image_id' => $autoenhanceImageId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                return null;
            }

            $data = $response->json() ?? [];
            $status = $data['status'] ?? $data['state'] ?? 'processing';
            return array_merge($data, [
                'status' => $this->normalizeStatus($status),
                'provider_status' => $status,
                'enhanced_image_url' => $data['enhanced_image_url'] ?? $data['result_url'] ?? null,
                'error' => $data['error'] ?? $data['status_reason'] ?? null,
            ]);
        } catch (\Exception $e) {
            Log::error('Autoenhance: Exception getting job status', [
                'image_id' => $autoenhanceImageId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /** Private review previews and paid finals must never be interchangeable. */
    public function downloadEnhancementJpeg(string $imageId, bool $preview): string
    {
        if (! $this->enabled || ! $this->apiKey || (! $preview && $this->devMode)) {
            throw new \RuntimeException('The photo provider is unavailable for this export.');
        }
        $response = $this->enhancedResponse($imageId, $preview);
        $body = $response->successful() ? $response->body() : '';
        $image = $body !== '' ? @getimagesizefromstring($body) : false;
        if (! $image || $image[2] !== IMAGETYPE_JPEG) {
            throw new \RuntimeException('A valid enhanced JPEG could not be retrieved.');
        }
        return $body;
    }

    private function enhancedResponse(string $imageId, bool $preview): \Illuminate\Http\Client\Response
    {
        $headers = $this->headers($this->devMode);
        $headers['Accept'] = '*/*';
        $response = Http::timeout($this->timeout)->withHeaders($headers)
            ->withOptions(['allow_redirects' => false])
            ->get($this->baseUrl.'/v3/images/'.rawurlencode($imageId).'/enhanced', [
                'format' => 'jpeg', 'quality' => 90, 'preview' => $preview ? 'true' : 'false',
            ]);
        return app(AutoenhanceDownload::class)->resolve($response, $this->timeout);
    }

    public function downloadEditedImage(string $autoenhanceImageId): ?string
    {
        try {
            if (!$this->apiKey) {
                Log::error('Autoenhance API key not configured');
                return null;
            }

            // The /enhanced endpoint returns the image binary (or a redirect to a
            // signed S3 URL). We must NOT send Accept: application/json — that's
            // the default in headers() and the API silently refuses to return the
            // binary. Force Accept: */* so we get raw bytes.
            $response = $this->enhancedResponse($autoenhanceImageId, false);

            if (!$response->successful()) {
                Log::warning('Autoenhance: Failed to download enhanced image', [
                    'image_id' => $autoenhanceImageId,
                    'status' => $response->status(),
                    'body' => mb_substr((string) $response->body(), 0, 500),
                ]);
                return null;
            }

            $contentType = (string) $response->header('Content-Type', '');
            $body = $response->body();

            // JSON path — provider returned a URL pointing at the result.
            if (str_contains($contentType, 'application/json')) {
                $data = $response->json() ?? [];
                return $data['url']
                    ?? $data['download_url']
                    ?? $data['image_url']
                    ?? $data['enhanced_image_url']
                    ?? null;
            }

            // Binary path — return as data URI (caller will persist it).
            if ($body === '' || $body === null) {
                Log::warning('Autoenhance: enhanced image binary was empty', [
                    'image_id' => $autoenhanceImageId,
                    'content_type' => $contentType,
                ]);
                return null;
            }

            return 'data:' . ($contentType ?: 'image/jpeg') . ';base64,' . base64_encode($body);
        } catch (\Exception $e) {
            Log::error('Autoenhance: Exception downloading enhanced image', [
                'image_id' => $autoenhanceImageId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public function getEditingTypes(): array
    {
        return $this->getDefaultEditingTypes();
    }

    public function getDefaultEditingTypes(): array
    {
        return [
            [
                'id' => 'enhance',
                'name' => 'Enhance',
                'description' => 'Core Autoenhance property photo enhancement',
                'params' => [
                    'enhance_type' => ['neutral'],
                    'vertical_correction' => 'boolean',
                    'lens_correction' => 'boolean',
                    'window_pull_type' => ['NONE', 'ONLY_WINDOWS', 'WITH_SKIES'],
                ],
            ],
            [
                'id' => 'sky_replace',
                'name' => 'Sky Replacement',
                'description' => 'Replace grey skies and keep enhancement enabled',
                'params' => [
                    'cloud_type' => ['CLEAR', 'LOW_CLOUD', 'LOW_CLOUD_LOW_SAT', 'HIGH_CLOUD'],
                ],
            ],
            [
                'id' => 'hdr_merge',
                'name' => 'HDR Bracket Merge',
                'description' => 'Bracket merge workflow for exposure stacks',
                'params' => [
                    'hdr' => 'boolean',
                    'bracket_count' => 'integer',
                ],
            ],
            [
                'id' => 'vertical_correction',
                'name' => 'Vertical Correction',
                'description' => 'Correct wonky vertical lines',
                'params' => [],
            ],
            [
                'id' => 'window_pull',
                'name' => 'Window Pull',
                'description' => 'Apply Autoenhance window pull processing',
                'params' => [
                    'window_pull_type' => ['ONLY_WINDOWS', 'WITH_SKIES'],
                ],
            ],
        ];
    }

    public function cancelJob(string $autoenhanceImageId): bool
    {
        Log::info('Autoenhance: Cancel requested locally', [
            'image_id' => $autoenhanceImageId,
        ]);
        return true;
    }

    public function testConnection(): array
    {
        if (!$this->apiKey) {
            return [
                'success' => false,
                'status' => 401,
                'message' => 'API key not configured',
            ];
        }

        return [
            'success' => true,
            'status' => 200,
            'message' => 'Autoenhance configuration is present',
            'editing_types_count' => count($this->getDefaultEditingTypes()),
        ];
    }

    private function headers(bool $includeDevMode = false): array
    {
        $headers = [
            'x-api-key' => $this->apiKey,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        if ($this->apiVersion) {
            $headers['x-api-version'] = $this->apiVersion;
        }

        if ($includeDevMode) {
            $headers['x-dev-mode'] = 'true';
        }

        return $headers;
    }

    private function buildCreateImagePayload(string $imageName, string $editingType, array $params): array
    {
        $payload = [
            'image_name' => $this->sanitizeImageName($imageName),
            'enhance' => $params['enhance'] ?? true,
            'lens_correction' => $params['lens_correction'] ?? true,
            'vertical_correction' => $params['vertical_correction'] ?? true,
        ];

        if (array_key_exists('privacy', $params)) {
            $payload['privacy'] = (bool) $params['privacy'];
        }

        if (!empty($params['metadata']) && is_array($params['metadata'])) {
            // Force JSON object encoding even when associative array is empty.
            $payload['metadata'] = (object) $params['metadata'];
        }

        if (!empty($params['ai_version'])) {
            $payload['ai_version'] = $params['ai_version'];
        }

        $enhanceType = $params['enhance_type'] ?? $this->mapEnhanceType($editingType, $params);
        if ($enhanceType) {
            $payload['enhance_type'] = $enhanceType;
        }

        if (!empty($params['order_id'])) {
            $payload['order_id'] = $params['order_id'];
        }

        if ($editingType === 'sky_replace' || !empty($params['sky_replacement'])) {
            $payload['sky_replacement'] = true;
            $payload['cloud_type'] = $params['cloud_type'] ?? $params['sky_type'] ?? 'CLEAR';
        }

        if ($editingType === 'window_pull' || !empty($params['window_pull_type'])) {
            $payload['window_pull_type'] = $params['window_pull_type'] ?? 'ONLY_WINDOWS';
        }

        if ($editingType === 'hdr_merge' || !empty($params['hdr'])) {
            $payload['hdr'] = true;
        }

        foreach (['upscale', 'threesixty', 'tripod_hide', 'preset_id', 'restage', 'finetune_settings', 'bracket_id'] as $key) {
            if (array_key_exists($key, $params) && $params[$key] !== null && $params[$key] !== '') {
                $payload[$key] = $params[$key];
            }
        }

        return $payload;
    }

    private function uploadSourceImage(string $imageUrl, string $uploadUrl, string $contentType, bool $includeApiKey = true): array
    {
        $sourceResponse = Http::timeout($this->timeout)->get($imageUrl);
        if (!$sourceResponse->successful()) {
            $failure = $this->failureFromResponse('fetch_source_image', $sourceResponse, [
                'image_url' => $imageUrl,
            ]);
            Log::error('Autoenhance: Failed to fetch source image for upload', [
                'image_url' => $imageUrl,
                'status' => $sourceResponse->status(),
                'error' => $failure['error'],
            ]);
            return $failure;
        }

        // Modern flow uses application/octet-stream; legacy s3PutObjectUrl path
        // requires the Content-Type that S3 actually signed (typically embedded
        // as a `content-type` query param). Mismatches cause HTTP 403
        // SignatureDoesNotMatch — common with RAW formats like NEF/CR3.
        $effectiveContentType = $includeApiKey
            ? $contentType
            : $this->contentTypeFromSignedUrl($uploadUrl, $contentType);

        $headers = ['Content-Type' => $effectiveContentType];
        if ($includeApiKey) {
            $headers['x-api-key'] = $this->apiKey;
        }

        $uploadResponse = Http::timeout($this->timeout)
            ->withOptions(['allow_redirects' => false])
            ->withHeaders($headers)
            ->withBody($sourceResponse->body(), $effectiveContentType)
            ->put($uploadUrl);

        if (!$uploadResponse->successful()) {
            $failure = $this->failureFromResponse('upload_source_image', $uploadResponse);
            Log::error('Autoenhance: Upload to signed URL failed', [
                'status' => $uploadResponse->status(),
                'body' => $uploadResponse->body(),
                'sent_content_type' => $effectiveContentType,
                'error' => $failure['error'],
            ]);
            return $failure;
        }

        return ['success' => true];
    }

    private function isApiUploadUrl(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $apiUpload = $host === parse_url($this->baseUrl, PHP_URL_HOST);
        $signedUpload = (bool) preg_match('/^[a-z0-9.-]+\.s3(?:-accelerate|[.-][a-z0-9-]+)?\.amazonaws\.com$/i', $host);
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || (! $apiUpload && ! $signedUpload) || parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_PORT)) {
            throw new \RuntimeException('The photo service returned an unsupported upload location.');
        }

        return $apiUpload;
    }

    /**
     * Extract the exact Content-Type that an S3 signed URL was generated with.
     *
     * Autoenhance's legacy `s3PutObjectUrl` embeds the signed Content-Type as a
     * lowercase `content-type` query parameter. S3 verifies the request's
     * Content-Type header against this signed value, so we must send it back
     * verbatim or the upload fails with SignatureDoesNotMatch (HTTP 403).
     *
     * Returns the fallback when no Content-Type is found in the URL.
     */
    private function contentTypeFromSignedUrl(string $url, string $fallback): string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!$query) {
            return $fallback;
        }
        parse_str($query, $params);
        foreach (['content-type', 'Content-Type', 'response-content-type'] as $key) {
            if (!empty($params[$key]) && is_string($params[$key])) {
                return $params[$key];
            }
        }
        return $fallback;
    }

    private function sanitizeImageName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return 'image-' . uniqid() . '.jpg';
        }
        // Replace whitespace and disallowed chars with '-' to avoid provider-side validation errors.
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
        $clean = trim($clean, '-_.');
        if ($clean === '') {
            $clean = 'image-' . uniqid() . '.jpg';
        }
        if (mb_strlen($clean) > 180) {
            $clean = mb_substr($clean, -180);
        }
        return $clean;
    }

    private function failureFromResponse(string $stage, $response, array $context = []): array
    {
        $body = $response->body();
        $data = null;
        try {
            $data = $response->json();
        } catch (\Throwable $e) {
            $data = null;
        }

        $message = null;
        if (is_array($data)) {
            $message = $data['message'] ?? $data['error'] ?? $data['detail'] ?? $data['status_reason'] ?? null;
            if (is_array($message) || is_object($message)) {
                $message = json_encode($message);
            }
        }

        if (!$message && $body) {
            $message = trim((string) $body);
        }

        return array_merge($context, [
            'success' => false,
            'stage' => $stage,
            'status' => $response->status(),
            'error' => $message ?: 'Autoenhance request failed',
            'body' => $body,
            'data' => $data,
        ]);
    }

    private function normalizeStatus(string $status): string
    {
        $status = strtolower($status);
        return match (true) {
            in_array($status, ['completed', 'done', 'finished', 'success', 'ready', 'downloaded', 'processed'], true) => 'completed',
            in_array($status, ['failed', 'error', 'cancelled', 'rejected'], true) => 'failed',
            default => 'processing',
        };
    }

    private function mapEnhanceType(string $editingType, array $params): ?string
    {
        if (!empty($params['enhance_type'])) {
            return $params['enhance_type'];
        }

        return null;
    }

    private function guessContentType(string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return match ($extension) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'heic', 'heif' => 'image/heic',
            'tif', 'tiff' => 'image/tiff',
            // RAW formats — return their real MIME type rather than pretending
            // they are JPEG. Mislabeling RAW as image/jpeg hides the true format
            // from the provider and from our own upload logic.
            'nef', 'nrw' => 'image/x-nikon-nef',
            'cr2' => 'image/x-canon-cr2',
            'cr3' => 'image/x-canon-cr3',
            'arw', 'srf', 'sr2' => 'image/x-sony-arw',
            'dng' => 'image/x-adobe-dng',
            'raf' => 'image/x-fuji-raf',
            'orf' => 'image/x-olympus-orf',
            'rw2' => 'image/x-panasonic-rw2',
            'pef' => 'image/x-pentax-pef',
            'x3f' => 'image/x-sigma-x3f',
            '3fr', 'fff' => 'image/x-hasselblad-3fr',
            'rwl' => 'image/x-leica-rwl',
            default => 'image/jpeg',
        };
    }
}
