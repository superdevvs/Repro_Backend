<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SocialProviders\Ayrshare;
use App\Services\SocialProviders\Publisher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SocialProviderTest extends TestCase
{
    private User $user;

    private const API = '/api/social-studio/accounts';

    private const HOST = 'https://api.ayrshare.com/api/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'services.ayrshare.api_key' => 'TEST_ONLY',
            'social_studio.dispatch_enabled' => true, 'social_studio.direct_channels' => array_keys(Ayrshare::FORMATS)]);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('role');
            $t->softDeletes();
        });
        DB::table('users')->insert([['id' => 7, 'role' => 'client'], ['id' => 8, 'role' => 'client']]);
        (require database_path('migrations/2026_12_18_160100_create_social_provider_accounts.php'))->up();
        $this->user = User::withoutGlobalScopes()->findOrFail(7);
        Sanctum::actingAs($this->user);
        Http::preventStrayRequests();
    }

    private function fakeNetwork(string $channel = 'instagram', string $mode = 'success'): void
    {
        $platform = Ayrshare::platform($channel);
        $profile = ['activeSocialAccounts' => [$platform], 'displayNames' => [['platform' => $platform, 'id' => 'p1', 'channelId' => 'ch1', 'placeId' => 'place1', 'username' => 'owner']]];
        $post = ['platform' => $mode === 'mismatch' ? 'unrelated' : $platform, 'status' => 'success', 'id' => 'real-id', 'postUrl' => 'https://example.org/p'];
        $receipt = ['status' => 'success', 'postIds' => [$post], 'id' => 'request-id'];
        Http::fake([
            self::HOST.'profiles' => Http::response(['status' => 'success', 'profileKey' => 'fake_secret']),
            self::HOST.'profiles/link-sessions' => Http::response(['url' => 'https://profile.ayrshare.com?session=fake']),
            self::HOST.'profiles/social' => Http::response(['status' => 'success']),
            self::HOST.'user' => Http::sequence()->push($profile)->whenEmpty(Http::response($mode === 'changed' ? ['activeSocialAccounts' => [], 'displayNames' => []] : $profile)),
            self::HOST.'media/upload' => Http::response(['url' => 'https://images.ayrshare.com/media']),
            self::HOST.'post' => Http::response($mode === 'processing' ? ['status' => 'pending', 'id' => 'request-id'] : $receipt),
            self::HOST.'history/request-id' => Http::response($receipt),
        ]);
    }

    private function connect(string $channel): string
    {
        $this->postJson(self::API.'/link', ['channel' => $channel])->assertOk()->assertJsonPath('data.url', 'https://profile.ayrshare.com?session=fake');
        $data = $this->postJson(self::API.'/refresh')->assertOk()->assertDontSee('fake_secret')->assertJsonPath('data.accounts.0.channel', $channel);

        return $data->json('data.accounts.0.id');
    }

    public function test_scoped_link_revoke_and_no_impersonation(): void
    {
        $this->fakeNetwork();
        $id = $this->connect('instagram');
        $this->assertNotSame('fake_secret', DB::table('social_provider_profiles')->value('encrypted_key'));
        Http::assertSent(fn (Request $r) => $r->url() === self::HOST.'profiles/link-sessions' && $r->hasHeader('Profile-Key', 'fake_secret') && $r['allowedSocial'] === ['instagram']);
        $this->getJson(self::API, ['X-Impersonate-User-Id' => '8'])->assertForbidden();
        $this->assertFalse(app(Publisher::class)->canPublish(8, $id, 'instagram', 'image'));
        $this->postJson(self::API.'/'.$id.'/disconnect')->assertOk()->assertJsonCount(0, 'data.accounts');
        $this->assertFalse(app(Publisher::class)->canPublish(7, $id, 'instagram', 'reel'));
    }

    public function test_disabled_and_unsupported_channels_cannot_send(): void
    {
        config(['services.ayrshare.api_key' => null]);
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.configured', false);
        $this->postJson(self::API.'/link', ['channel' => 'instagram'])->assertUnprocessable();
        foreach (['whatsapp', 'nextdoor', 'mastodon'] as $channel) {
            $this->assertFalse(app(Publisher::class)->canPublish(7, 'test', $channel, 'reel'));
        }
        Http::assertNothingSent();
    }

    public static function networks(): iterable
    {
        foreach (Ayrshare::FORMATS as $channel => $formats) {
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
        $files = [['mime' => $format === 'reel' ? 'video/mp4' : 'image/jpeg', 'path' => __FILE__]];
        if ($format === 'carousel') {
            $files[] = $files[0];
        }
        $result = app(Publisher::class)->publish(7, $id, $channel, $format, 'caption', 'description', $files,
            ['title' => 'Title', 'privacy' => 'private', 'audience' => 'adults', 'boardId' => '1234', 'subreddit' => 'test']);
        $this->assertSame($channel === 'tiktok' ? 'manual_ready' : 'published', $result['status']);
        $this->assertSame('real-id', $result['receiptId']);
        Http::assertSent(function (Request $r) use ($channel, $format, $files) {
            if ($r->url() !== self::HOST.'post') {
                return false;
            }
            $this->assertTrue($r->hasHeader('Profile-Key', 'fake_secret'));
            $this->assertSame([Ayrshare::platform($channel)], $r['platforms']);
            $this->assertCount(count($files), $r['mediaUrls']);
            if ($channel === 'tiktok') {
                $this->assertTrue($r['tikTokOptions']['draft']);
            }
            if ($channel === 'youtube') {
                $this->assertSame('private', $r['youTubeOptions']['visibility']);
            }
            if ($format === 'reel' && in_array($channel, ['instagram', 'facebook'])) {
                $this->assertTrue($r[$channel === 'instagram' ? 'instagramOptions' : 'faceBookOptions']['reels']);
            }

            return true;
        });
    }

    public static function edgeCases(): array
    {
        return [['changed', 'failed'], ['mismatch', 'unknown'], ['processing', 'processing']];
    }

    #[DataProvider('edgeCases')]
    public function test_no_false_success_or_reposting(string $mode, string $expected): void
    {
        $this->fakeNetwork('instagram', $mode);
        $id = $this->connect('instagram');
        $publisher = app(Publisher::class);
        $result = $publisher->publish(7, $id, 'instagram', 'reel', 'text', '', [['mime' => 'video/mp4', 'path' => __FILE__]]);
        $this->assertSame($expected, $result['status']);
        if ($mode === 'processing') {
            $this->assertSame('published', $publisher->poll(7, ['channel' => 'instagram', 'receiptId' => $result['receiptId']])['status']);
        }
        $requests = Http::recorded(fn (Request $r) => $r->url() === self::HOST.'post');
        $this->assertCount($mode === 'changed' ? 0 : 1,$requests);
    }
}
