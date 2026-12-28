<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageTemplate;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\Messaging\ManualNotificationService;
use App\Services\Messaging\MessagingService;
use App\Services\SystemEmails\DeliveryShareLinksBuilder;
use Database\Seeders\MessagingSystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManualDeliveryEmailTest extends TestCase
{
    use RefreshDatabase;

    private function deliveredShoot(): Shoot
    {
        Queue::fake();
        app(MessagingSystemSeeder::class)->run();
        $shoot = Shoot::factory()->create([
            'status' => 'delivered', 'workflow_status' => 'delivered', 'delivery_status' => 'delivered',
            'payment_status' => 'paid', 'total_quote' => 0, 'tour_links' => [],
        ]);
        $shoot->services()->attach($shoot->service_id, ['workflow_status' => 'delivered', 'delivery_status' => 'delivered']);

        return $shoot;
    }

    public function test_completed_import_is_blocked_at_preview_and_send_until_verified(): void
    {
        $shoot = $this->deliveredShoot();
        $file = ShootFile::create([
            'shoot_id' => $shoot->id, 'shoot_service_id' => $shoot->serviceItems()->firstOrFail()->id,
            'filename' => 'legacy.jpg', 'stored_filename' => 'legacy.jpg', 'storage_path' => 'legacy.jpg',
            'path' => 'legacy.jpg', 'mime_type' => 'image/jpeg', 'file_type' => 'image/jpeg', 'file_size' => 2048,
            'media_type' => 'edited', 'workflow_stage' => ShootFile::STAGE_COMPLETED, 'scan_status' => ShootFile::SCAN_STATUS_CLEAN,
            'uploaded_by' => $shoot->client_id,
        ]);
        $this->mock(MessagingService::class)->shouldNotReceive('sendEmail');
        $this->actingAs(User::factory()->create(['role' => 'salesRep']), 'sanctum');
        foreach (['shoot_delivered', 'shoot_summary'] as $type) {
            $payload = ['type' => $type, 'shoot_id' => $shoot->id, 'recipient_type' => 'client', 'channel' => 'email'];
            $preview = $this->postJson('/api/messaging/notifications/manual-preview', $payload)
                ->assertOk()->assertJsonPath('can_send', false);
            $this->assertStringContainsString('No delivery links', $preview->json('block_reason'));
            $this->assertStringNotContainsString('href=""', $preview->json('body_html'));
            $this->postJson('/api/messaging/notifications/manual-send', $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('notification');
        }
        $this->assertNull($shoot->fresh()->shoot_ready_notified_at);
        $this->assertDatabaseCount('messages', 0);

        $file->updateQuietly(['workflow_stage' => ShootFile::STAGE_VERIFIED, 'verified_at' => now()]);
        foreach (['shoot_delivered', 'shoot_summary'] as $type) {
            $preview = app(ManualNotificationService::class)->preview($shoot->fresh(), $type, 'client');
            $this->assertTrue($preview['can_send'], json_encode([$preview['block_reason'], $preview['missing_required']]));
            $this->assertStringContainsString('/tour/mls?', $preview['body_html']);
            $this->assertStringContainsString('/tour/branded?', $preview['body_html']);
            $this->assertMatchesRegularExpression('/MLS Optimized Images: https?:/', $preview['body_text']);
            $this->assertMatchesRegularExpression('/Print Resolution Images: https?:/', $preview['body_text']);
            $this->assertStringNotContainsString('href=""', $preview['body_html']);
        }
    }

    public function test_a_single_released_tour_is_sendable_without_empty_download_or_tour_buttons(): void
    {
        $shoot = $this->deliveredShoot();
        $url = 'https://example.test/tour?mode=mls&version=1';
        $shoot->updateQuietly(['tour_links' => ['mls' => $url]]);
        $sender = User::factory()->create(['role' => 'admin']);
        $sent = [];
        $this->mock(MessagingService::class)->shouldReceive('sendEmail')->twice()
            ->andReturnUsing(function (array $payload) use (&$sent) {
                $sent = $payload;

                return Message::make(['channel' => 'EMAIL', 'status' => 'SENT']);
            });
        $manual = app(ManualNotificationService::class);
        foreach (['shoot_summary', 'shoot_delivered'] as $type) {
            $preview = $manual->preview($shoot, $type, 'client');
            $this->assertTrue($preview['can_send'], json_encode([$preview['block_reason'], $preview['missing_required']]));
            $manual->send($shoot, $type, 'client', 'email', $sender);
            foreach (['body_html', 'body_text'] as $field) {
                $this->assertSame($preview[$field], $sent[$field]);
                $this->assertStringContainsString($url, html_entity_decode($sent[$field]));
                foreach (['href=""', 'Download Links:', 'MLS Optimized Images', 'Print Resolution Images', 'Branded Tour'] as $absent) {
                    $this->assertStringNotContainsString($absent, $sent[$field]);
                }
            }
            $this->assertStringContainsString('small_zip_link', MessageTemplate::findOrFail($sent['template_id'])->body_html);
        }
    }

    public function test_payment_lock_is_explained_without_blocking_the_separate_ready_notice(): void
    {
        $shoot = $this->deliveredShoot();
        $shoot->updateQuietly(['payment_status' => 'unpaid', 'total_quote' => 100, 'tour_links' => ['mls' => 'https://example.test/private']]);
        $manual = app(ManualNotificationService::class);
        $preview = $manual->preview($shoot, 'shoot_delivered', 'client');
        $this->assertFalse($preview['can_send']);
        $this->assertStringContainsString('payment', $preview['block_reason']);
        $this->assertStringNotContainsString('https://example.test/private', $preview['body_html']);
        $this->assertTrue($manual->preview($shoot, 'shoot_ready', 'client')['can_send']);
    }

    public function test_send_checks_the_final_render_when_links_disappear_after_preflight(): void
    {
        $shoot = $this->deliveredShoot();
        $this->mock(MessagingService::class)->shouldNotReceive('sendEmail');
        $this->mock(DeliveryShareLinksBuilder::class)->shouldReceive('forShoot')->twice()
            ->andReturn(['mls_tour_link' => 'https://example.test/released'], []);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('No delivery links');
        app(ManualNotificationService::class)->send($shoot, 'shoot_summary', 'client', 'email', User::factory()->create());
    }
}
