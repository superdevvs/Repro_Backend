<?php

namespace App\Services\SocialProviders;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class Publisher
{
    public function __construct(private Ayrshare $provider) {}

    public function canPublish(int $userId, string $connectionId, string $channel, string $format, array $options = []): bool
    {
        if (! config('social_studio.dispatch_enabled') ||
            ! in_array($channel, $this->provider->channels(), true) ||
            ! in_array($format, Ayrshare::FORMATS[$channel] ?? [], true)) {
            return false;
        }
        $title = trim($options['title'] ?? '');
        $valid = match ($channel) {
            'youtube' => $title !== '' && mb_strlen($title) <= 100 && in_array($options['privacy'] ?? null, ['private', 'public', 'unlisted'], true) && in_array($options['audience'] ?? null, ['kids', 'adults'], true),
            'pinterest' => preg_match('/^\d{1,40}$/D', $options['boardId'] ?? ''),
            'reddit' => $title !== '' && mb_strlen($title) <= 100 && preg_match('/^[\w]{2,21}$/D', $options['subreddit'] ?? ''),
            default => true,
        };

        return $valid && DB::table('social_provider_accounts')->where(['id' => $connectionId, 'user_id' => $userId, 'channel' => $channel])->exists();
    }

    private function options(string $channel, string $format, string $altText, array $o): array
    {
        $isPhoto = in_array($format, ['custom', 'image'], true);
        $alt = $isPhoto && filled($altText) ? ['altText' => [$altText]] : [];
        $meta = match ($format) {
            'reel' => ['reels' => true],'story' => ['stories' => true],default => []
        };

        return match ($channel) {
            'instagram' => ($meta || $alt) ? ['instagramOptions' => $meta + $alt] : [],
            'facebook' => $meta ? ['faceBookOptions' => $meta] : [],
            'linkedin' => $alt ? ['linkedInOptions' => $alt] : [],
            'pinterest' => ['pinterestOptions' => ['boardId' => $o['boardId']]],
            'reddit' => ['redditOptions' => ['title' => $o['title'], 'subreddit' => $o['subreddit']]],
            'youtube' => ['youTubeOptions' => ['title' => $o['title'], 'visibility' => $o['privacy'], 'madeForKids' => $o['audience'] === 'kids']],
            'snapchat' => $format === 'reel' ? ['snapChatOptions' => ['spotlight' => true]] : [],
            'tiktok' => ['tikTokOptions' => ['draft' => true]],
            default => [],
        };
    }

    public function validMedia(string $channel, string $format, string $caption, array $files): bool
    {
        $maxFiles = $format === 'carousel' ? match ($channel) {
            'x','bluesky' => 4,'instagram','linkedin' => 10,default => 20
        } : 1;
        $captionLimit = match ($channel) {
            'x' => 280,'bluesky' => 300,'threads' => 500,'instagram' => 2200,'linkedin' => 3000,'telegram' => 1024,default => 10000
        };
        if (! $files || count($files) > $maxFiles || mb_strlen($caption) > $captionLimit) {
            return false;
        }
        foreach ($files as $file) {
            if (! is_file($file['path']) || filesize($file['path']) > 30000000 ||
                ! in_array($file['mime'], ['image/jpeg', 'image/png', 'video/mp4'], true) ||
                ($format === 'reel' && $file['mime'] !== 'video/mp4') ||
                ($file['mime'] === 'video/mp4' && ! in_array($format, ['reel', 'story'], true))) {
                return false;
            }
        }

        return true;
    }

    public function publish(int $userId, string $connectionId, string $channel, string $format, string $caption, string $altText, array $files, array $options = [], ?callable $beforeSubmit = null): array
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
            $urls = [];
            foreach ($files as $file) {
                if (! $this->canPublish($userId, $connectionId, $channel, $format, $options)
                    || ($beforeSubmit && ! $beforeSubmit(false))) {
                    return ['status' => 'needs_attention'];
                }
                $remaining = (int) floor(($deadline - hrtime(true)) / 1_000_000_000);
                if ($remaining < 1) {
                    return $blocked;
                }
                $extension = match ($file['mime']) {
                    'video/mp4' => 'mp4','image/png' => 'png',default => 'jpg'
                };
                $name = Str::uuid().'.'.$extension;
                $handle = fopen($file['path'], 'rb');
                try {
                    $upload = $this->provider->scoped($userId)->timeout(min(60, $remaining))
                        ->attach('file', $handle, $name, ['Content-Type' => $file['mime']])
                        ->post('media/upload', ['fileName' => $name]);
                } finally {
                    if (is_resource($handle)) {
                        fclose($handle);
                    }
                }
                $url = $upload->json('url');
                if (! $upload->successful() || ! is_string($url) || ! preg_match('~^https://(?:[a-z0-9-]+\.)*ayrshare\.com/~i', $url)) {
                    return $blocked;
                }
                $urls[] = $url;
            }

