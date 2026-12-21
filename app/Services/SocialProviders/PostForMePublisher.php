<?php

namespace App\Services\SocialProviders;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class PostForMePublisher implements Publisher
{
    public function __construct(private PostForMe $provider) {}

    public function canPublish(int $userId, string $connectionId, string $channel, string $format, array $options = []): bool
    {
        if (config('social_studio.dispatch_enabled') !== true
            || ! in_array($channel, $this->provider->publishingChannels(), true)
            || ! in_array($format, PostForMe::FORMATS[$channel] ?? [], true)) {
            return false;
        }
        $title = trim($options['title'] ?? '');
        $valid = match ($channel) {
            'youtube' => $title !== '' && mb_strlen($title) <= 100 && in_array($options['privacy'] ?? null, ['private', 'public', 'unlisted'], true) && in_array($options['audience'] ?? null, ['kids', 'adults'], true),
            'pinterest' => preg_match('/^\d{1,40}$/D', $options['boardId'] ?? ''),
            default => true,
        };

        return $valid && $this->provider->connection($userId, $connectionId, $channel) !== null;
    }

    private function options(string $channel, string $format, array $options): array
    {
        $placement = match ($format) {
            'reel' => 'reels', 'story' => 'stories', default => 'timeline',
        };

        return match ($channel) {
            'instagram', 'facebook', 'threads' => ['placement' => $placement],
            'pinterest' => ['board_ids' => [$options['boardId']]],
            'youtube' => ['title' => $options['title'], 'privacy_status' => $options['privacy'],
                'made_for_kids' => $options['audience'] === 'kids', 'localizations' => null],
            'tiktok' => ['is_draft' => true],
            default => [],
        };
    }

    public function validMedia(string $channel, string $format, string $caption, array $files): bool
    {
        $maxFiles = $format === 'carousel' ? match ($channel) {
            'x' => 4, 'instagram', 'linkedin' => 10, default => 20
        } : 1;
        $captionLimit = match ($channel) {
            'x' => 280, 'threads' => 500, 'instagram' => 2200, 'linkedin' => 3000, 'youtube' => 5000,
            'pinterest' => 800, 'tiktok' => 2200, default => 10000
        };
        if (! $files || count($files) > $maxFiles || mb_strlen($caption) > $captionLimit) {
            return false;
        }
        foreach ($files as $file) {
            if (! is_file($file['path']) || ! is_readable($file['path']) || ! filesize($file['path']) || filesize($file['path']) > 30000000
                || ! in_array($file['mime'], ['image/jpeg', 'image/png', 'video/mp4'], true)
                || ($format === 'reel' && $file['mime'] !== 'video/mp4')
                || ($file['mime'] === 'video/mp4' && ! in_array($format, ['reel', 'story'], true))) {
                return false;
            }
        }

        return true;
    }

    private function remaining(int $deadline, int $maximum): int
    {
        $remaining = (int) floor(($deadline - hrtime(true)) / 1_000_000_000);
        if ($remaining < 1) {
            throw new RuntimeException('Upload time exceeded.');
        }

        return min($maximum, $remaining);
    }

    private function upload(array $file, string $altText, int $deadline): array
    {
        $ticket = $this->provider->api()->timeout($this->remaining($deadline, 20))->post('media/create-upload-url');
        $upload = $ticket->json('upload_url');
        $media = $ticket->json('media_url');
        if (! $ticket->successful()
            || ! in_array(PostForMe::httpsHost($upload), config('services.post_for_me.upload_hosts'), true)
            || ! in_array(PostForMe::httpsHost($media), config('services.post_for_me.media_hosts'), true)) {
            throw new RuntimeException('Unexpected media destination.');
        }
        // Separate client: the signed storage URL must never receive the project bearer token.
        $body = Utils::streamFor(fopen($file['path'], 'rb'));
        try {
            $response = Http::withoutRedirecting()->connectTimeout(5)->timeout($this->remaining($deadline, 60))
                ->withBody($body, $file['mime'])->send('PUT', $upload);
            if (! $response->successful()) {
                throw new RuntimeException('Upload failed.');
            }
        } finally {
            $body->close();
        }

        $item = ['url' => $media];
        if (str_starts_with($file['mime'], 'image/') && filled($altText)) {
            $item['alt_text'] = $altText;
        }

        return $item;
    }

