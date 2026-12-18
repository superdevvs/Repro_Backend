<?php

namespace App\Services\SocialProviders;

use App\Support\LockedWrite;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class Ayrshare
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
        'google_business' => ['image', 'custom'],
        'bluesky' => ['image', 'custom', 'carousel', 'reel'],
        'snapchat' => ['story', 'reel'],
        'reddit' => ['image', 'custom'],
        'telegram' => ['image', 'custom', 'reel'],
    ];

    public function channels(): array
    {
        if (! filled(config('services.ayrshare.api_key'))) {
            return [];
        }

        return array_values(array_intersect(array_keys(self::FORMATS), config('social_studio.direct_channels', [])));
    }

    public static function platform(string $channel): string
    {
        return match ($channel) {
            'x' => 'twitter','google_business' => 'gmb',default => $channel
        };
    }

    private function base(): PendingRequest
    {
        $key = config('services.ayrshare.api_key');
        if (! filled($key)) {
            throw new RuntimeException('Provider unavailable.');
        }

        return Http::baseUrl('https://api.ayrshare.com/api')->acceptJson()
            ->withoutRedirecting()->connectTimeout(5)->timeout(20)->withToken($key);
    }

    public function scoped(int $userId): PendingRequest
    {
        $encrypted = DB::table('social_provider_profiles')->where('user_id', $userId)->value('encrypted_key');
        if (! $encrypted || ! ($key = Crypt::decryptString($encrypted))) {
            throw new RuntimeException('No profile.');
        }

        return $this->base()->withHeaders(['Profile-Key' => $key]);
    }

    public function link(int $userId, string $channel): string
    {
        if (! in_array($channel, $this->channels(), true)) {
            throw new RuntimeException('Unknown channel.');
        }

        return Cache::lock('social-profile:'.$userId, 90)->block(3, function () use ($userId, $channel) {
            // Reserve first. An ambiguous create must be reconciled by reference, never retried blind.
            $reference = (string) Str::uuid();
            $reserved = LockedWrite::run(fn () => DB::table('social_provider_profiles')->insertOrIgnore([
                'user_id' => $userId, 'reference' => $reference, 'created_at' => now(), 'updated_at' => now(),
            ]));
            if ($reserved) {
                $response = $this->base()->post('profiles', ['title' => 'Studio '.$reference]);
                if ($response->successful() && $response->json('status') === 'success' && filled($response->json('profileKey'))) {
                    $encrypted = Crypt::encryptString($response->json('profileKey'));
                    LockedWrite::run(fn () => DB::table('social_provider_profiles')->where('reference', $reference)->update(['encrypted_key' => $encrypted, 'updated_at' => now()]));
                } else {
                    if ($response->clientError() && in_array($response->status(), [400, 401, 403, 422], true)) {
                        LockedWrite::run(fn () => DB::table('social_provider_profiles')->where('reference', $reference)->whereNull('encrypted_key')->delete());
                    }
                    throw new RuntimeException('Profile setup failed.');
                }
            }
            $response = $this->scoped($userId)->post('profiles/link-sessions', ['allowedSocial' => [self::platform($channel)]]);
            $url = $response->json('url');
            if (! $response->successful() || ! is_string($url) || ! preg_match('~^https://profile\.ayrshare\.com[/?]~D', $url)) {
                throw new RuntimeException('Link unavailable.');
            }

            return $url;
        });
    }

    public function accounts(int $userId): array
    {
        $channels = $this->channels();
        $rows = DB::table('social_provider_accounts')->where('user_id', $userId)->get();

        return ['configured' => count($channels) > 0, 'channels' => $channels, 'accounts' => $rows->map(fn ($row) => [
            'id' => $row->id, 'channel' => $row->channel, 'label' => $row->label,
            'formats' => in_array($row->channel, $channels, true) ? self::FORMATS[$row->channel] : [],
        ])->all()];
    }

    private function identities(int $userId): array
    {
        $response = $this->scoped($userId)->get('user');
        $active = $response->json('activeSocialAccounts');
        $names = $response->json('displayNames');
        if (! $response->successful() || ! is_array($active) || ! is_array($names)) {
            throw new RuntimeException('Account data unavailable.');
        }
        $found = [];
        foreach ($names as $profile) {
            $platform = $profile['platform'] ?? null;
            if (! $platform || ! in_array($platform, $active, true)) {
                continue;
            }
            $channel = match ($platform) {
                'twitter' => 'x','gmb' => 'google_business',default => $platform
            };
            if (! isset(self::FORMATS[$channel])) {
                continue;
            }
            $identity = match ($platform) {
                'youtube' => $profile['channelId'] ?? null,
                'gmb' => $profile['placeId'] ?? null,
                'reddit' => $profile['username'] ?? $profile['profileUrl'] ?? null,
                default => $profile['id'] ?? null,
            };
            if (! filled($identity)) {
                continue;
            }
            if (isset($found[$channel])) {
                throw new RuntimeException('Ambiguous account.');
            }
            $found[$channel] = ['identity_hash' => hash('sha256', $platform.'|'.$identity.'|'.($profile['created'] ?? '')),
                'label' => Str::limit((string) ($profile['pageName'] ?? $profile['username'] ?? $profile['displayName'] ?? $identity), 160)];
        }

        return $found;
    }

    public function sync(int $userId): array
    {
        if (! DB::table('social_provider_profiles')->where('user_id', $userId)->exists()) {
            return $this->accounts($userId);
        }

        return Cache::lock('social-profile:'.$userId, 90)->block(3, function () use ($userId) {
            $found = $this->identities($userId);
            LockedWrite::run(fn () => DB::transaction(function () use ($userId, $found) {
                $rows = DB::table('social_provider_accounts')->where('user_id', $userId);
                $current = (clone $rows)->get()->keyBy('channel');
                (clone $rows)->whereNotIn('channel', array_keys($found))->delete();
                foreach ($found as $channel => $row) {
                    $old = $current->get($channel);
                    if (! $old && ! in_array($channel, $this->channels(), true)) {
                        continue;
                    }
                    // New connection IDs prevent old approvals from following a changed account.
                    if (! $old || $old->identity_hash !== $row['identity_hash']) {
                        (clone $rows)->where('channel', $channel)->delete();
                        DB::table('social_provider_accounts')->insert($row + ['id' => (string) Str::uuid(), 'user_id' => $userId, 'channel' => $channel, 'created_at' => now(), 'updated_at' => now()]);
                    } else {
                        (clone $rows)->where('id', $old->id)->update(['label' => $row['label'], 'updated_at' => now()]);
                    }
                }
            }));

            return $this->accounts($userId);
        });
    }

    public function verify(int $userId, string $id, string $channel): bool
    {
        $row = DB::table('social_provider_accounts')->where(['user_id' => $userId, 'id' => $id, 'channel' => $channel])->first();

        return $row && ($this->identities($userId)[$channel]['identity_hash'] ?? null) === $row->identity_hash;
    }

    public function disconnect(int $userId, string $id): array
    {
        return Cache::lock('social-profile:'.$userId, 90)->block(3, function () use ($userId, $id) {
            $query = DB::table('social_provider_accounts')->where(['user_id' => $userId, 'id' => $id]);
            $channel = (clone $query)->value('channel');
            if (! $channel || ! $this->verify($userId, $id, $channel)) {
                throw new RuntimeException('Account changed.');
            }
            // Revoke locally first, so a timeout cannot leave a queued post enabled.
            LockedWrite::run(fn () => (clone $query)->delete());
            $response = $this->scoped($userId)->delete('profiles/social', ['platform' => self::platform($channel)]);
            if (! $response->successful() || $response->json('status') !== 'success') {
                throw new RuntimeException('Unlink needs reconciliation.');
            }

            return $this->accounts($userId);
        });
    }
}
