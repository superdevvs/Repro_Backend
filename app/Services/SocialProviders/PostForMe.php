<?php

namespace App\Services\SocialProviders;

use App\Support\LockedWrite;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class PostForMe implements SocialAccounts
{
    public const FORMATS = [
        'instagram' => ['image', 'custom', 'carousel', 'reel', 'story'],
        'facebook' => ['image', 'custom', 'carousel', 'reel', 'story'],
        'linkedin' => ['image', 'custom', 'carousel', 'reel'],
        'youtube' => ['reel'],
        'tiktok' => ['reel', 'image', 'carousel', 'custom'],
        'threads' => ['image', 'custom', 'carousel', 'reel'],
        'x' => ['image', 'custom', 'carousel', 'reel'],
        'pinterest' => ['image', 'custom', 'reel'],
    ];

    private const AUTH_HOSTS = [
        'instagram' => ['instagram.com', 'www.instagram.com', 'api.instagram.com', 'facebook.com', 'www.facebook.com'],
        'facebook' => ['facebook.com', 'www.facebook.com'],
        'linkedin' => ['linkedin.com', 'www.linkedin.com'],
        'youtube' => ['accounts.google.com'],
        'tiktok' => ['tiktok.com', 'www.tiktok.com'],
        'threads' => ['threads.net', 'www.threads.net', 'threads.com', 'www.threads.com'],
        'x' => ['x.com', 'www.x.com', 'api.x.com', 'twitter.com', 'www.twitter.com', 'api.twitter.com'],
        'pinterest' => ['pinterest.com', 'www.pinterest.com'],
    ];

    public function channels(): array
    {
        if (blank(config('services.post_for_me.api_key'))) {
            return [];
        }

        return array_values(array_intersect(array_keys(self::FORMATS), config('social_studio.direct_channels', [])));
    }

    public function publishingChannels(): array
    {
        return config('services.post_for_me.upload_hosts') && config('services.post_for_me.media_hosts')
            ? $this->channels() : [];
    }

    public function api(): PendingRequest
    {
        $key = config('services.post_for_me.api_key');
        if (blank($key)) {
            throw new RuntimeException('Provider unavailable.');
        }

        return Http::baseUrl('https://api.postforme.dev/v1')->acceptJson()
            ->withoutRedirecting()->connectTimeout(5)->timeout(20)->withToken($key);
    }

    public static function httpsHost(mixed $url): ?string
    {
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return null;
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? 443) !== 443 || ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        return $host;
    }

    private function externalId(int $userId): ?string
    {
        $reference = DB::table('social_provider_profiles')->where('user_id', $userId)->value('reference');

        return $reference ? 'repro_'.$reference : null;
    }

    public function link(int $userId, string $channel): string
    {
        if (! in_array($channel, $this->channels(), true)) {
            throw new RuntimeException('Unknown channel.');
        }

        return Cache::lock('social-profile:'.$userId, 90)->block(3, function () use ($userId, $channel) {
            LockedWrite::run(fn () => DB::table('social_provider_profiles')->insertOrIgnore([
                'user_id' => $userId, 'reference' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
            ]));
            $external = $this->externalId($userId) ?? throw new RuntimeException('Profile unavailable.');
            $payload = ['platform' => $channel, 'external_id' => $external, 'permissions' => ['posts'], 'force_reauth' => true];
            if ($channel === 'linkedin') {
                $payload['platform_data']['linkedin'] = ['connection_type' => 'organization'];
            }
            $response = $this->api()->post('social-accounts/auth-url', $payload);
            $url = $response->json('url');
            $host = self::httpsHost($url);
            if (! $response->successful() || $response->json('platform') !== $channel || ! $host
                || ! ($host === 'postforme.dev' || str_ends_with($host, '.postforme.dev') || in_array($host, self::AUTH_HOSTS[$channel], true))) {
                throw new RuntimeException('Link unavailable.');
            }

            return $url;
        });
    }

    private function rows(int $userId): Builder
    {
        return DB::table('social_provider_accounts')->where('user_id', $userId)->whereNotNull('post_for_me_id');
    }

    public function accounts(int $userId): array
    {
        $channels = $this->channels();
        $rows = $this->rows($userId)->orderBy('channel')->orderBy('label')->orderBy('id')->get();

        // Several company pages can have the same display name. Disambiguate with local IDs only.
        $duplicates = $rows->countBy(fn ($row) => $row->channel.'|'.$row->label);

        return ['configured' => count($channels) > 0, 'channels' => $channels, 'accounts' => $rows->map(fn ($row) => [
            'id' => $row->id, 'channel' => $row->channel,
            'label' => $duplicates[$row->channel.'|'.$row->label] > 1 ? $row->label.' · '.substr($row->id, 0, 8) : $row->label,
            'disconnectPending' => (bool) $row->disconnect_pending,
            'formats' => ! $row->disconnect_pending && in_array($row->channel, $channels, true) ? self::FORMATS[$row->channel] : [],
        ])->all()];
    }

    // The API can include access and refresh tokens. Project only the minimum identity fields.
    private function identity(array $account, string $external, string $status = 'connected'): array
    {
        $id = $account['id'] ?? null;
        $channel = $account['platform'] ?? null;
        $native = $account['user_id'] ?? null;
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $id)
            || ! is_string($channel) || ! is_string($native) || blank($native)
            || ($account['external_id'] ?? null) !== $external || ($account['status'] ?? null) !== $status) {
            throw new RuntimeException('Account identity unavailable.');
        }
        $name = trim((string) ($account['username'] ?? ''));
        $display = trim((string) ($account['metadata']['display_name'] ?? ''));
        $label = $name !== '' ? $name : ($display !== '' ? $display : 'Connected profile');

        return ['post_for_me_id' => $id, 'channel' => $channel, 'label' => Str::limit($label, 160),
            'identity_hash' => hash('sha256', json_encode([$external, $channel, $id, $native], JSON_THROW_ON_ERROR))];
    }

    private function identities(string $external): array
    {
        $found = [];
        $offset = 0;
        $total = null;
        $deadline = hrtime(true) + 55_000_000_000;
        do {
            $remaining = (int) floor(($deadline - hrtime(true)) / 1_000_000_000);
            if ($remaining < 1) {
                throw new RuntimeException('Account refresh timed out.');
            }
            $response = $this->api()->timeout(min(20, $remaining))->get('social-accounts', [
                'external_id' => $external, 'status' => 'connected', 'limit' => 50, 'offset' => $offset,
            ]);
            $data = $response->json('data');
            $meta = $response->json('meta');
            $total ??= $meta['total'] ?? null;
            if (! $response->successful() || ! is_array($data) || ! array_is_list($data)
                || ! is_int($total) || ($meta['total'] ?? null) !== $total || ($meta['offset'] ?? null) !== $offset
                || $offset + count($data) > $total || (! $data && $offset < $total)) {
                throw new RuntimeException('Incomplete account list.');
            }
            foreach ($data as $account) {
                $row = $this->identity($account, $external);
                $id = $row['post_for_me_id'];
                if (isset($found[$id])) {
                    throw new RuntimeException('Duplicate account.');
                }
                $found[$id] = $row;
            }
            $offset += count($data);
            // Derive offsets locally. Never send the project token to a returned pagination URL.
            if (($offset < $total) !== filled($meta['next'] ?? null)) {
                throw new RuntimeException('Inconsistent account list.');
            }
        } while ($offset < $total);

        return $found;
    }

    public function sync(int $userId): array
    {
        $external = $this->externalId($userId);
        if (! $external || ! $this->channels()) {
            return $this->accounts($userId);
        }

        return Cache::lock('social-profile:'.$userId, 90)->block(3, function () use ($userId, $external) {
            $found = $this->identities($external);
            LockedWrite::run(fn () => DB::transaction(function () use ($userId, $found) {
                $rows = $this->rows($userId);
                $current = (clone $rows)->get()->keyBy('post_for_me_id');
                (clone $rows)->whereNotIn('post_for_me_id', array_keys($found))->delete();
                foreach ($found as $remoteId => $row) {
                    $old = $current->get($remoteId);
                    if ($old && $old->identity_hash === $row['identity_hash']) {
                        (clone $rows)->where('id', $old->id)->update(['label' => $row['label'], 'updated_at' => now()]);

                        continue;
                    }
                    // A new local UUID prevents old approvals from following a replaced account.
                    if ($old) {
                        (clone $rows)->where('id', $old->id)->delete();
                    }
                    if (in_array($row['channel'], $this->channels(), true)) {
                        DB::table('social_provider_accounts')->insert($row + [
                            'id' => (string) Str::uuid(), 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }));

            return $this->accounts($userId);
        });
    }

    public function connection(int $userId, string $id, string $channel): ?object
    {
        return $this->rows($userId)->where(['id' => $id, 'channel' => $channel, 'disconnect_pending' => false])->first();
    }

    public function matches(int $userId, object $row, array $account, string $status = 'connected'): bool
    {
        $external = $this->externalId($userId);

        return $external && $this->identity($account, $external, $status)['identity_hash'] === $row->identity_hash;
    }

    public function verify(int $userId, string $id, string $channel): ?object
    {
        $row = $this->connection($userId, $id, $channel);
        if (! $row) {
            return null;
        }
        $response = $this->api()->get('social-accounts/'.$row->post_for_me_id);

        return $response->successful() && $this->matches($userId, $row, $response->json()) ? $row : null;
    }

    public function disconnect(int $userId, string $id): array
    {
        return Cache::lock('social-profile:'.$userId, 90)->block(3, function () use ($userId, $id) {
            $query = $this->rows($userId)->where('id', $id);
            $row = (clone $query)->first() ?? throw new RuntimeException('Account missing.');
            // Block queued submissions even if the provider is offline or the account has changed.
            LockedWrite::run(fn () => (clone $query)->update(['disconnect_pending' => true, 'updated_at' => now()]));
            $path = 'social-accounts/'.$row->post_for_me_id;
            $account = $this->api()->get($path);
            $status = $account->json('status');
            if (! $account->successful() || ! in_array($status, ['connected', 'disconnected'], true)
                || ! $this->matches($userId, $row, $account->json(), $status)) {
                throw new RuntimeException('Account changed.');
            }
            if ($status === 'connected') {
                $response = $this->api()->post($path.'/disconnect');
                if (! $response->successful() || ! $this->matches($userId, $row, $response->json(), 'disconnected')) {
                    throw new RuntimeException('Unlink needs reconciliation.');
                }
            }
            LockedWrite::run(fn () => $query->delete());

            return $this->accounts($userId);
        });
    }
}
