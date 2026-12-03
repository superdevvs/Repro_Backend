<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Service;
use App\Models\Shoot;
use App\Models\User;
use App\Services\ExternalBooking\ExternalBookingPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CommercialAreaPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalogue_round_trip_validates_units_and_precision_and_can_switch_back_to_fixed(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $fields = [
            'name' => 'Warehouse photography', 'category_id' => Category::factory()->create()->id,
            'pricing_type' => 'fixed', 'delivery_time' => 24, 'price' => 0,
            'area_unit' => 'sqft', 'area_rate' => '0.65',
        ];
        foreach ([['area_rate' => null], ['area_unit' => null], ['area_rate' => -1],
                  ['area_rate' => 0], ['area_rate' => '0.12345'], ['area_unit' => 'acres'],
                  ['pricing_type' => 'variable']] as $invalid) {
            $this->postJson('/api/admin/services', array_replace($fields, $invalid))->assertUnprocessable();
        }
        $id = $this->postJson('/api/admin/services', $fields)->assertOk()
            ->assertJsonPath('service.area_unit', 'sqft')->assertJsonPath('service.area_rate', '0.6500')->json('service.id');
        $this->getJson('/api/services/'.$id.'/calculate-price?sqft=10000')->assertOk()->assertJsonPath('price', 6500);
        $this->putJson('/api/admin/services/'.$id, ['area_rate' => '2.3456', 'area_unit' => 'sqm'])
            ->assertOk()->assertJsonPath('data.area_rate', '2.3456')->assertJsonPath('data.area_unit', 'sqm');
        $this->getJson('/api/services/'.$id.'/calculate-price?sqft=1234')->assertOk()->assertJsonPath('price', 268.91);
        $this->putJson('/api/admin/services/'.$id, ['area_unit' => null, 'area_rate' => null, 'price' => 100])->assertOk();
        $this->getJson('/api/services/'.$id.'/calculate-price')->assertOk()->assertJsonPath('price', 100);
    }

    public function test_client_charge_is_computed_from_the_property_and_retained_after_catalogue_edits(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $service = Service::factory()->create([
            'price' => 0, 'area_unit' => 'sqft', 'area_rate' => '0.65', 'photographer_required' => false,
        ]);
        $payload = [
            'address' => '100 Market Street', 'city' => 'Arlington', 'state' => 'VA', 'zip' => '22201',
            'services' => [['id' => $service->id, 'quantity' => 1, 'price' => 0.65]],
        ];
        foreach ([null, 0, -1, 54.5] as $invalidArea) {
            $this->postJson('/api/shoots', $payload + ['property_details' => ['sqft' => $invalidArea]])
                ->assertUnprocessable()->assertJsonValidationErrors('sqft');
        }
        $id = $this->postJson('/api/shoots', $payload + ['property_details' => ['sqft' => 10000]])->assertCreated()->json('data.id');
        $shoot = Shoot::findOrFail($id);
        $this->assertEquals(6500, $shoot->base_quote);
        $this->assertEquals(6500, $shoot->serviceItems()->sole()->price);

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $service->update(['area_rate' => 1]);
        $this->patchJson('/api/shoots/'.$id, ['services' => [['id' => $service->id]]])->assertOk();
        $this->assertEquals(6500, $shoot->fresh()->base_quote);

        $extra = Service::factory()->create(['area_unit' => 'sqm', 'area_rate' => 2, 'price' => 0, 'photographer_required' => false]);
        $this->patchJson('/api/shoots/'.$id, ['services' => [['id' => $service->id], ['id' => $extra->id, 'price' => 0]]])
            ->assertOk();
        $this->assertEquals(8358.06, $shoot->fresh()->base_quote);
    }

    public function test_metric_rate_uses_each_units_footage_and_the_external_price_uses_the_same_rounding(): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $service = Service::factory()->create([
            'area_unit' => 'sqm', 'area_rate' => 2, 'price' => 0, 'photographer_required' => false,
            'photographer_pay_type' => 'percent', 'photographer_pay_percent' => 10,
        ]);
        $units = [
            ['client_key' => 'one', 'label' => 'Suite one', 'kind' => 'unit', 'sqft' => 1000],
            ['client_key' => 'two', 'label' => 'Suite two', 'kind' => 'unit', 'sqft' => 2500],
        ];
        $payload = [
            'address' => '100 Market Street', 'city' => 'Arlington', 'state' => 'VA', 'zip' => '22201',
            'units' => $units,
            'service_lines' => [
                ['client_key' => 'one-photo', 'unit_client_key' => 'one', 'service_id' => $service->id, 'price' => 1],
                ['client_key' => 'two-photo', 'unit_client_key' => 'two', 'service_id' => $service->id, 'price' => 1],
            ],
        ];
        unset($payload['units'][1]['sqft']);
        $this->postJson('/api/shoots', $payload)->assertUnprocessable()->assertJsonValidationErrors('service_lines.1');
        $payload['units'] = $units;
        $shoot = Shoot::findOrFail($this->postJson('/api/shoots', $payload)->assertCreated()->json('data.id'));
        $this->assertEquals(650.33, $shoot->base_quote);
        $this->assertEquals(185.81, $shoot->serviceItems()->where('client_key', 'one-photo')->sole()->price);
        $this->assertEquals(46.45, $shoot->serviceItems()->where('client_key', 'two-photo')->sole()->photographer_pay);
        $external = app(ExternalBookingPricing::class)->resolve([['id' => $service->id, 'price' => 1]], 1000);
        $this->assertSame(185.81, $external[0]['price']);
    }
}
