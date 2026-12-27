<?php

namespace Tests\Feature;

use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\Studio\WorkspaceProviderState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

class StudioVideoNotificationTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027, 1, 2));
        $this->setUpStudioVideos();
    }

    private function start(): array
    {
        $user = $this->actor();
        $workspace = $this->workspace($user);
        $config = $workspace->config;
        $config['timeline']['variants'][0]['name'] = 'Reel takes';
        $workspace->update(['config' => $config]);
        $path = '/api/studio/workspaces/'.$workspace->id;
        $data = $this->postJson($path.'/generate', ['version' => 1, 'requestId' => 'first'])->assertAccepted()
            ->assertJsonPath('data.videoNotificationEnabled', false)->assertJsonPath('data.operationReceipt.attempt', 1)
            ->json('data');

        return [$user, $workspace->refresh(), $path, [
            'enabled' => true, 'operationId' => $data['operationReceipt']['id'], 'version' => $data['version'],
            'template' => 0, 'listing' => 'lane & park', 'film' => str_repeat('a', 64),
        ]];
    }

    private function alerts(string $endpoint = '/api/notifications?limit=20'): array
    {
        return collect($this->getJson($endpoint)->assertOk()->json('data.activity_log'))
            ->filter(fn ($item) => str_starts_with($item['action'] ?? '', 'studio_video_'))->values()->all();
    }

    public function test_alert_is_durable_owner_only_and_resumes_the_exact_attempt_without_double_delivery(): void
    {
        [$owner, $order, $path, $payload] = $this->start();
        (new WorkspaceProviderState($order, $payload['operationId']))->put('video-started', now()->toIso8601String());
        $version = $order->refresh()->version;
        $this->assertGreaterThan($payload['version'], $version);
        $this->putJson($path.'/video-notification', $payload)->assertOk()
            ->assertJsonPath('data.version', $version)->assertJsonPath('data.videoNotificationEnabled', true);
        $this->putJson($path.'/video-notification', $payload)->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.videoNotificationEnabled', true);
        $this->assertSame([], $this->alerts());
        $this->runJob($order->id);
        $this->runJob($order->id);
        $this->assertSame('completed', $order->refresh()->status);
        $this->getJson($path)->assertOk()->assertJsonPath('data.videoNotificationEnabled', true)
            ->assertJsonPath('data.operationReceipt.id', $payload['operationId']);
        $this->putJson($path.'/video-notification', $payload)->assertOk();
        $alerts = $this->alerts();
        $this->assertCount(1, $alerts);
        $alert = $alerts[0];
        $this->assertSame('studio_video_ready', $alert['action']);
        $this->assertFalse($alert['isOwnAction']);
        $this->assertSame('/marketing-studio/reel', parse_url($alert['actionUrl'], PHP_URL_PATH));
        parse_str(parse_url($alert['actionUrl'], PHP_URL_QUERY), $params);
        $this->assertSame(['template' => '0', 'listing' => 'lane & park', 'film' => $payload['film'],
            'take' => $order->id, 'operation' => $payload['operationId'], 'attempt' => '1'], $params);
        $badge = $this->alerts('/api/notifications?view=badge');
        $this->assertSame([$alert['id']], array_column($badge, 'id'));
        $this->assertArrayNotHasKey('actionUrl', $badge[0]);
        $this->assertSame([$alert['id']], array_column($this->alerts('/api/dashboard/overview'), 'id'));
        $this->assertSame([$alert['id']], array_column($this->alerts(), 'id'));

        Sanctum::actingAs(User::factory()->create(['role' => 'superadmin', 'metadata' => ['team_id' => 100]]));
        $this->assertSame([], $this->alerts());
        $this->putJson($path.'/video-notification', $payload)->assertForbidden();
        Sanctum::actingAs($owner);
        $order->update(['access_media' => [['fileId' => 9999999]]]);
        $this->assertSame([], $this->alerts());
        $this->getJson($path)->assertForbidden();
    }

    public function test_failure_alert_and_retry_are_distinct_even_if_provider_operation_is_reused(): void
    {
        [, $order, $path, $payload] = $this->start();
        $this->putJson($path.'/video-notification', $payload)->assertOk();
        (new WorkspaceProviderState($order, $payload['operationId']))->put('video-started', now()->subHours(7)->toIso8601String());
        $this->runJob($order->id);
        $this->assertSame('failed', $order->refresh()->status);
        $failed = $this->alerts();
        $this->assertCount(1, $failed);
        $this->assertSame('studio_video_failed', $failed[0]['action']);
        $attempt = $this->postJson($path.'/generate', ['version' => $order->version, 'requestId' => 'first'])->assertAccepted()
            ->assertJsonPath('data.operationReceipt.id', $payload['operationId'])
            ->assertJsonPath('data.operationReceipt.attempt', 2)
            ->assertJsonPath('data.videoNotificationEnabled', false)->json('data');
        $this->putJson($path.'/video-notification', $payload)->assertConflict();
        $this->assertSame([], $this->alerts());
        $payload['version'] = $attempt['version'];
        $this->runJob($order->id);
        $this->assertSame([], $this->alerts());
        // The last progress update and the click can race.
        $this->putJson($path.'/video-notification', $payload)->assertOk();
        $ready = $this->alerts();
        $this->assertCount(1, $ready);
        $this->assertNotSame($failed[0]['id'], $ready[0]['id']);
        $this->assertStringContainsString('attempt=2', $ready[0]['actionUrl']);
    }

    public function test_opt_out_and_cancellation_never_raise_a_bell_alert(): void
    {
        [, $order, $path, $payload] = $this->start();
        $this->putJson($path.'/video-notification', $payload)->assertOk();
        $this->putJson($path.'/video-notification', ['enabled' => false] + $payload)->assertOk()
            ->assertJsonPath('data.videoNotificationEnabled', false);
        $this->runJob($order->id);
        $this->assertSame([], $this->alerts());

        [, $order, $path, $payload] = $this->start();
        $this->putJson($path.'/video-notification', $payload)->assertOk();
        $this->postJson($path.'/cancel')->assertOk()->assertJsonPath('data.videoNotificationEnabled', false);
        $this->runJob($order->id);
        $this->putJson($path.'/video-notification', $payload)->assertConflict();
        $this->assertSame([], $this->alerts());
    }

    public function test_project_context_is_scoped_and_no_arbitrary_redirect_or_wrong_operation_is_accepted(): void
    {
        [$user, $order, $path, $payload] = $this->start();
        $url = $path.'/video-notification';
        $this->putJson($url, ['operationId' => (string) Str::uuid()] + $payload)->assertConflict();
        $this->putJson($url, ['version' => $order->version + 1] + $payload)->assertConflict();
        $this->putJson($url, ['film' => 'wrong'] + $payload)->assertUnprocessable();
        $this->putJson($url, ['project' => 'https://example.com'] + $payload)->assertUnprocessable();
        $this->putJson($url, ['project' => (string) Str::uuid()] + $payload)->assertUnprocessable();
        $project = (string) Str::uuid();
        DB::table('marketing_projects')->insert(['id' => $project, 'client_id' => $user->id, 'format' => 'reel', 'version' => 1]);
        $this->putJson($url, ['project' => $project, 'actionUrl' => 'https://example.com'] + $payload)->assertOk();
        $this->runJob($order->id);
        $this->assertSame('/marketing-studio/reel/'.$project, parse_url($this->alerts()[0]['actionUrl'], PHP_URL_PATH));
    }

    public function test_an_ordinary_video_project_or_payment_pending_is_not_a_notifiable_reel(): void
    {
        [, $workspace, $path, $payload] = $this->start();
        $workspace->update(['operation' => ['awaitingPayment' => true] + $workspace->operation]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.videoNotificationEnabled', null);
        $this->putJson($path.'/video-notification', $payload)->assertUnprocessable();
        $config = $workspace->config;
        $config['timeline']['variants'][0]['name'] = 'Video 1';
        $workspace->update(['config' => $config, 'operation' => ['awaitingPayment' => false] + $workspace->operation]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.videoNotificationEnabled', null);
        $this->putJson($path.'/video-notification', $payload)->assertUnprocessable();
    }
}