            return Cache::lock('social-profile:'.$userId, 120)->block(5, function () use (&$submitted, $userId, $channel, $format, $options, $caption, $altText, $connectionId, $urls, $blocked, $beforeSubmit) {
                if (! $this->canPublish($userId, $connectionId, $channel, $format, $options) || ! $this->provider->verify($userId, $connectionId, $channel)) {
                    return $blocked;
                }
                $payload = ['post' => $caption, 'platforms' => [Ayrshare::platform($channel)], 'mediaUrls' => $urls] + $this->options($channel, $format, $altText, $options);
                $client = $this->provider->scoped($userId)->timeout(60);
                // Long uploads can outlive a listing release, account approval or a posting window.
                if ($beforeSubmit && ! $beforeSubmit()) {
                    return ['status' => 'needs_attention'];
                }
                // Deliberately no automatic retry. A timeout here can mean a real post exists.
                $submitted = true;
                $response = $client->post('post', $payload);
                if (! $response->successful() || ! is_array($response->json())) {
                    return $this->unknown();
                }

                return $this->receipt($channel, $response->json());
            });
        } catch (Throwable) {
            return $submitted ? $this->unknown() : $blocked;
        }
    }

    public function poll(int $clientId, array $post): array
    {
        // Reads may reconcile accepted requests while new submissions are paused.
        $id = $post['providerRequestId'] ?? $post['receiptId'] ?? '';
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $id)) {
            return $this->unknown();
        }
        if (isset($post['connectionId']) && ! DB::table('social_provider_accounts')->where([
            'id' => $post['connectionId'], 'user_id' => $clientId, 'channel' => $post['channel'],
        ])->exists()) {
            return $this->unknown();
        }
        try {
            $response = $this->provider->scoped($clientId)->get('history/'.$id);
            if ($response->successful() && $response->json('id') === $id) {
                return $this->receipt($post['channel'], $response->json());
            }
        } catch (Throwable) {
        }

        return ['status' => 'processing', 'receiptId' => $id];
    }

    private function unknown(): array
    {
        return ['status' => 'unknown', 'error' => 'Check the destination account before creating another post.'];
    }

    private function receipt(string $channel, array $data): array
    {
        $job = $data['id'] ?? null;
        $reference = is_string($job) && preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $job) ? ['providerRequestId' => $job] : [];
        $posts = $data['postIds'] ?? [];
        if (! empty($data['errors']) || ! is_array($posts) || ! array_is_list($posts) || count($posts) > 1) {
            return $this->unknown() + $reference;
        }
        $status = $data['status'] ?? null;
        $post = $posts[0] ?? [];
        if ($posts && (! is_array($post) || ($post['platform'] ?? null) !== Ayrshare::platform($channel))) {
            return $this->unknown() + $reference;
        }
        if ($status === 'success' && ($post['status'] ?? null) === 'success') {
            $url = $post['postUrl'] ?? '';
            $id = $post['id'] ?? null;
            if ((is_string($id) && preg_match('/^[^\s\x00-\x1f\x7f]{1,255}$/D', $id) && $id !== '0') || (is_int($id) && $id > 0)) {
                return $reference + ['status' => $channel === 'tiktok' ? 'manual_ready' : 'published', 'receiptId' => (string) $id,
                    'receiptUrl' => is_string($url) && filter_var($url, FILTER_VALIDATE_URL) && str_starts_with($url, 'https://') ? $url : null];
            }
        }
        if ($reference && in_array($status, ['pending', 'scheduled', 'processing', 'success'], true)
            && (! $posts || in_array($post['status'] ?? null, ['pending', 'scheduled', 'processing'], true))) {
            return $reference + ['status' => 'processing', 'receiptId' => $job];
        }

        return $this->unknown() + $reference;
    }
}
