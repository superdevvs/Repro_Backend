<?php

namespace Tests\Feature;

use App\Models\{LightboxAiEdit, Shoot, ShootFile, User};
use App\Services\LightboxAi\EditAllowance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Queue};
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LightboxGenerationCreditsTest extends TestCase
{
    use RefreshDatabase;

    private const ACCOUNTS = '/api/admin/robbie-settings/listing-studio/credit-accounts';
    private User $staff;
    private User $client;
    private User $manager;
    private Shoot $shoot;
    private ShootFile $file;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['lightbox-ai.enabled' => true, 'lightbox-ai.tools.extend-vertically.enabled' => true, 'services.fal.key' => 'fixture']);
        $this->staff = User::factory()->create(['role' => 'superadmin']);
        $this->manager = User::factory()->create(['role' => 'editing_manager']);
        $this->client = User::factory()->create(['role' => 'client']);
        $this->shoot = Shoot::factory()->create(['client_id' => $this->client->id,'status' => 'delivered',
            'workflow_status' => 'delivered','payment_status' => 'paid','total_quote' => 400]);
        $this->file = $this->photo();
    }

    private function photo(): ShootFile
    {
        return ShootFile::create(['shoot_id'=>$this->shoot->id, 'filename'=>'Room.jpg', 'stored_filename'=>'room.jpg',
            'path'=>'test/room.jpg','file_type'=>'image/jpeg','file_size'=>800,'media_type'=>'edited','workflow_stage'=>'verified',
            'uploaded_by'=>$this->manager->id,'scan_status'=>'clean','content_version'=>1,'width'=>1200,'height'=>800]);
    }

    private function url(?ShootFile $file = null): string
    {
        return '/api/shoots/'.$this->shoot->id.'/files/'.($file ?? $this->file)->id.'/ai-edits';
    }

    private function preview(): array
    {
        return ['tool'=>'extend-vertically', 'settings'=>['ratio'=>'9:16'], 'variation'=>true, 'source_version'=>1,'idempotency_key'=>(string) Str::uuid()];
    }

    private function tools()
    {
        return collect($this->getJson($this->url())->assertOk()->json('data.tools'))->keyBy('id');
    }

    private function grant(User $target, int $amount, ?string $key = null)
    {
        return $this->postJson(self::ACCOUNTS.'/'.$target->id.'/top-ups',['amount'=>$amount,'idempotency_key'=>$key ?? (string) Str::uuid()]);
    }

    public function test_staff_entitlements_apply_to_the_signed_in_actor_and_manager_counter_is_shared(): void
    {
        Sanctum::actingAs($this->manager);
        $this->assertSame([999], $this->tools()->pluck('remaining')->unique()->values()->all());
        $this->assertTrue($this->tools()['extend-vertically']['unlimited']);
        $input = $this->preview();
        $id = $this->postJson($this->url(), $input)->assertAccepted()->json('data.id');
        $this->postJson($this->url(), $input)->assertAccepted()->assertJsonPath('data.id',$id);
        $this->assertSame([998], $this->tools()->pluck('shared_remaining')->unique()->values()->all());
        LightboxAiEdit::findOrFail($id)->update(['status'=>'ready','quota_state'=>'consumed']);
        $this->assertSame([998], $this->tools()->pluck('remaining')->unique()->values()->all());
        $this->postJson($this->url().'/scene',['scene'=>'interior','signals'=>['clutter'=>true]])->assertOk();
        $objects = ['regions'=>[[[0.1,0.1],[0.4,0.1],[0.4,0.3],[0.1,0.3]]]];
        $second = $this->postJson($this->url(), ['tool'=>'declutter','settings'=>$objects] + $this->preview())->assertAccepted()->json('data.id');
        $this->assertSame([997], $this->tools()->pluck('remaining')->unique()->values()->all());
        LightboxAiEdit::findOrFail($second)->update(['status'=>'failed','quota_state'=>'released']);
        $this->assertSame([998], $this->tools()->pluck('remaining')->unique()->values()->all());
        Sanctum::actingAs($this->client);
        $this->assertSame(3, $this->tools()['extend-vertically']['remaining']);
        Sanctum::actingAs($this->staff);
        $tool = $this->tools()['extend-vertically'];
        $this->assertTrue($tool['unlimited']);
        $this->assertNull($tool['shared_remaining']);
        $this->postJson($this->url(), $this->preview())->assertAccepted();
        $this->assertDatabaseHas('lightbox_ai_edits', ['quota_owner_id'=>$this->staff->id,'quota_bucket'=>EditAllowance::UNLIMITED_BUCKET]);
    }

    public function test_manager_can_continue_at_zero_and_new_credits_are_not_offset_by_overflow(): void
    {
        Sanctum::actingAs($this->manager);
        $id = $this->postJson($this->url(), $this->preview())->assertAccepted()->json('data.id');
        $row = (array) DB::table('lightbox_ai_edits')->find($id);
        unset($row['id']);
        $row['status'] = 'ready';
        $row['quota_state'] = 'consumed';
        foreach (array_chunk(array_fill(0,998,$row),20) as $records) DB::table('lightbox_ai_edits')->insert($records);
        $tool = $this->tools()['extend-vertically'];
        $this->assertSame(0,$tool['remaining']);
        $this->assertTrue($tool['enabled']);
        $this->assertFalse($tool['quota_exhausted']);
        $this->postJson($this->url(), $this->preview())->assertAccepted();
        $this->assertDatabaseHas('lightbox_ai_edits',['quota_owner_id'=>$this->manager->id,'quota_bucket'=>EditAllowance::UNLIMITED_BUCKET]);
        Sanctum::actingAs($this->staff);
        $this->grant($this->manager,3)->assertOk()->assertJsonPath('data.shared_remaining',3);
        Sanctum::actingAs($this->manager);
        $this->postJson($this->url(), $this->preview())->assertAccepted();
        $this->assertSame([2],$this->tools()->pluck('remaining')->unique()->values()->all());
    }

    public function test_rep_shared_quota_restarts_at_local_midnight_and_carries_unspent_top_ups(): void
    {
        config(['schedule.calendar_timezone' => 'America/New_York']);
        $this->travelTo(now('UTC')->setDate(2026, 4, 1)->setTime(3, 59, 59));
        $rep = User::factory()->create(['role'=>'salesRep', 'account_status'=>'active']);
        $admin = User::factory()->create(['role'=>'admin', 'account_status'=>'active']);
        $credits = app(EditAllowance::class);
        $period = $credits->period($rep);
        $this->assertSame('rep-month-2026-03', $period['bucket']);
        $this->assertSame('2026-04-01T04:00:00.000000Z', $period['resets_at']);
        $this->assertSame(99, $credits->account($rep)['shared_remaining']);
        $this->assertFalse($credits->account($rep)['unlimited']);

        // Reuse the complete reservation schema, alternating presets and both billable states.
        Sanctum::actingAs($this->manager);
        $id = $this->postJson($this->url(), $this->preview())->assertAccepted()->json('data.id');
        $row = (array) DB::table('lightbox_ai_edits')->find($id);
        unset($row['id']);
        $row['actor_id'] = $row['quota_owner_id'] = $rep->id;
        $row['quota_bucket'] = $period['bucket'];
        $row['quota_state'] = 'consumed';
        $row['status'] = 'ready';
        foreach (array_chunk(array_fill(0, 98, $row), 15) as $records) {
            DB::table('lightbox_ai_edits')->insert($records);
        }
        $balances = $credits->balances($rep, $period);
        $this->assertSame([1], array_values(array_unique(array_column($balances, 'remaining'))));
        $this->assertSame($period['bucket'], $credits->reservationBucket($period, $balances['golden-hour']));
        $row['quota_state'] = 'reserved';
        $row['tool'] = 'golden-hour';
        DB::table('lightbox_ai_edits')->insert($row);
        $this->assertSame(0, $credits->balances($rep, $period)['extend-vertically']['remaining']);
        Sanctum::actingAs($admin);
        $key = (string) Str::uuid();
        $grant = $this->grant($rep, 3, $key)->assertOk()->assertJsonPath('data.shared_remaining', 3)->json('grant.id');
        $this->grant($rep, 3, $key)->assertOk()->assertJsonPath('grant.id', $grant);
        $this->assertDatabaseCount('lightbox_generation_grants', 1);
        $this->assertSame(EditAllowance::SHARED_BUCKET, $credits->reservationBucket($period, $credits->balances($rep, $period)['golden-hour']));
        $row['quota_bucket'] = EditAllowance::SHARED_BUCKET;
        $bonus = DB::table('lightbox_ai_edits')->insertGetId($row);
        Sanctum::actingAs($rep);
        $this->getJson('/api/marketing-studio/generation-credits')->assertOk()
            ->assertJsonPath('data.shared_remaining', 2)->assertJsonPath('data.included_remaining', 0);
        $this->travel(1)->seconds();
        $this->getJson('/api/marketing-studio/generation-credits')->assertOk()
            ->assertJsonPath('data.shared_remaining', 101)->assertJsonPath('data.monthly_limit', 99)
            ->assertJsonPath('data.included_remaining', 99)->assertJsonPath('data.top_up_remaining', 2);
        DB::table('lightbox_ai_edits')->where('id', $bonus)->update(['quota_state'=>'released']);
        $this->assertSame(102, $credits->account($rep)['shared_remaining']);
        $this->assertSame('rep-month-2026-04', $credits->period($rep)['bucket']);
    }

    public function test_admin_top_ups_only_target_active_primary_reps(): void
    {
        $admin = User::factory()->create(['role'=>'admin','secondary_roles'=>['superadmin'], 'account_status'=>'active']);
        $rep = User::factory()->create(['role'=>'salesRep', 'name'=>'Studio Rep', 'account_status'=>'active']);
        $other = User::factory()->create(['role'=>'client', 'name'=>'Studio Rep', 'secondary_roles'=>['salesRep']]);
        Sanctum::actingAs($admin);
        $this->getJson(self::ACCOUNTS.'?search=Studio%20Rep')->assertOk()->assertJsonCount(1,'data')
            ->assertJsonPath('data.0.id', $rep->id);
        $this->getJson(self::ACCOUNTS.'/'.$rep->id)->assertOk()->assertJsonPath('data.shared_remaining', 99);
        foreach ([$admin, $other, $this->client, $this->manager, $this->staff] as $target) {
            $this->grant($target, 3)->assertForbidden();
            $this->getJson(self::ACCOUNTS.'/'.$target->id)->assertForbidden();
        }
        $this->getJson('/api/marketing-studio/generation-credits')->assertForbidden();
        $this->withHeader('X-Impersonate-User-Id', (string) $rep->id)->grant($rep, 3)->assertForbidden();
        $this->flushHeaders();
        Sanctum::actingAs($rep);
        $this->grant($rep, 3)->assertForbidden();
        $this->getJson(self::ACCOUNTS.'?search=Studio')->assertForbidden();
        Sanctum::actingAs($admin);
        $rep->update(['account_status'=>'inactive']);
        $this->grant($rep, 3)->assertForbidden();
        $this->assertDatabaseCount('lightbox_generation_grants', 0);
    }

    public function test_non_rep_grants_are_superadmin_only_and_idempotent_for_the_target_and_amount(): void
    {
        $key = (string) Str::uuid();
        foreach ([$this->manager,$this->client,User::factory()->create(['role'=>'admin','secondary_roles'=>['superadmin']])] as $actor) {
            Sanctum::actingAs($actor);
            $this->grant($this->client,2,$key)->assertForbidden();
            if ($actor->role !== 'admin') $this->getJson(self::ACCOUNTS.'?search=example')->assertForbidden();
            $this->getJson(self::ACCOUNTS.'/'.$this->client->id)->assertForbidden();
        }
        Sanctum::actingAs($this->staff);
        $this->withHeader('X-Impersonate-User-Id',(string)$this->client->id)->grant($this->client,2,$key)->assertForbidden();
        $this->flushHeaders();
        Sanctum::actingAs($this->staff);
        $this->getJson(self::ACCOUNTS.'?search='.urlencode($this->manager->email))->assertOk()->assertJsonPath('data.0.id',$this->manager->id);
        $this->getJson(self::ACCOUNTS.'/'.$this->manager->id)->assertOk()->assertJsonPath('data.shared_remaining',999);
        $this->grant($this->client,0)->assertUnprocessable();
        $grant = $this->grant($this->client,2,$key)->assertOk()->assertJsonPath('data.shared_remaining',2)->json('grant.id');
        $this->grant($this->client,2,$key)->assertOk()->assertJsonPath('grant.id',$grant);
        $this->grant($this->manager,2,$key)->assertConflict();
        $this->grant($this->client,3,$key)->assertConflict();
        $this->assertDatabaseCount('lightbox_generation_grants',1);
        $this->assertDatabaseHas('lightbox_generation_grants',['actor_id'=>$this->staff->id,'account_id'=>$this->client->id,'amount'=>2,'request_key'=>$key]);
    }

    public function test_studio_account_shows_only_the_clients_shared_generations_separately_from_subscription_credit(): void
    {
        $account = '/api/listing-studio/client/account';
        Sanctum::actingAs($this->staff);
        $this->grant($this->client, 135)->assertOk()->assertJsonPath('data.shared_remaining', 135);

        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson($account)->assertOk()->assertJsonPath('data.generationCredits.sharedRemaining', 0);

        Sanctum::actingAs($this->client);
        $this->getJson($account)->assertOk()->assertJsonPath('data.generationCredits', ['sharedRemaining' => 135])
            ->assertJsonPath('data.credits.availableCents', 0)->assertJsonPath('data.capabilities.canUseCredits', false);
        $this->getJson('/api/listing-studio/client/transactions')->assertOk()->assertJsonCount(0, 'data.transactions');
    }

    public function test_client_spends_included_credit_first_then_shared_grants_and_batch_rolls_back_if_short(): void
    {
        config(['lightbox-ai.tools.extend-vertically.limits.free'=>1]);
        Sanctum::actingAs($this->staff);
        $this->grant($this->client,1)->assertOk();
        Sanctum::actingAs($this->client);
        $this->assertSame(2,$this->tools()['extend-vertically']['remaining']);
        $this->postJson($this->url(),$this->preview())->assertAccepted();
        $this->assertDatabaseHas('lightbox_ai_edits',['quota_owner_id'=>$this->client->id,'quota_bucket'=>'free-lifetime']);
        $this->getJson('/api/listing-studio/client/account')->assertOk()->assertJsonPath('data.generationCredits.sharedRemaining', 1);
        $items = [];
        foreach ([$this->photo(),$this->photo()] as $file) {
            $catalog = $this->getJson($this->url($file))->assertOk()->json('data');
            $items[] = ['file_id'=>$file->id,'settings'=>['ratio'=>'9:16'],'source_version'=>1,
                'source_signature'=>$catalog['source']['signature'],'idempotency_key'=>(string) Str::uuid()];
        }
        $this->postJson('/api/shoots/'.$this->shoot->id.'/ai-edits/batch',['tool'=>'extend-vertically','photos'=>$items])->assertStatus(429);
        $this->assertDatabaseCount('lightbox_ai_edits',1);
        $input = $this->preview();
        $id = $this->postJson($this->url(),$input)->assertAccepted()->json('data.id');
        $this->postJson($this->url(),$input)->assertAccepted()->assertJsonPath('data.id',$id);
        $this->assertSame(3,$this->tools()['golden-hour']['remaining']);
        $this->assertDatabaseHas('lightbox_ai_edits',['id'=>$id,'quota_bucket'=>EditAllowance::SHARED_BUCKET]);
        $this->getJson('/api/listing-studio/client/account')->assertOk()->assertJsonPath('data.generationCredits.sharedRemaining', 0);
        $this->postJson($this->url(),$this->preview())->assertStatus(429);
        LightboxAiEdit::findOrFail($id)->update(['status'=>'failed','quota_state'=>'released']);
        $this->assertSame(1,$this->tools()['extend-vertically']['remaining']);
        $this->getJson('/api/listing-studio/client/account')->assertOk()->assertJsonPath('data.generationCredits.sharedRemaining', 1);
    }
}
