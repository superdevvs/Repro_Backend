<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ListingStudio\ListingStudioCatalogService;
use App\Services\Studio\HolidayWeather;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketingSeasonTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/marketing-studio/holiday';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 23));
        config(['listing-studio.paid_enabled' => true, 'listing-studio.paid_services.holiday' => true,
            'listing-studio.holiday.starts_on' => '2026-12-01', 'listing-studio.holiday.ends_on' => '2027-01-06']);
    }

    public function test_staff_control_is_shared_and_does_not_override_season_dates(): void
    {
        $catalog = app(ListingStudioCatalogService::class);
        foreach (['admin', 'superadmin', 'editing_manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'account_status' => 'active']));
            $this->getJson(self::URL)->assertOk()->assertJson(['inSeason' => true, 'paused' => false]);
            $this->putJson(self::URL, ['paused' => true])->assertOk()->assertJsonPath('paused', true);
            $this->getJson(self::URL)->assertJson(['paused' => true, 'ordersEnabled' => false, 'previewsEnabled' => false]);
            $this->assertFalse($catalog->holidayAvailable());
            $this->assertNull(HolidayWeather::availableUntil());
            $this->putJson(self::URL, ['paused' => false])->assertOk();
            $this->assertTrue($catalog->holidayAvailable());
        }
        $this->putJson(self::URL, ['paused' => 'arbitrary'])->assertUnprocessable();
        $this->travelTo(now()->setDate(2027, 1, 8));
        $this->getJson(self::URL)->assertJsonPath('inSeason', false);
        $this->putJson(self::URL, ['paused' => false])->assertConflict();
        $this->assertNull(HolidayWeather::availableUntil());
    }

    public function test_image_and_video_preset_entry_tracks_listing_availability(): void
    {
        config(['lightbox-ai.enabled' => true, 'lightbox-ai.tools.holiday.enabled' => true, 'services.fal.key' => 'fixture']);
        $path = '/api/studio/workspaces/capabilities';
        foreach (['admin', 'superadmin', 'editing_manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'account_status' => 'active']));
            $this->getJson($path)->assertOk()->assertJsonPath('data.holidayUntil', '2027-01-07T00:00:00-05:00');
        }
        $this->putJson(self::URL, ['paused' => true])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.holidayUntil');
        $this->putJson(self::URL, ['paused' => false])->assertOk();
        config(['lightbox-ai.tools.holiday.enabled' => false]);
        $this->getJson($path)->assertOk()->assertJsonMissingPath('data.holidayUntil');
        Http::assertNothingSent();
    }

    public function test_control_requires_own_staff_session(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        foreach (['client', 'editor', 'salesRep'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'account_status' => 'active']));
            $this->getJson(self::URL)->assertForbidden();
            $this->putJson(self::URL, ['paused' => true])->assertForbidden();
        }
        $actor = User::factory()->create(['role' => 'superadmin', 'account_status' => 'active']);
        Sanctum::actingAs($actor);
        $this->withHeader('X-Impersonate-User-Id', (string) $actor->id)->putJson(self::URL, ['paused' => true])->assertForbidden();
        $this->assertFalse(HolidayWeather::paused());
    }
}
