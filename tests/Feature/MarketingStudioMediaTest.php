<?php

namespace Tests\Feature;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class MarketingStudioMediaTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/marketing-studio/media';

    private User $client;
    private Shoot $shoot;
    private ShootFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Queue::fake();
        Http::preventStrayRequests();
        $this->client = User::factory()->create(['name' => 'Taylor Morgan']);
        $this->actingAs($this->client);
        $this->shoot = Shoot::factory()->create([
            'client_id' => $this->client->id, 'status' => 'completed', 'workflow_status' => 'delivered',
            'address' => '41 Rose Lane', 'admin_verified_at' => now(), 'completed_at' => now(),
            'total_quote' => 0, 'payment_status' => 'paid',
        ]);
        $this->file = ShootFile::create([
            'shoot_id' => $this->shoot->id, 'filename' => 'room.png', 'stored_filename' => 'room.png',
            'path' => 'social/room.png', 'file_type' => 'image/png', 'mime_type' => 'image/png', 'file_size' => 40,
            'media_type' => 'photo', 'uploaded_by' => $this->client->id, 'workflow_stage' => ShootFile::STAGE_VERIFIED,
            'scan_status' => 'clean', 'is_hidden' => false,
        ]);
    }

    public function test_reopens_only_currently_eligible_files_and_omits_client_details(): void
    {
        $url = self::URL.'?shoots[]='.$this->shoot->id;
        $this->getJson($url)->assertOk()->assertJsonPath('listings.0.assets.0.fileId', $this->file->id)
            ->assertJsonMissingPath('listings.0.photographer')->assertJsonMissingPath('listings.0.client');
        $this->getJson(self::URL.'?client=Taylor')->assertUnprocessable();
        $this->actingAs(User::factory()->create())->getJson($url)->assertOk()->assertJsonCount(0, 'listings');
        $this->actingAs($this->client);
        $this->file->forceFill(['is_hidden' => true])->save();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'listings');
        $this->file->forceFill(['is_hidden' => false])->save();
        $this->shoot->forceFill(['payment_status' => 'unpaid', 'total_quote' => 100])->save();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'listings');
    }

    public function test_staff_can_filter_released_photos_by_client_date_and_shoot(): void
    {
        foreach (['admin', 'editing_manager', 'superadmin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->getJson(self::URL.'?client=Taylor&month='.now()->format('Y-m').'&q='.$this->shoot->id)
                ->assertOk()->assertJsonPath('listings.0.client', 'Taylor Morgan')
                ->assertJsonPath('listings.0.shootId', $this->shoot->id);
            $this->getJson(self::URL.'?client=Different')->assertOk()->assertJsonCount(0, 'listings');
        }
        $this->actingAs(User::factory()->create(['role' => 'photographer']))->getJson(self::URL)->assertForbidden();
    }
}
