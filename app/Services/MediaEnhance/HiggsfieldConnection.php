<?php

namespace App\Services\MediaEnhance;

use App\Models\OauthToken;
use App\Models\User;
use App\Support\LockedWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class HiggsfieldConnection
{
    public const RESOURCE = 'https://mcp.higgsfield.ai/mcp';
    public const ISSUER = 'https://higgsfield.ai/_clerk';
    public const COOKIE_PATH = '/api/integrations/higgsfield/oauth';
    private const PROVIDER = 'higgsfield-mcp';
    private const PENDING = 'higgsfield-mcp:pending';

    private function clientId(): string
    {
        return rtrim(config('app.url'), '/').self::COOKIE_PATH.'/client-metadata.json';
    }

    private function callback(): string
    {
        return rtrim(config('app.url'), '/').self::COOKIE_PATH.'/callback';
    }

    public function metadata(): array
    {
        return [
            'client_id' => $this->clientId(), 'client_name' => 'RePro Dashboard',
            'client_uri' => rtrim(config('app.url'), '/'), 'redirect_uris' => [$this->callback()],
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ];
    }

    public function connected(): bool
    {
        return $this->workspace() !== '' && $this->verifiedCredentials()->whereNotNull('refresh_token')->exists();
    }

    private function workspace(): string
    {
        return trim((string) config('services.topaz.higgsfield_workspace'));
    }

    private function verifiedCredentials(): Builder
    {
        return $this->credentials()->where('metadata->workspace_id', $this->workspace())->where('metadata->plan', 'ultra');
    }

    private function credentials(): Builder
    {
        return OauthToken::where('provider', self::PROVIDER)->where('account_type', 'shared')->whereNull('user_id');
    }

    private function locked(callable $action): mixed
    {
        return Cache::store('database')->lock('higgsfield-mcp:credentials', 45)->block(12, $action);
    }

    private function admin(?User $user): bool
    {
        if (! $user?->isAccountEligibleForAuthentication()) {
            return false;
        }

        foreach ([$user->role, ...($user->secondary_roles ?? [])] as $role) {
            if (in_array(strtolower(str_replace(['-', '_', ' '], '', (string) $role)), ['admin', 'superadmin'], true)) {
                return true;
            }
        }

        return false;
    }

    public function start(User $user, ?int $tokenId): array
    {
        abort_unless($this->admin($user), 403);
        abort_if($this->workspace() === '', 409, 'Set the company Higgsfield workspace before connecting.');
        $state = Str::random(64);
        $browser = Str::random(64);
        $verifier = Str::random(64);
        $pending = [
            'state' => hash('sha256', $state), 'browser' => hash('sha256', $browser),
            'verifier' => Crypt::encryptString($verifier), 'actor' => $user->getKey(), 'token' => $tokenId,
        ];
        $this->locked(fn () => Cache::store('database')->put(self::PENDING, $pending, now()->addMinutes(10)));

        $url = self::ISSUER.'/oauth/authorize?'.http_build_query([
            'client_id' => $this->clientId(), 'response_type' => 'code', 'redirect_uri' => $this->callback(),
            'resource' => self::RESOURCE, 'scope' => 'openid email offline_access', 'state' => $state,
            'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], '', '&', PHP_QUERY_RFC3986);

        return [$url, $browser];
    }

    public function complete(string $state, string $browser, ?string $code, ?string $error, ?string $issuer): string
    {
        $cache = Cache::store('database');
        $pending = $this->locked(function () use ($cache, $state, $browser) {
            $pending = $cache->get(self::PENDING);
            if (! isset($pending['verifier']) || ! hash_equals($pending['state'], hash('sha256', $state))
                || ! hash_equals($pending['browser'], hash('sha256', $browser))) {
                return null;
            }
            $cache->put(self::PENDING, ['state' => $pending['state']], now()->addMinutes(10));

            return $pending;
        });
        if (! $pending || ! $this->stillAuthorized($pending) || ($issuer !== null && $issuer !== self::ISSUER)) {
            return 'reconnect_required';
        }
        if ($error === 'access_denied') {
            return 'cancelled';
        }
        if ($error !== null || ! $code) {
            return 'reconnect_required';
        }
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->callback(),
            'code_verifier' => Crypt::decryptString($pending['verifier']),
        ]);
        if (empty($tokens['access_token']) || empty($tokens['refresh_token']) || $this->workspace() === '') {
            return 'reconnect_required';
        }
        $workspace = $this->workspace();
        $verified = app(HiggsfieldVideo::class)->verifyConnection($workspace, $tokens['access_token']);
        if (($verified['workspace_id'] ?? null) !== $workspace || ($verified['plan'] ?? null) !== 'ultra') {
            return 'reconnect_required';
        }

        return $this->locked(function () use ($cache, $pending, $tokens, $workspace) {
            // A later connect, disconnect or revoked admin session supersedes an in-flight exchange.
            if ($cache->get(self::PENDING) !== ['state' => $pending['state']] || ! $this->stillAuthorized($pending)) {
                return 'reconnect_required';
            }
            $this->storeTokens($tokens, null, $workspace);
            $cache->forget(self::PENDING);

            return 'connected';
        });
    }

    private function stillAuthorized(array $pending): bool
    {
        $actor = User::find($pending['actor']);

        return $this->admin($actor) && (! $pending['token'] || $actor->tokens()->whereKey($pending['token'])
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists());
    }

    public function accessToken(?string $rejectedToken = null): string
    {
        $row = $this->verifiedCredentials()->first();
        if ($valid = $this->validAccess($row, $rejectedToken)) {
            return $valid;
        }

        return $this->locked(function () use ($rejectedToken) {
            $row = $this->verifiedCredentials()->first();
            if ($valid = $this->validAccess($row, $rejectedToken)) {
                return $valid;
            }
            if (! $row?->refresh_token) {
                throw new RuntimeException('Connect the Higgsfield workspace in Settings.');
            }
            $refresh = Crypt::decryptString($row->refresh_token);
            $tokens = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
            $this->storeTokens($tokens, $refresh, $this->workspace());

            return $tokens['access_token'];
        });
    }

    private function validAccess(?OauthToken $row, ?string $rejected): ?string
    {
        if (! $row?->refresh_token || ! $row->access_token || ! $row->expires_at?->gt(now()->addSeconds(60))) {
            return null;
        }
        $token = Crypt::decryptString($row->access_token);

        return $token === $rejected ? null : $token;
    }

    private function tokenRequest(array $grant): array
    {
        $response = Http::asForm()->acceptJson()->timeout(8)->withoutRedirecting()->post(self::ISSUER.'/oauth/token', [
            ...$grant, 'client_id' => $this->clientId(), 'resource' => self::RESOURCE,
        ]);
        if (! $response->successful()) {
            if ($grant['grant_type'] === 'refresh_token' && $response->json('error') === 'invalid_grant') {
                LockedWrite::run(fn () => $this->credentials()->delete());
            }
            throw new RuntimeException('Higgsfield workspace authorization could not be renewed.');
        }

        return (array) $response->json();
    }

    private function storeTokens(array $tokens, ?string $priorRefresh, string $workspace): void
    {
        $access = $tokens['access_token'] ?? null;
        $refresh = $tokens['refresh_token'] ?? $priorRefresh;
        $ttl = (int) ($tokens['expires_in'] ?? 0);
        if (! is_string($access) || $access === '' || ! is_string($refresh) || $refresh === '' || $ttl <= 0
            || strcasecmp((string) ($tokens['token_type'] ?? ''), 'bearer') !== 0) {
            throw new RuntimeException('Higgsfield did not grant offline workspace access.');
        }
        LockedWrite::run(fn () => OauthToken::updateOrCreate([
            'provider' => self::PROVIDER, 'account_type' => 'shared', 'user_id' => null,
        ], [
            'access_token' => Crypt::encryptString($access), 'refresh_token' => Crypt::encryptString($refresh),
            'expires_at' => now()->addSeconds($ttl), 'metadata' => ['workspace_id' => $workspace, 'plan' => 'ultra'],
        ]));
    }

    public function disconnect(): void
    {
        $this->locked(function () {
            Cache::store('database')->forget(self::PENDING);
            $row = $this->credentials()->first();
            if (! $row) {
                return;
            }
            LockedWrite::run(fn () => $this->credentials()->delete());
            // Revoke at the issuer too when it is reachable. Local processing stops immediately.
            if ($row->refresh_token) {
                try {
                    Http::asForm()->timeout(8)->withoutRedirecting()->post(self::ISSUER.'/oauth/token/revoke', [
                        'token' => Crypt::decryptString($row->refresh_token), 'token_type_hint' => 'refresh_token',
                        'client_id' => $this->clientId(),
                    ]);
                } catch (\Illuminate\Http\Client\ConnectionException) {
                    // An unavailable issuer must not restore the disconnected account.
                }
            }
        });
    }
}
