<?php

namespace Tests\Feature;

use App\Models\Shoot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientCheckinsTest extends TestCase
{
    use RefreshDatabase;

    private function client()
    {
        $u = User::factory()->create(['role' => 'client']);
        $this->actingAs($u);

        return $u;
    }

    public function test_private_one_time_response_and_preferences(): void
    {
        $this->postJson('/api/checkins/offer')->assertUnauthorized();
        $u = $this->client();
        $this->getJson('/api/checkins/report')->assertForbidden();
        $this->putJson('/api/checkins/preference', ['enabled' => false])->assertOk();
        $this->postJson('/api/checkins/offer')->assertJsonPath('offer', null);
        $this->putJson('/api/checkins/preference', ['enabled' => true])->assertOk();
        $o = $this->postJson('/api/checkins/offer')->assertOk()->assertJsonPath('offer.question.key', 'welcome')->json('offer');
        $this->postJson('/api/checkins/offer')->assertJsonPath('offer', null);
        $url = '/api/checkins/'.$o['id'].'/respond';
        $this->postJson($url, ['answer' => '6'])->assertUnprocessable();
        $this->client();
        $this->postJson($url, ['answer' => '1'])->assertNotFound();
        $this->actingAs($u)->postJson($url, ['answer' => '1'])->assertOk();
        $this->postJson($url, ['answer' => '1'])->assertOk();
        $this->postJson($url, ['skip' => true])->assertConflict();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->postJson('/api/checkins/offer')->assertForbidden();
        $report = $this->getJson('/api/checkins/report')->assertOk()->assertJsonPath('responses.total', 1)->json();
        $this->assertTrue((bool) $report['responses']['data'][0]['flagged']);
        $this->putJson('/api/checkins/campaign', $report['campaign'])->assertOk();
        $this->putJson('/api/checkins/campaign', $report['campaign'])->assertConflict();
    }

    public function test_canceled_bookings_do_not_trigger_shoot_feedback_and_missing_dates_do_not_block_checkins(): void
    {
        $client = $this->client();
        Shoot::factory()->create(['client_id' => $client->id, 'status' => 'canceled', 'workflow_status' => 'delivered', 'admin_verified_at' => now()->subDays(2)]);
        Shoot::factory()->create(['client_id' => $client->id, 'status' => 'completed', 'workflow_status' => 'cancelled']);
        $this->postJson('/api/checkins/offer')->assertOk()->assertJsonPath('offer.question.key', 'welcome');

        $other = $this->client();
        $booking = Shoot::factory()->create(['client_id' => $other->id]);
        Shoot::whereKey($booking->id)->update(['created_at' => null]);
        $this->postJson('/api/checkins/offer')->assertOk()->assertJsonPath('offer.question.key', '02');
    }

    public function test_photographers_cannot_receive_client_prompts_or_access_staff_feedback(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'photographer']));
        $this->postJson('/api/checkins/offer')->assertForbidden();
        $this->getJson('/api/checkins/preference')->assertForbidden();
        $this->getJson('/api/checkins/report')->assertForbidden();
        $this->getJson('/api/checkins/mine')->assertForbidden();
        $this->getJson('/api/listing-studio/client/early-access')->assertForbidden();
        $this->assertDatabaseCount('client_checkins', 0);
    }

    public function test_delivery_delay_and_skip_pause(): void
    {
        $u = $this->client();
        Shoot::factory()->count(4)->create(['client_id' => $u->id, 'workflow_status' => 'delivered', 'status' => 'delivered', 'admin_verified_at' => now(), 'completed_at' => now()]);
        $offer = '/api/checkins/offer';
        $this->postJson($offer)->assertOk()->assertJsonPath('offer', null);
        $this->travel(25)->hours();
        $one = $this->postJson($offer)->assertJsonPath('offer.question.key', '03')->json('offer.id');
        $this->postJson("/api/checkins/$one/respond", ['skip' => true])->assertOk();
        $this->travel(6)->days();
        $this->postJson($offer)->assertJsonPath('offer', null);
        $this->travel(1)->days();
        $two = $this->postJson($offer)->assertOk()->json('offer.id');
        $this->postJson("/api/checkins/$two/respond", ['skip' => true])->assertOk();
        $this->travel(15)->days();
        $this->postJson($offer)->assertJsonPath('offer', null);
        $this->travel(16)->days();
        $this->assertNotNull($this->postJson($offer)->json('offer'));
    }

    public function test_representative_access_follows_current_assignment(): void
    {
        $client = $this->client();
        $rep = User::factory()->create(['role' => 'salesRep']);
        $id = $this->postJson('/api/checkins/offer')->json('offer.id');
        $this->postJson("/api/checkins/$id/respond", ['answer' => '2'])->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $data = ['assigned_to' => $rep->id, 'resolved' => false];
        $this->putJson("/api/checkins/$id/followup", $data)->assertUnprocessable();
        $client->forceFill(['metadata' => ['accountRepId' => $rep->id]])->save();
        $this->putJson("/api/checkins/$id/followup", $data)->assertOk();
        $this->actingAs($rep)->getJson('/api/checkins/mine')->assertJsonCount(1);
        $client->forceFill(['metadata' => ['accountRepId' => null]])->save();
        $this->getJson('/api/checkins/mine')->assertJsonCount(0);
    }

    public function test_impersonation_and_paused_campaign(): void
    {
        $client = $this->client();
        $admin = User::factory()->create(['role' => 'superadmin']);
        $this->actingAs($admin);
        $this->postJson('/api/checkins/offer', [], ['X-Impersonate-User-Id' => (string) $client->id])->assertForbidden();
        $campaign = $this->actingAs($admin)->getJson('/api/checkins/report')->assertOk()->json('campaign');
        $campaign['enabled'] = false;
        $this->putJson('/api/checkins/campaign', $campaign)->assertOk();
        $this->actingAs($client)->postJson('/api/checkins/offer')->assertJsonPath('offer', null);
    }

    public function test_summary_only_receives_counts_and_reuses_weekly_result(): void
    {
        $this->client();
        $id = $this->postJson('/api/checkins/offer')->json('offer.id');
        $this->postJson("/api/checkins/$id/respond", ['answer' => '4', 'comment' => 'client private comment'])->assertOk();
        $week = now('America/New_York')->startOfWeek(\Carbon\Carbon::MONDAY)->toDateString();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->mock(\App\Services\ReproAi\LlmClient::class)->shouldReceive('chatCompletion')->once()->withArgs(fn ($messages) => ! str_contains(json_encode($messages), 'client private comment'))->andReturn(['choices' => [['message' => ['content' => 'Summary']]]]);
        $campaign = $this->getJson('/api/checkins/report')->json('campaign');
        $campaign['automatic_summary'] = true;
        $this->putJson('/api/checkins/campaign', $campaign)->assertOk();
        $this->travel(7)->days();
        $this->artisan('checkins:weekly-summary')->assertSuccessful();
        $this->postJson('/api/checkins/summary', ['week' => $week])->assertJsonPath('summary', 'Summary');
    }

    public function test_full_rotation_of_fourteen_distinct_questions(): void
    {
        $u = $this->client();
        $topics = [];
        for ($week = 0; $week < 14; $week++) {
            Shoot::factory()->count($week === 0 ? 4 : 1)->create(['client_id' => $u->id, 'status' => 'delivered', 'workflow_status' => 'delivered', 'admin_verified_at' => now()->subDays(3)]);
            $o = app(\App\Services\ClientCheckins::class)->offer($u);
            $q = $o['question'];
            $topics[] = $q['key'];
            $value = match ($q['type']) {
                'choice' => $q['options'][0], 'photos' => 'Bright and airy', 'text' => 'Suggestion', 'score' => '10', default => '5'
            };
            $this->postJson('/api/checkins/'.$o['id'].'/respond', ['answer' => $value])->assertOk();
            $this->travel(8)->days();
        }
        $this->assertCount(14, array_unique($topics));
        $this->assertNull(app(\App\Services\ClientCheckins::class)->offer($u));
    }
}
