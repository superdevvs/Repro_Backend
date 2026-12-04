<?php

namespace Tests\Feature;

use App\Models\{Payment, PaymentRefund, Service, Shoot, ShootFile, ShootGuestShare, ShootShareLink, User};
use App\Services\Media\MediaStorage;
use App\Services\Payments\ShootPaymentEligibilityService;
use App\Services\Shoots\ShootGuestShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, Storage, URL};
use Illuminate\Support\Str;
use Tests\TestCase;

class ShootDownloadPaymentPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_policy_overrides_existing_unlocks_and_tracks_the_settled_order_balance(): void
    {
        Storage::fake('public');
        $client = User::factory()->create(['role' => 'client']);
        $admin = User::factory()->admin()->create();
        $shoot = Shoot::factory()->create([
            'client_id' => $client->id,
            'total_quote' => 200,
            'payment_status' => 'partial',
            'workflow_status' => 'delivered',
            'status' => 'delivered',
            'bypass_paywall' => true,
        ]);
        $line = $shoot->serviceItems()->create([
            'service_id' => Service::factory()->create()->id,
            'price' => 100,
            'quantity' => 1,
            'workflow_status' => 'delivered',
            'delivery_status' => 'delivered',
            'is_deliverable' => true,
            'force_unlock_delivery' => true,
        ]);
        $file = $this->photo($shoot, $admin, $line->id);
        $firstPayment = Payment::factory()->create(['shoot_id' => $shoot->id, 'amount' => 100]);
        $shootPath = '/api/shoots/'.$shoot->id;
        $filePath = $shootPath.'/media/'.$file->id.'/download';
        $archivePath = $shootPath.'/media/download-zip?type=edited&size=small&shoot_service_id='.$line->id;
        $policyPath = $shootPath.'/download-payment-policy';
        $enabled = ['require_full_payment_before_downloads' => true];

        $this->actingAs($client)->get($filePath)->assertOk();
        $this->patchJson($policyPath, $enabled)->assertForbidden();
        $this->assertFalse($shoot->fresh()->require_full_payment_before_downloads);

        $this->actingAs($admin)->patchJson($policyPath, $enabled)->assertOk()
            ->assertJsonPath('data.require_full_payment_before_downloads', true)
            ->assertJsonPath('data.full_payment_downloads_locked', true);
        $this->actingAs($admin)->get($filePath)->assertOk();
        $this->assertDatabaseHas('user_activity_logs', ['event_type' => 'shoot.download_payment_policy_updated', 'target_id' => $shoot->id]);
        $this->assertTrue(app(ShootPaymentEligibilityService::class)->canPay($shoot->fresh()));
        $this->assertFalse($line->fresh()->is_unlocked_for_delivery);

        $this->actingAs($client)->getJson($archivePath)->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->getJson($filePath)->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->getJson($shootPath)->assertOk()->assertJsonPath('data.full_payment_downloads_locked', true)
            ->assertJsonMissingPath('data.files.0.path')->assertDontSee('provider.example.test');
        $this->getJson($shootPath.'/files?type=edited')->assertOk()
            ->assertJsonPath('data.0.provider_source_url', null)->assertDontSee('provider.example.test');
        $this->postJson($shootPath.'/files/download', ['file_ids' => [$file->id]])->assertForbidden()->assertJsonPath('code', 'payment_required');
        $publicArchive = URL::temporarySignedRoute('api.public.shoot-media.download', now()->addHour(), ['shoot' => $shoot->id, 'type' => 'edited']);
        $this->getJson($publicArchive)->assertForbidden()->assertJsonPath('code', 'payment_required');

        Payment::factory()->create(['shoot_id' => $shoot->id, 'amount' => 100]);
        $this->get($filePath)->assertOk();
        $this->assertTrue($line->fresh()->is_unlocked_for_delivery);

        $shoot->update(['total_quote' => 200.01]);
        $this->getJson($filePath)->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->assertTrue(app(ShootPaymentEligibilityService::class)->canPay($shoot->fresh()));
        $shoot->update(['total_quote' => 200]);

        PaymentRefund::create(['payment_id' => $firstPayment->id, 'shoot_id' => $shoot->id, 'amount' => 40,
            'provider' => 'manual', 'provider_refund_id' => 'refund-test', 'status' => 'completed']);
        $this->getJson($filePath)->assertForbidden()->assertJsonPath('code', 'payment_required');

        $this->actingAs($admin)->patchJson($policyPath, ['require_full_payment_before_downloads' => false])->assertOk()
            ->assertJsonPath('data.full_payment_downloads_locked', false);
        $this->actingAs($client)->get($filePath)->assertOk();
    }

    public function test_existing_signed_and_guest_downloads_recheck_the_policy_at_redemption(): void
    {
        $this->withCredentials();
        Storage::fake('public');
        $admin = User::factory()->admin()->create();
        $shoot = Shoot::factory()->create(['total_quote' => 200, 'payment_status' => 'paid',
            'workflow_status' => 'delivered', 'status' => 'delivered']);
        $file = $this->photo($shoot, $admin);
        $signed = app(MediaStorage::class)->signedAppUrl($file->path);
        $this->get($signed)->assertOk();

        $legacyArchive = 'share-links/legacy-test.zip';
        Storage::disk('public')->put($legacyArchive, 'ZIP fixture');
        $legacySigned = app(MediaStorage::class)->signedAppUrl($legacyArchive);
        $legacy = ShootShareLink::create(['shoot_id' => $shoot->id, 'created_by' => $admin->id,
            'share_url' => $legacySigned, 'dropbox_path' => $legacyArchive, 'expires_at' => now()->addHour()]);
        $token = Str::random(64);
        $share = ShootGuestShare::create(['shoot_id' => $shoot->id, 'created_by' => $admin->id,
            'email' => 'guest@example.test', 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);
        $session = Str::random(64);
        Cache::put('guest-session:'.hash('sha256', $session), $share->id, now()->addHour());
        $this->withUnencryptedCookie(app(ShootGuestShareService::class)->cookieName($share), $session);
        $guest = '/api/public/guest-shares/'.$token;
        $this->getJson($guest)->assertOk()->assertJsonPath('data.files.0.id', $file->id);

        $shoot->update(['require_full_payment_before_downloads' => true]);
        $this->getJson($signed)->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->getJson($legacySigned)->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->getJson('/api/public/share-links/'.$legacy->public_token)->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->getJson($guest)->assertOk()->assertJsonCount(0, 'data.files');
        $this->getJson($guest.'/files/'.$file->id.'?download=1')->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->getJson($guest.'/files/'.$file->id.'/mls')->assertForbidden()->assertJsonPath('code', 'payment_required');
        $this->postJson($guest.'/downloads', ['size' => 'small'])->assertForbidden()->assertJsonPath('code', 'payment_required');

        config(['media.download_origin' => 'https://downloads.example.test']);
        $staffDownload = $this->actingAs($admin)->get('/api/shoots/'.$shoot->id.'/media/'.$file->id.'/download');
        $staffDownload->assertRedirect();
        $this->assertStringContainsString('staff_viewer='.$admin->id, $staffDownload->headers->get('Location'));
        $this->get($staffDownload->headers->get('Location'))->assertOk();
    }

    private function photo(Shoot $shoot, User $admin, ?int $line = null): ShootFile
    {
        $path = 'shoots/'.$shoot->id.'/completed/test.jpg';
        Storage::disk('public')->put($path, 'JPEG fixture');

        return $shoot->files()->create([
            'shoot_service_id' => $line, 'uploaded_by' => $admin->id, 'filename' => 'test.jpg', 'stored_filename' => 'test.jpg',
            'path' => $path, 'file_size' => 12, 'file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg',
            'media_type' => 'edited', 'workflow_stage' => 'verified', 'scan_status' => 'clean',
            'metadata' => ['original_url' => 'https://provider.example.test/private-original.jpg'],
        ]);
    }
}
