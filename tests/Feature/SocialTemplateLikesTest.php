<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SocialTemplateLikesTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/social-studio/likes';

    public function test_requires_an_eligible_account_for_reads_and_writes(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->putJson(self::API.'/p01', ['liked' => true])->assertUnauthorized();
        $this->actingAs(User::factory()->photographer()->create());
        $this->getJson(self::API)->assertForbidden();
        $this->putJson(self::API.'/p01', ['liked' => true])->assertForbidden();
        $this->assertDatabaseCount('social_template_likes', 0);
    }

    public function test_counts_are_shared_but_personal_state_is_private_and_retries_are_idempotent(): void
    {
        [$first, $second] = User::factory()->count(2)->create();
        $this->actingAs($first);
        $empty = $this->getJson(self::API)->assertOk();
        $this->assertSame('{"data":{}}', $empty->getContent());
        $empty->assertHeader('Cache-Control', 'no-store, private');

        $one = ['count' => 1, 'liked' => true];
        $other = ['count' => 1, 'liked' => false];
        $two = ['count' => 2, 'liked' => true];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->putJson(self::API.'/p01', ['liked' => true, 'user_id' => $second->id, 'count' => 101])
                ->assertOk()->assertExactJson(['data' => $one])->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->assertDatabaseHas('social_template_likes', ['user_id' => $first->id, 'template_id' => 'p01']);
        $this->actingAs($second);
        $this->getJson(self::API)->assertExactJson(['data' => ['p01' => $other]]);
        $this->putJson(self::API.'/p01', ['liked' => true])->assertExactJson(['data' => $two]);
        $this->putJson(self::API.'/private-tour', ['liked' => true])->assertExactJson(['data' => $one]);
        $this->actingAs($first);
        $this->getJson(self::API)->assertExactJson(['data' => ['p01' => $two, 'private-tour' => $other]]);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->putJson(self::API.'/p01', ['liked' => false])->assertExactJson(['data' => $other]);
        }
        $this->actingAs($second);
        $this->getJson(self::API)->assertExactJson(['data' => ['p01' => $one, 'private-tour' => $one]]);
        $this->putJson(self::API.'/p01', ['liked' => false])->assertExactJson(['data' => ['count' => 0, 'liked' => false]]);
        $this->getJson(self::API)->assertExactJson(['data' => ['private-tour' => $one]]);
        DB::table('users')->where('id', $second->id)->delete();
        $this->assertDatabaseCount('social_template_likes', 0);
    }

    public function test_accepts_canonical_keys_only_and_strict_boolean_state(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach ([[], ['liked' => 'true'], ['liked' => 1], ['liked' => null], ['liked' => 0]] as $input) {
            $this->putJson(self::API.'/p01', $input)->assertUnprocessable();
        }
        foreach (['p1', 's00', 'c73', 'p81', 's81', 'c82', 'reel-0', 'reel-01', 'reel-12', 'reel-1089',
            'reel-1098', 'reel-1199', 'reel-1200', 'reel-1000', 'draft-123', 'P01'] as $id) {
            $this->putJson(self::API.'/'.$id, ['liked' => true])->assertNotFound();
        }
        $this->assertDatabaseCount('social_template_likes', 0);
        $valid = ['p01', 'p80', 's01', 's80', 'c01', 'c72', 'c81', 'private-tour', 'reel-1', 'reel-11',
            'reel-1001', 'reel-1088', 'reel-1099', 'reel-1198'];
        foreach ($valid as $id) {
            $this->putJson(self::API.'/'.$id, ['liked' => true])->assertOk();
        }
        $this->assertDatabaseCount('social_template_likes', count($valid));
    }
}
