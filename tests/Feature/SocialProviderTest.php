<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SocialProviders\PostForMe;
use App\Services\SocialProviders\Publisher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class SocialProviderTest extends TestCase
{
    private const API = '/api/social-studio/accounts';

    private const HOST = 'https://api.postforme.dev/v1/';

    private const LINK = 'https://connect.postforme.dev/test';

    private const UPLOAD = 'https://upload.example.org/file?signature=temporary';

    private const MEDIA = 'https://media.example.org/file';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'services.post_for_me.api_key' => 'TEST_ONLY',
            'services.post_for_me.upload_hosts' => ['upload.example.org'],
            'services.post_for_me.media_hosts' => ['media.example.org'],
            'social_studio.dispatch_enabled' => true,
            'social_studio.direct_channels' => array_keys(PostForMe::FORMATS),
        ]);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('role');
            $t->softDeletes();
        });
        DB::table('users')->insert([['id' => 7, 'role' => 'client'], ['id' => 8, 'role' => 'client']]);
        (require database_path('migrations/2026_12_18_160000_create_social_studio.php'))->up();
        (require database_path('migrations/2026_12_18_160100_create_social_provider_accounts.php'))->up();
        (require database_path('migrations/2026_12_19_100000_allow_multiple_social_account_connections.php'))->up();
        Sanctum::actingAs(User::withoutGlobalScopes()->findOrFail(7));
        Http::preventStrayRequests();
    }

    private function externalId(): string
    {
        return 'repro_'.DB::table('social_provider_profiles')->where('user_id', 7)->value('reference');
    }

    private function account(string $channel = 'instagram'): array
    {
        return [
            'id' => 'spc_demo', 'platform' => $channel, 'username' => 'owner', 'user_id' => 'owner',
            'external_id' => $this->externalId(), 'status' => 'connected',
            'access_token' => 'secret-access', 'refresh_token' => 'secret-refresh',
        ];
    }

    private function page(array $rows, int $limit = 50, int $offset = 0, ?int $total = null, ?string $next = null): array
    {
        return ['data' => $rows, 'meta' => [
            'limit' => $limit, 'offset' => $offset, 'total' => $total ?? count($rows), 'next' => $next,
        ]];
    }

    private function postResult(): array
    {
        return [
            'id' => 'res_demo', 'post_id' => 'job', 'social_account_id' => 'spc_demo',
            'success' => true, 'error' => null, 'details' => [], 'media' => [],
            'platform_data' => ['id' => 'real-id', 'url' => 'https://example.org/p'],
        ];
    }

    private function fakeNetwork(string $channel = 'instagram', array $overrides = []): void
    {
        Http::fake($overrides + [
            self::HOST.'social-accounts/auth-url' => Http::response(['platform' => $channel, 'url' => self::LINK]),
            self::HOST.'social-accounts?*' => fn () => Http::response($this->page([$this->account($channel)])),
            self::HOST.'social-accounts/spc_demo' => fn () => Http::response($this->account($channel)),
            self::HOST.'social-accounts/spc_demo/disconnect' => fn () => Http::response(['status' => 'disconnected'] + $this->account($channel)),
            self::HOST.'media/create-upload-url' => Http::response(['upload_url' => self::UPLOAD, 'media_url' => self::MEDIA]),
            self::UPLOAD => Http::response('', 200),
            self::HOST.'social-posts' => fn (Request $r) => Http::response([
                'id' => 'job', 'status' => 'processed', 'external_id' => $r['external_id'],
                'social_accounts' => [$this->account($channel)],
            ]),
            self::HOST.'social-post-results?*' => Http::response($this->page([$this->postResult()], 2)),
        ]);
    }

    private function connect(string $channel = 'instagram'): string
    {
        $this->postJson(self::API.'/link', ['channel' => $channel])->assertOk()->assertJsonPath('data.url', self::LINK);
        $data = $this->postJson(self::API.'/refresh')->assertOk()
            ->assertDontSee('secret-access')->assertDontSee('secret-refresh')->assertDontSee('TEST_ONLY')
            ->assertDontSee('spc_demo')->assertJsonPath('data.accounts.0.channel', $channel);

        return $data->json('data.accounts.0.id');
    }

    private function sendReel(string $id): array
    {
        return app(Publisher::class)->publish(7, $id, 'instagram', 'reel', 'caption', '', [
            ['mime' => 'video/mp4', 'path' => __FILE__],
        ]);
    }

    private function poll(string $id, string $channel = 'instagram'): array
    {
        return app(Publisher::class)->poll(7, [
            'channel' => $channel, 'connectionId' => $id, 'providerRequestId' => 'job', 'receiptId' => 'job',
        ]);
    }

    public function test_scoped_link_revoke_and_no_impersonation(): void
    {
        $this->fakeNetwork();
        $id = $this->connect();
        $external = $this->externalId();
        $this->assertNotSame('repro_', $external);
        $this->assertNull(DB::table('social_provider_profiles')->value('encrypted_key'));
        Http::assertSent(fn (Request $r) => $r->url() === self::HOST.'social-accounts/auth-url'
            && $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer TEST_ONLY')
            && $r['platform'] === 'instagram' && $r['external_id'] === $external);
        Http::assertSent(function (Request $r) use ($external) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $params);

            return str_starts_with($r->url(), self::HOST.'social-accounts?') && $r->method() === 'GET'
                && $params['external_id'] === $external && $params['status'] === 'connected';
        });
        $this->getJson(self::API, ['X-Impersonate-User-Id' => '8'])->assertForbidden();
        $this->assertFalse(app(Publisher::class)->canPublish(8, $id, 'instagram', 'image'));
        $this->postJson(self::API.'/'.$id.'/disconnect')->assertOk()->assertJsonCount(0, 'data.accounts');
        Http::assertSent(fn (Request $r) => $r->url() === self::HOST.'social-accounts/spc_demo/disconnect' && $r->method() === 'POST');
        $this->assertFalse(app(Publisher::class)->canPublish(7, $id, 'instagram', 'reel'));
    }

    public function test_disabled_and_unsupported_channels_cannot_send(): void
    {
        foreach (['bluesky', 'google_business', 'snapchat', 'reddit', 'telegram', 'whatsapp', 'nextdoor', 'mastodon'] as $channel) {
            $this->assertNotContains($channel, app(PostForMe::class)->channels());
            $this->assertFalse(app(Publisher::class)->canPublish(7, 'test', $channel, 'reel'));
        }
        $this->postJson(self::API.'/link', ['channel' => 'bluesky'])->assertUnprocessable();
        config(['services.post_for_me.api_key' => null]);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.configured', false);
        $this->postJson(self::API.'/link', ['channel' => 'instagram'])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_refresh_paginates_and_disconnect_only_removes_the_selected_account(): void
    {
        $this->fakeNetwork(overrides: [
            self::HOST.'social-accounts?*' => function (Request $r) {
                parse_str(parse_url($r->url(), PHP_URL_QUERY), $query);
                if (($query['offset'] ?? '0') === '0') {
                    return Http::response($this->page([$this->account()], 1, 0, 2, self::HOST.'social-accounts?offset=1'));
                }

                $other = ['id' => 'spc_second', 'username' => 'other', 'user_id' => 'other'] + $this->account();

                return Http::response($this->page([$other], 1, 1, 2));
            },
        ]);
        $this->connect();
        $accounts = DB::table('social_provider_accounts')->pluck('id', 'post_for_me_id');
        $this->assertCount(2, $accounts);
        $this->assertNotSame($accounts['spc_demo'], $accounts['spc_second']);
        $this->postJson(self::API.'/refresh')->assertOk()->assertJsonCount(2, 'data.accounts');
        $this->postJson(self::API.'/'.$accounts['spc_demo'].'/disconnect')->assertOk()
            ->assertJsonCount(1, 'data.accounts')->assertJsonPath('data.accounts.0.id', $accounts['spc_second']);
        $this->assertTrue(app(Publisher::class)->canPublish(7, $accounts['spc_second'], 'instagram', 'reel'));
    }

    public function test_identically_named_pages_can_be_distinguished_without_exposing_provider_ids(): void
    {
        $this->fakeNetwork('linkedin', [
            self::HOST.'social-accounts?*' => function () {
                $first = ['username' => null, 'metadata' => ['display_name' => 'Company Page']] + $this->account('linkedin');
                $second = ['id' => 'spc_another', 'user_id' => 'other_native'] + $first;

                return Http::response($this->page([$first, $second]));
            },
        ]);
        $this->connect('linkedin');
        $profiles = $this->getJson(self::API)->assertOk()->assertDontSee('spc_another')->assertDontSee('other_native')
            ->assertJsonCount(2, 'data.accounts')->json('data.accounts');
        $this->assertStringStartsWith('Company Page', $profiles[0]['label']);
        $this->assertNotSame($profiles[0]['label'], $profiles[1]['label']);
    }

    public function test_stale_account_identity_cannot_receive_an_old_approval(): void
    {
        $changed = false;
        $account = function () use (&$changed) {
            return ['user_id' => $changed ? 'reassigned' : 'owner'] + $this->account();
        };
        $this->fakeNetwork(overrides: [
            self::HOST.'social-accounts?*' => fn () => Http::response($this->page([$account()])),
            self::HOST.'social-accounts/spc_demo' => fn () => Http::response($account()),
        ]);
        $id = $this->connect();
        $changed = true;
        $this->assertSame('failed', $this->sendReel($id)['status']);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::HOST.'media/create-upload-url' || $r->url() === self::HOST.'social-posts');
        $this->postJson(self::API.'/refresh')->assertOk()->assertJsonCount(1, 'data.accounts');
        $this->assertFalse(app(Publisher::class)->canPublish(7, $id, 'instagram', 'reel'));
    }

    public function test_wrong_tenant_cannot_submit_or_disconnect(): void
    {
        $this->fakeNetwork(overrides: [
            self::HOST.'social-accounts/spc_demo' => fn () => Http::response(['external_id' => 'repro_someone_else'] + $this->account()),
        ]);
        $id = $this->connect();
        $this->assertSame('failed', $this->sendReel($id)['status']);
        $this->postJson(self::API.'/'.$id.'/disconnect')->assertStatus(503)->assertDontSee('secret-access');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/disconnect') || $r->url() === self::HOST.'social-posts');
    }

    public function test_partial_or_foreign_account_list_does_not_erase_connections(): void
    {
        $page = 0;
        $this->fakeNetwork(overrides: [
            self::HOST.'social-accounts?*' => function () use (&$page) {
                $page++;

                return Http::response(match ($page) {
                    1 => $this->page([$this->account()]),
                    2 => $this->page([['id' => 'spc_untrusted', 'external_id' => 'other'] + $this->account()]),
                    default => $this->page([], 50, 0, 2),
                });
            },
        ]);
        $id = $this->connect();
        foreach (['foreign', 'incomplete'] as $reason) {
            $this->postJson(self::API.'/refresh')->assertStatus(503)->assertDontSee('secret-access');
            $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data.accounts')->assertJsonPath('data.accounts.0.id', $id);
        }
    }

    public function test_disconnect_timeout_blocks_submission_but_can_be_reconciled(): void
    {
        $this->fakeNetwork(overrides: [
            self::HOST.'social-accounts/spc_demo/disconnect' => Http::sequence()
                ->push(['message' => 'sensitive failure'], 503)
                ->push(['status' => 'disconnected']),
            self::HOST.'social-accounts/spc_demo' => function () {
                $alreadyDisconnected = count(Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/disconnect'))) > 0;

                return Http::response(['status' => $alreadyDisconnected ? 'disconnected' : 'connected'] + $this->account());
            },
        ]);
        $id = $this->connect();
        $this->postJson(self::API.'/'.$id.'/disconnect')->assertStatus(503)->assertDontSee('sensitive failure');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.accounts.0.disconnectPending', true);
        $this->assertSame('failed', $this->sendReel($id)['status']);
        $this->postJson(self::API.'/'.$id.'/disconnect')->assertOk()->assertJsonCount(0, 'data.accounts');
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/disconnect')));
    }

    public function test_disconnect_during_upload_stops_before_submission(): void
    {
        $this->fakeNetwork(overrides: [
            self::UPLOAD => function () {
                $id = DB::table('social_provider_accounts')->where('user_id', 7)->value('id');
                app(PostForMe::class)->disconnect(7, $id);

                return Http::response('', 200);
            },
        ]);
        $id = $this->connect();
        $this->assertSame('failed', $this->sendReel($id)['status']);
        $this->assertDatabaseMissing('social_provider_accounts', ['id' => $id]);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::HOST.'social-posts');
    }

    public function test_linking_requires_no_dispatch_permission_or_media_hosts_but_sending_does(): void
    {
        $this->fakeNetwork();
        config(['social_studio.dispatch_enabled' => false]);
        $id = $this->connect();
        $this->assertSame('failed', $this->sendReel($id)['status']);
        config(['social_studio.dispatch_enabled' => true, 'services.post_for_me.upload_hosts' => []]);
        $this->assertSame('failed', $this->sendReel($id)['status']);
        $this->getJson('/api/social-studio/channels')->assertOk()
            ->assertJsonCount(16, 'data')->assertJsonPath('data.0.manual', true)->assertJsonPath('data.0.direct', false);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::HOST.'media/create-upload-url');
    }

    public function test_multiple_account_migration_preserves_unbound_records_and_protects_active_connections(): void
    {
        $migration = require database_path('migrations/2026_12_19_100000_allow_multiple_social_account_connections.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('social_provider_accounts', 'post_for_me_id'));
        $legacy = ['id' => (string) Str::uuid(), 'user_id' => 7, 'channel' => 'instagram',
            'label' => 'Prior account', 'identity_hash' => hash('sha256', 'prior')];
        DB::table('social_provider_accounts')->insert($legacy);
        $migration->up();
        $this->fakeNetwork();
        $this->getJson(self::API)->assertOk()->assertJsonCount(0, 'data.accounts');
        $this->assertFalse(app(Publisher::class)->canPublish(7, $legacy['id'], 'instagram', 'image'));
        $id = $this->connect();
        $this->assertNotSame($legacy['id'], $id);
        $this->assertDatabaseCount('social_provider_accounts', 2);
        try {
            $migration->down();
            $this->fail('Rollback must refuse to lose active accounts.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('disconnect active', $e->getMessage());
        }
        $this->postJson(self::API.'/'.$id.'/disconnect')->assertOk();
        $migration->down();
        $this->assertDatabaseHas('social_provider_accounts', $legacy);
        $this->assertFalse(Schema::hasColumn('social_provider_accounts', 'post_for_me_id'));
    }

    public static function networks(): iterable
    {
        foreach (PostForMe::FORMATS as $channel => $formats) {
            foreach ($formats as $format) {
                yield $channel.'-'.$format => [$channel, $format];
            }
        }
    }

    #[DataProvider('networks')]
    public function test_provider_requests_and_receipts(string $channel, string $format): void
    {
        $this->fakeNetwork($channel);
        $id = $this->connect($channel);
        $mime = $format === 'reel' ? 'video/mp4' : 'image/jpeg';
        $files = array_fill(0, $format === 'carousel' ? 2 : 1, ['mime' => $mime, 'path' => __FILE__]);
        $result = app(Publisher::class)->publish(7, $id, $channel, $format, 'caption', 'description', $files,
            ['title' => 'Title', 'privacy' => 'private', 'audience' => 'adults', 'boardId' => '1234']);

        // Even "processed" means only that the provider has finished attempting delivery.
        $this->assertSame('processing', $result['status']);
        $this->assertSame('job', $result['providerRequestId']);
        $this->assertSame('job', $result['receiptId']);
        $this->assertStringNotContainsString('secret-access', json_encode($result));
        $uploads = Http::recorded(fn (Request $r) => $r->url() === self::UPLOAD);
        $this->assertCount(count($files), $uploads);
        foreach ($uploads as [$upload]) {
            $this->assertSame('PUT', $upload->method());
            $this->assertTrue($upload->hasHeader('Content-Type', $mime));
            $this->assertFalse($upload->hasHeader('Authorization'));
        }
        Http::assertSent(function (Request $r) use ($channel, $format, $files) {
            if ($r->url() !== self::HOST.'social-posts') {
                return false;
            }
            $this->assertSame('POST', $r->method());
            $this->assertTrue($r->hasHeader('Authorization', 'Bearer TEST_ONLY'));
            $this->assertSame(['spc_demo'], $r['social_accounts']);
            $this->assertSame('caption', $r['caption']);
            $this->assertSame(array_fill(0, count($files), self::MEDIA), array_column($r['media'], 'url'));
            $this->assertStringNotContainsString('signature=temporary', $r->body());
            $this->assertSame($format === 'reel' ? null : 'description', $r['media'][0]['alt_text'] ?? null);
            $options = $r->data()['platform_configurations'][$channel] ?? [];
            if ($channel === 'tiktok') {
                $this->assertTrue($options['is_draft']);
                $this->assertFalse($r->data()['isDraft'] ?? false);
            }
            if ($channel === 'youtube') {
                $this->assertSame('private', $options['privacy_status']);
                $this->assertSame('Title', $options['title']);
                $this->assertFalse($options['made_for_kids']);
            }
            if ($channel === 'pinterest') {
                $this->assertSame(['1234'], $options['board_ids']);
            }
            if (in_array($format, ['reel', 'story'], true) && in_array($channel, ['instagram', 'facebook'], true)) {
                $this->assertSame($format === 'reel' ? 'reels' : 'stories', $options['placement']);
            }

            return true;
        });
        if ($channel === 'linkedin') {
            Http::assertSent(fn (Request $r) => $r->url() === self::HOST.'social-accounts/auth-url'
                && $r['platform_data']['linkedin']['connection_type'] === 'organization');
        }
        config(['social_studio.dispatch_enabled' => false]);
        $result = $this->poll($id, $channel);
        $this->assertSame($channel === 'tiktok' ? 'manual_ready' : 'published', $result['status']);
        $this->assertSame($channel === 'tiktok' ? 'res_demo' : 'real-id', $result['receiptId']);
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return str_starts_with($r->url(), self::HOST.'social-post-results?') && $r->method() === 'GET'
                && $query['post_id'] === 'job' && $query['social_account_id'] === 'spc_demo' && $query['limit'] === '2';
        });
    }

    public function test_untrusted_link_is_not_returned_to_the_client(): void
    {
        $this->fakeNetwork(overrides: [
            self::HOST.'social-accounts/auth-url' => Http::response([
                'platform' => 'instagram', 'url' => 'https://connect.postforme.dev.untrusted.example.org/oauth?key=private',
            ]),
        ]);
        $this->postJson(self::API.'/link', ['channel' => 'instagram'])->assertStatus(503)->assertDontSee('key=private');
    }

    public static function invalidUploads(): iterable
    {
        yield 'untrusted host' => ['https://upload.example.org.untrusted.example.org/file', self::MEDIA];
        yield 'non TLS' => ['http://upload.example.org/file', self::MEDIA];
        yield 'credentials' => ['https://user@upload.example.org/file', self::MEDIA];
        yield 'alternate port' => ['https://upload.example.org:8443/file', self::MEDIA];
        yield 'media host' => [self::UPLOAD, 'https://untrusted.example.org/file'];
    }

    #[DataProvider('invalidUploads')]
    public function test_rejects_unsafe_upload_responses(string $upload, string $media): void
    {
        $this->fakeNetwork(overrides: [
            self::HOST.'media/create-upload-url' => Http::response(['upload_url' => $upload, 'media_url' => $media]),
            $upload => Http::response('', 200),
        ]);
        $this->assertSame('failed', $this->sendReel($this->connect())['status']);
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' || $r->url() === self::HOST.'social-posts');
    }

    public function test_ambiguous_submission_is_never_retried(): void
    {
        $this->fakeNetwork(overrides: [
            self::HOST.'social-posts' => Http::response(['error' => 'secret-access'], 503),
        ]);
        $result = $this->sendReel($this->connect());
        $this->assertSame('unknown', $result['status']);
        $this->assertStringNotContainsString('secret-access', json_encode($result));
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::HOST.'social-posts'));
    }

    public function test_wrong_account_in_submission_cannot_produce_a_receipt(): void
    {
        $this->fakeNetwork(overrides: [
            self::HOST.'social-posts' => fn (Request $r) => Http::response([
                'id' => 'job', 'status' => 'processed', 'external_id' => $r['external_id'],
                'social_accounts' => [['id' => 'spc_other'] + $this->account()],
            ]),
        ]);
        $this->assertSame('unknown', $this->sendReel($this->connect())['status']);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::HOST.'social-posts'));
    }

    public function test_poll_only_marks_an_unambiguous_matching_result_as_published(): void
    {
        $result = $this->postResult();
        $this->fakeNetwork(overrides: [
            self::HOST.'social-post-results?*' => Http::sequence()
                ->push($this->page([], 2))
                ->push($this->page([['post_id' => 'unrelated'] + $result], 2))
                ->push($this->page([['social_account_id' => 'spc_other'] + $result], 2))
                ->push($this->page([$result, ['id' => 'duplicate'] + $result], 2))
                ->push($this->page([['success' => false, 'error' => ['message' => 'secret-access']] + $result], 2))
                ->push($this->page([$result], 2)),
        ]);
        $id = $this->connect();
        $this->assertSame('processing', $this->sendReel($id)['status']);
        $this->assertSame('processing', $this->poll($id)['status']);
        foreach (['wrong post', 'wrong account', 'conflicting results', 'failed post'] as $scenario) {
            $response = $this->poll($id);
            $this->assertContains($response['status'], ['unknown', 'failed'], $scenario);
            $this->assertStringNotContainsString('secret-access', json_encode($response));
        }
        $this->assertSame('published', $this->poll($id)['status']);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::HOST.'social-posts'));
    }
}
