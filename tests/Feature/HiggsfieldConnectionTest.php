<?php

namespace Tests\Feature;

use App\Models\OauthToken;
use App\Models\User;
use App\Services\MediaEnhance\HiggsfieldConnection;
use App\Services\MediaEnhance\HiggsfieldVideo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HiggsfieldConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/integrations/higgsfield';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.topaz.higgsfield_workspace' => 'example-company-workspace']);
    }

    public function test_public_metadata_and_admin_only_connection(): void
    {
        $this->getJson(self::ROOT.'/oauth/client-metadata.json')->assertOk()
            ->assertJsonPath('client_id', config('app.url').self::ROOT.'/oauth/client-metadata.json')
            ->assertJsonPath('redirect_uris.0', config('app.url').self::ROOT.'/oauth/callback')
            ->assertJsonPath('token_endpoint_auth_method', 'none');
        $this->postJson(self::ROOT.'/connect')->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create(['role' => 'client', 'secondary_roles' => []]));
        $this->postJson(self::ROOT.'/connect')->assertForbidden();
        $this->deleteJson(self::ROOT.'/connection')->assertForbidden();
        $this->getJson(self::ROOT.'/status')->assertForbidden();
    }

    public function test_browser_bound_single_use_pkce_exchange_rotation_and_disconnect(): void
    {
        $tokenEndpoint = HiggsfieldConnection::ISSUER.'/oauth/token';
        $this->mock(HiggsfieldVideo::class)->shouldReceive('verifyConnection')
            ->with('example-company-workspace', 'first-token')->once()
            ->andReturn(['plan' => 'ultra', 'workspace_id' => 'example-company-workspace']);
        Http::fake([
            $tokenEndpoint => Http::sequence()
                ->push(['token_type' => 'Bearer', 'access_token' => 'first-token', 'refresh_token' => 'first-refresh', 'expires_in' => 3600])
                ->push(['token_type' => 'Bearer', 'access_token' => 'second-token', 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600]),
            $tokenEndpoint.'/revoke' => Http::response(null, 200),
        ]);
        [$start] = $this->start();
        parse_str(parse_url($start->json('url'), PHP_URL_QUERY), $params);
        $this->assertSame('S256', $params['code_challenge_method']);
        $this->assertSame(HiggsfieldConnection::RESOURCE, $params['resource']);
        $this->assertSame('openid email offline_access', $params['scope']);
        $cookie = $start->headers->getCookies()[0];
        $this->assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
        $callback = self::ROOT.'/oauth/callback?'.http_build_query(['state' => $params['state'], 'code' => 'an-opaque-code', 'iss' => HiggsfieldConnection::ISSUER]);
        $this->get($callback)->assertStatus(303)->assertHeader('Location', $this->landing('reconnect_required'));
        Http::assertNothingSent();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $this->get($callback)->assertStatus(303)->assertHeader('Location', $this->landing('connected'));
        $this->get($callback)->assertHeader('Location', $this->landing('reconnect_required'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === $tokenEndpoint
            && $r['code'] === 'an-opaque-code'
            && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
        $row = OauthToken::where('provider', 'higgsfield-mcp')->sole();
        $this->assertNotSame('first-token', $row->access_token);
        $this->assertSame('first-refresh', Crypt::decryptString($row->refresh_token));
        $service = app(HiggsfieldConnection::class);
        $this->assertTrue($service->connected());
        $this->getJson(self::ROOT.'/status')->assertOk()->assertJsonPath('connected', true)
            ->assertJsonMissingPath('access_token')->assertJsonMissingPath('workspace_id');
        $this->assertSame('first-token', $service->accessToken());
        $this->assertSame('second-token', $service->accessToken('first-token'));
        $this->assertSame('second-token', $service->accessToken('first-token'));
        Http::assertSentCount(2);
        $this->assertSame('rotated-refresh', Crypt::decryptString($row->fresh()->refresh_token));
        $this->deleteJson(self::ROOT.'/connection')->assertOk()->assertJsonPath('connected', false);
        $this->assertFalse($service->connected());
        Http::assertSent(fn (Request $r) => $r->url() === $tokenEndpoint.'/revoke' && $r['token'] === 'rotated-refresh');
    }

    public function test_workspace_validation_failure_keeps_video_unconnected(): void
    {
        Http::fake([HiggsfieldConnection::ISSUER.'/oauth/token' => Http::response([
            'access_token' => 'candidate', 'refresh_token' => 'candidate-refresh', 'token_type' => 'bearer', 'expires_in' => 3600,
        ])]);
        $this->mock(HiggsfieldVideo::class)->shouldReceive('verifyConnection')->once()
            ->andReturn(['plan' => 'ultra', 'workspace_id' => 'different-workspace']);
        [$attempt] = $this->start();
        parse_str(parse_url($attempt->json('url'), PHP_URL_QUERY), $params);
        $cookie = $attempt->headers->getCookies()[0];
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->get(self::ROOT.'/oauth/callback?state='.$params['state'].'&code=candidate-code')
            ->assertHeader('Location', $this->landing('reconnect_required'));
        $this->assertFalse(app(HiggsfieldConnection::class)->connected());
        $this->assertDatabaseMissing('oauth_tokens', ['provider' => 'higgsfield-mcp']);
    }

    public function test_callback_detects_revoked_staff_authority_and_invalidates_previous_attempts(): void
    {
        Http::fake();
        [$first, $admin] = $this->start();
        $second = $this->postJson(self::ROOT.'/connect')->assertOk();
        foreach ([$first, $second] as $index => $attempt) {
            parse_str(parse_url($attempt->json('url'), PHP_URL_QUERY), $params);
            $cookie = $attempt->headers->getCookies()[0];
            if ($index === 1) {
                $admin->forceFill(['role' => 'client', 'secondary_roles' => []])->save();
            }
            $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
                ->get(self::ROOT.'/oauth/callback?state='.$params['state'].'&code=code')
                ->assertHeader('Location', $this->landing('reconnect_required'));
        }
        Http::assertNothingSent();
    }

    public function test_refresh_invalid_grant_disconnects_but_a_transient_failure_preserves_the_connection(): void
    {
        $service = app(HiggsfieldConnection::class);
        OauthToken::create(['provider' => 'higgsfield-mcp', 'account_type' => 'shared',
            'access_token' => Crypt::encryptString('expired'), 'refresh_token' => Crypt::encryptString('refresh'),
            'expires_at' => now()->subMinute(), 'metadata' => ['workspace_id' => 'example-company-workspace', 'plan' => 'ultra']]);
        Http::fake([HiggsfieldConnection::ISSUER.'/oauth/token' => Http::sequence()
            ->push([], 503)->push(['error' => 'invalid_grant'], 400)]);
        foreach ([true, false] as $shouldStayConnected) {
            try {
                $service->accessToken();
                $this->fail('Expected a provider renewal error.');
            } catch (\RuntimeException $e) {
                $this->assertSame('Higgsfield workspace authorization could not be renewed.', $e->getMessage());
            }
            $this->assertSame($shouldStayConnected, $service->connected());
        }
    }

    private function start(): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'secondary_roles' => []]);
        Sanctum::actingAs($admin);
        $start = $this->postJson(self::ROOT.'/connect')->assertOk();

        return [$start, $admin];
    }

    private function landing(string $result): string
    {
        return config('app.url').'/settings?tab=integrations&integration=higgsfield&higgsfield='.$result.'#api-integrations';
    }
}