    public function publish(int $userId, string $connectionId, string $channel, string $format, string $caption, string $altText, array $files, array $options = [], ?callable $beforeSubmit = null, ?string $postId = null): array
    {
        $blocked = ['status' => 'failed', 'error' => 'Check the selected account, format and file sizes. No post was submitted.'];
        if (! $this->validMedia($channel, $format, $caption, $files) || ! $this->canPublish($userId, $connectionId, $channel, $format, $options)) {
            return $blocked;
        }
        $submitted = false;
        // Reserve time for the final identity check, HTTP request and atomic receipt update.
        $deadline = hrtime(true) + 285_000_000_000;
        try {
            if (! $this->provider->verify($userId, $connectionId, $channel)) {
                return $blocked;
            }
            $media = [];
            foreach ($files as $file) {
                if (! $this->canPublish($userId, $connectionId, $channel, $format, $options)
                    || ($beforeSubmit && ! $beforeSubmit(false))) {
                    return ['status' => 'needs_attention'];
                }
                $media[] = $this->upload($file, $altText, $deadline);
            }

            return Cache::lock('social-profile:'.$userId, 120)->block(5, function () use (&$submitted, $userId, $channel, $format, $options, $caption, $connectionId, $media, $blocked, $beforeSubmit, $postId) {
                if (! $this->canPublish($userId, $connectionId, $channel, $format, $options)
                    || ! ($row = $this->provider->verify($userId, $connectionId, $channel))) {
                    return $blocked;
                }
                $payload = ['caption' => $caption, 'social_accounts' => [$row->post_for_me_id],
                    'external_id' => 'repro_'.($postId ?? Str::uuid()), 'media' => $media];
                $configuration = $this->options($channel, $format, $options);
                if ($configuration) {
                    $payload['platform_configurations'] = [$channel => $configuration];
                }
                $client = $this->provider->api()->timeout(60);
                if ($beforeSubmit && ! $beforeSubmit()) {
                    return ['status' => 'needs_attention'];
                }
                // external_id is a reconciliation reference, not a guarantee that retrying is safe.
                $submitted = true;
                $response = $client->post('social-posts', $payload);
                $id = $response->json('id');
                $accounts = $response->json('social_accounts');
                if (! $response->successful() || ! $this->validId($id)
                    || $response->json('external_id') !== $payload['external_id']
                    || ! is_array($accounts) || ! array_is_list($accounts) || count($accounts) !== 1
                    || ! $this->provider->matches($userId, $row, $accounts[0])
                    || ! in_array($response->json('status'), ['scheduled', 'processing', 'processed'], true)) {
                    return $this->unknown();
                }

                // Even a processed post can contain a failed destination. Only the result proves delivery.
                return $this->pending($id) + ['providerAccountId' => $row->post_for_me_id];
            });
        } catch (Throwable) {
            return $submitted ? $this->unknown() : $blocked;
        }
    }

    public function poll(int $clientId, array $post): array
    {
        $id = $post['providerRequestId'] ?? $post['receiptId'] ?? null;
        if (! $this->validId($id)) {
            return $this->unknown();
        }
        $unknown = $this->unknown() + ['providerRequestId' => $id];
        $channel = $post['channel'];
        $destination = $post['providerAccountId'] ?? $this->provider->connection($clientId, $post['connectionId'] ?? '', $channel)?->post_for_me_id;
        if (! $this->validId($destination)) {
            return $unknown;
        }
        try {
            $response = $this->provider->api()->get('social-post-results', [
                'post_id' => $id, 'social_account_id' => $destination, 'limit' => 2,
            ]);
            if (! $response->successful()) {
                return $this->pending($id);
            }
            $data = $response->json('data');
            $meta = $response->json('meta');
            if (! is_array($data) || ! array_is_list($data) || count($data) > 1
                || ($meta['total'] ?? null) !== count($data) || ($meta['offset'] ?? null) !== 0
                || ! empty($meta['next'])) {
                return $unknown;
            }
            if (! $data) {
                return $this->pending($id);
            }
            $result = $data[0];
            if (($result['post_id'] ?? null) !== $id || ($result['social_account_id'] ?? null) !== $destination
                || ! $this->validId($result['id'] ?? null)) {
                return $unknown;
            }
            if (($result['success'] ?? null) === false) {
                return ['status' => 'failed', 'providerRequestId' => $id];
            }
            if (($result['success'] ?? null) !== true || ! empty($result['error'])) {
                return $unknown;
            }
            if ($channel === 'tiktok') {
                return ['status' => 'manual_ready', 'providerRequestId' => $id, 'receiptId' => $result['id']];
            }
            $native = $result['platform_data']['id'] ?? null;
            if (! is_string($native) || $native === '0' || ! preg_match('/^[^\s\x00-\x1f\x7f]{1,255}$/D', $native)) {
                return $unknown;
            }
            $url = $result['platform_data']['url'] ?? null;

            return ['status' => 'published', 'providerRequestId' => $id, 'receiptId' => $native,
                'receiptUrl' => PostForMe::httpsHost($url) ? $url : null];
        } catch (Throwable) {
            // The worker limits read-only retries. Never resubmit a pending request.
            return $this->pending($id);
        }
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $id);
    }

    private function pending(string $id): array
    {
        return ['status' => 'processing', 'providerRequestId' => $id, 'receiptId' => $id];
    }

    private function unknown(): array
    {
        return ['status' => 'unknown', 'error' => 'Check the destination account before creating another post.'];
    }
}
