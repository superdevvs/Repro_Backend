<?php

namespace App\Services\SocialStudio;

use App\Exceptions\PublicApiException;
use App\Models\User;
use App\Services\SocialProviders\Publisher;
use App\Services\SocialProviders\SocialAccounts;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class SocialPosts
{
    public const CHANNELS = [
        'instagram' => 'Instagram', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn',
        'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'threads' => 'Threads', 'x' => 'X',
        'pinterest' => 'Pinterest', 'google_business' => 'Google Business Profile', 'bluesky' => 'Bluesky',
        'snapchat' => 'Snapchat', 'whatsapp' => 'WhatsApp', 'nextdoor' => 'Nextdoor',
        'reddit' => 'Reddit', 'mastodon' => 'Mastodon', 'telegram' => 'Telegram',
    ];

    public function __construct(private readonly SocialMedia $media, private readonly SocialDesigns $designs) {}

    public function enabled(string $channel): bool
    {
        return isset(self::CHANNELS[$channel])
            && config('social_studio.dispatch_enabled') === true
            && in_array($channel, config('social_studio.direct_channels', []), true);
    }

    public function channels(): array
    {
        $available = app(SocialAccounts::class)->publishingChannels();
        $result = [];
        foreach (self::CHANNELS as $code => $name) {
            $result[] = compact('code', 'name') + ['manual' => true,
                'direct' => $this->enabled($code) && in_array($code, $available, true)];
        }

        return $result;
    }

    public function ready(User $user, string $format, array $destination): bool
    {
        if (! $this->enabled($destination['channel']) || empty($destination['connectionId'])) {
            return false;
        }

        try {
            return app(Publisher::class)->canPublish((int) $user->id, $destination['connectionId'],
                $destination['channel'], $format, $destination['options'] ?? []);
        } catch (\Throwable) {
            return false;
        }
    }

    private function rows(User $user)
    {
        return DB::table('social_posts')->where('client_id', $user->id);
    }

    public function list(User $user, int $page): array
    {
        return $this->rows($user)->orderByDesc('scheduled_at')->orderBy('id')->forPage($page, 100)
            ->get()->map(fn ($post) => $this->present($post))->all();
    }

    public function details(User $user, string $id): array
    {
        $post = $this->rows($user)->find($id);
        abort_unless($post, 404);
        $events = DB::table('social_post_events')->where('post_id', $id)->orderBy('id')->get()
            ->map(fn ($e) => ['status' => $e->status, 'reason' => $e->reason, 'at' => SocialDesigns::iso($e->created_at)]);

        return $this->present($post) + ['design' => $this->designs->get($user, $post->design_id, $post->version), 'events' => $events];
    }

    public function present(object $post): array
    {
        return ['id' => $post->id, 'designId' => $post->design_id, 'version' => (int) $post->version,
            'status' => $post->status, 'channel' => $post->channel, 'mode' => $post->mode,
            'connectionId' => $post->connection_id, 'timezone' => $post->timezone,
            'scheduledAt' => SocialDesigns::iso($post->scheduled_at), 'approvedAt' => SocialDesigns::iso($post->approved_at),
            'reminderAt' => SocialDesigns::iso($post->reminder_at), 'finishedAt' => SocialDesigns::iso($post->finished_at),
            'receiptId' => $post->receipt_id, 'providerRequestId' => $post->provider_request_id,
            'receiptUrl' => $post->receipt_url, 'error' => $post->error]
            + json_decode($post->payload, true, 512, JSON_THROW_ON_ERROR);
    }

    private function replay(User $user, string $key, string $hash): ?array
    {
        $rows = $this->rows($user)->where('request_key', $key)->get();
        if ($rows->isEmpty()) {
            return null;
        }
        if (! hash_equals($rows->first()->request_hash, $hash)) {
            throw new PublicApiException('This approval key was used for another post.', 'idempotency_conflict', 409);
        }

        return $rows->map(fn ($post) => $this->present($post))->all();
    }

    public function approval(User $user, string $key): array
    {
        return $this->rows($user)->where('request_key', $key)->orderBy('channel')->get()
            ->map(fn ($post) => $this->present($post))->all();
    }

    public function schedule(User $user, array $input, string $key): array
    {
        if (! Str::isUuid($key)) {
            throw new PublicApiException('Include a unique approval key.', 'missing_idempotency_key');
        }
        $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
        if ($existing = $this->replay($user, $key, $hash)) {
            return $existing;
        }
        $time = SocialDesigns::instant($input['scheduledAt']);
        if ($time->lt(now()->subMinutes(2)) || $time->gt(now()->addDays(90))) {
            throw new PublicApiException('Choose a time within the next 90 days.', 'invalid_time');
        }
        $design = $this->designs->get($user, $input['designId']);
        if ($design['version'] !== (int) $input['version']) {
            $this->stale();
        }
        $this->media->sources($user, $design['listingId'], $design['assetIds']);
        $rows = [];
        $verified = [];
        $stamp = now('UTC');
        foreach ($input['destinations'] as $dest) {
            $direct = $dest['mode'] === 'direct';
            if ($direct && ! $this->ready($user, $design['format'], $dest)) {
                throw new PublicApiException('Check this account and format or choose a manual reminder.', 'connection_not_ready', 409);
            }
            if (! $direct && ! empty($dest['connectionId'])) {
                throw new PublicApiException('A manual reminder cannot use a connected account.', 'invalid_destination');
            }
            if ($direct) {
                // Only private, checksummed render uploads can reach provider adapters.
                $missing = array_values(array_unique(array_diff($dest['assetIds'], array_keys($verified))));
                if ($missing) {
                    $verified += array_column($this->media->rendered($user, $missing), null, 'id');
                }
                $files = array_map(fn ($id) => $verified[$id], $dest['assetIds']);
                if (! app(Publisher::class)->validMedia($dest['channel'], $design['format'], (string) ($dest['caption'] ?? ''), $files)) {
                    throw new PublicApiException('Check the caption, media type, file count and file size for this destination.', 'unsupported_render');
                }
            } else {
                $this->media->sources($user, $design['listingId'], $dest['assetIds']);
            }
            $payload = ['title' => $design['title'], 'format' => $design['format'], 'assetIds' => $dest['assetIds'],
                'caption' => (string) ($dest['caption'] ?? ''), 'altText' => (string) ($dest['altText'] ?? ''),
                'options' => $dest['options'] ?? []];
            $rows[] = ['id' => (string) Str::uuid(), 'client_id' => $user->id, 'design_id' => $design['id'],
                'version' => $design['version'], 'request_key' => $key, 'request_hash' => $hash, 'channel' => $dest['channel'],
                'mode' => $dest['mode'], 'connection_id' => $dest['connectionId'] ?? null,
                'timezone' => $input['timezone'], 'scheduled_at' => $time, 'status' => 'scheduled',
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'approved_at' => $stamp,
                'rights_confirmed_at' => $stamp, 'created_at' => $stamp, 'updated_at' => $stamp];
        }

        return LockedWrite::run(fn () => DB::transaction(function () use ($user, $rows, $design, $key, $hash) {
            // Serialize simultaneous approvals even for different designs reusing the same account-scoped key.
            DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['id']);
            $current = DB::table('social_designs')->where(['client_id' => $user->id, 'id' => $design['id']])->lockForUpdate()->first();
            if ($existing = $this->replay($user, $key, $hash)) {
                return $existing;
            }
            if (! $current || (int) $current->version !== $design['version']) {
                $this->stale();
            }
            foreach ($rows as $row) {
                if ($this->rows($user)->where(['design_id' => $row['design_id'], 'version' => $row['version'],
                    'channel' => $row['channel'], 'connection_id' => $row['connection_id'], 'scheduled_at' => $row['scheduled_at']])
                    ->whereNotIn('status', ['cancelled', 'failed'])->exists()) {
                    throw new PublicApiException('This version is already scheduled for that account and time.', 'duplicate_post', 409);
                }
                DB::table('social_posts')->insert($row);
                $this->event($row['id'], 'scheduled');
            }

            return $this->replay($user, $key, $hash);
        }), 'social.schedule');
    }

    private function stale(): never
    {
        throw new PublicApiException('Review and approve the latest saved design.', 'stale_design', 409);
    }

    private function event(string $id, string $status, ?string $reason = null): void
    {
        DB::table('social_post_events')->insert(['post_id' => $id, 'status' => $status, 'reason' => $reason, 'created_at' => now('UTC')]);
    }

    /** The state transition and its receipt are atomic. Never hold this transaction over provider I/O. */
    public function change(object $post, string $status, array $fields = []): bool
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($post, $status, $fields) {
            $count = DB::table('social_posts')->where(['id' => $post->id, 'client_id' => $post->client_id,
                'status' => $post->status, 'updated_at' => $post->updated_at, 'checks' => $post->checks])
                ->update(['status' => $status, 'updated_at' => now('UTC')] + $fields + ['error' => null]);
            if ($count) {
                $this->event($post->id, $status, $fields['error'] ?? null);
            }

            return (bool) $count;
        }), 'social.transition');
    }

    public function resolve(User $user, string $id, bool $complete, ?string $url = null): array
    {
        $post = $this->rows($user)->find($id);
        abort_unless($post, 404);
        $status = $complete ? 'manual_completed' : 'cancelled';
        if ($post->status === $status) {
            return $this->present($post);
        }
        $inbox = $post->channel === 'tiktok' && $post->mode === 'direct' && $post->receipt_id;
        $allowed = $complete ? ($post->mode === 'manual' || $inbox) && $post->status === 'manual_ready'
            : in_array($post->status, ['scheduled', 'needs_attention'], true)
                || ($post->mode === 'manual' && $post->status === 'manual_ready');
        if (! $allowed || ! $this->change($post, $status, ['finished_at' => now('UTC'), 'receipt_url' => $url])) {
            throw new PublicApiException('This post has changed. Refresh to check its status.', 'post_changed', 409);
        }

        return $this->present($this->rows($user)->find($id));
    }
}
