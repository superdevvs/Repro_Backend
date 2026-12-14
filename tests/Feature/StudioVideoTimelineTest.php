<?php

namespace Tests\Feature;

use App\Models\StudioMusicTrack;
use App\Models\StudioVideoEffectPreset;
use App\Models\User;
use App\Services\StudioVideo\EffectPresetDefinitions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudioVideoTimelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['studio_videos.enabled' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'metadata' => ['team_id' => 100]]));
        StudioMusicTrack::create([
            'slug' => 'calm-cottage', 'name' => 'Calm Cottage', 'mood' => 'calm', 'duration_seconds' => 120,
            'bpm' => 90, 'path' => 'library/calm-cottage.m4a', 'beats' => [0.0, 0.667], 'licence' => ['source' => 'test'], 'enabled' => true,
        ]);
    }

    public function test_catalog_is_hidden_until_enabled(): void
    {
        config(['studio_videos.enabled' => false]);
        $this->getJson('/api/studio/videos/catalog')->assertNotFound();
        $this->postJson('/api/studio/videos/timeline/validate', [])->assertNotFound();
    }

    public function test_clients_follow_the_listing_studio_access_rule(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        config(['studio.client_access_enabled' => false]);
        $this->getJson('/api/studio/videos/catalog')->assertStatus(403);
        config(['studio.client_access_enabled' => true]);
        $this->getJson('/api/studio/videos/catalog')->assertOk();
    }

    public function test_catalog_lists_twenty_five_effects_in_three_categories_and_hides_storage_paths(): void
    {
        $response = $this->getJson('/api/studio/videos/catalog')->assertOk();
        $effects = collect($response->json('data.effects'));
        $this->assertCount(25, $effects);
        $this->assertSame(['exterior_vfx' => 15, 'interior_vfx' => 4, 'motion' => 6], $effects->countBy('category')->all());
        $this->assertTrue($effects->firstWhere('slug', 'sky-lift-reveal')['blocksLinking']);
        $this->assertFalse($effects->firstWhere('slug', 'gentle-breeze')['blocksLinking']);
        $this->assertSame(['exterior'], $effects->firstWhere('slug', 'for-sale-drop')['sceneTypes']);
        $this->assertSame('calm-cottage', $response->json('data.music.0.slug'));
        $this->assertStringNotContainsString('library/', $response->getContent());
    }

    public function test_sync_keeps_staff_choices(): void
    {
        StudioVideoEffectPreset::where('slug', 'lawn-bunny')->update(['enabled' => false, 'sample_path' => 'samples/bunny.mp4']);
        EffectPresetDefinitions::sync();
        $bunny = StudioVideoEffectPreset::where('slug', 'lawn-bunny')->first();
        $this->assertFalse($bunny->enabled);
        $this->assertSame('samples/bunny.mp4', $bunny->sample_path);
        $this->assertSame(25, StudioVideoEffectPreset::count());
        $this->getJson('/api/studio/videos/catalog')->assertJsonCount(24, 'data.effects');
    }

    public function test_valid_timeline_is_normalised(): void
    {
        $timeline = $this->timeline();
        $timeline['variants'][0]['clips'][0]['unexpected'] = 'dropped';
        $timeline['variants'][0]['clips'][1]['linkedToNext'] = true;
        $timeline['variants'][0]['clips'][1]['effect'] = ['preset' => 'gentle-breeze'];
        $timeline['variants'][0]['transitions'][] = ['afterClipId' => 'c2', 'type' => 'whip-pan', 'duration' => 0.5];

        $data = $this->validateTimeline($timeline)->assertOk()->json('data');

        $this->assertSame(2, $data['version']);
        $this->assertSame('portrait', $data['format']);
        $this->assertArrayNotHasKey('unexpected', $data['variants'][0]['clips'][0]);
        // A linked pair is one continuous shot, so its seam is forced to a cut.
        $this->assertEquals(['afterClipId' => 'c2', 'type' => 'cut', 'duration' => 0], $data['variants'][0]['transitions'][1]);
        $this->assertSame('calm-cottage', $data['variants'][0]['audio']['trackId']);
        $this->assertTrue($data['variants'][0]['audio']['beatSync']);
    }

    public function test_text_drops_offer_material_styles_and_a_clip_may_pick_one(): void
    {
        $effect = collect($this->getJson('/api/studio/videos/catalog')->assertOk()->json('data.effects'))->firstWhere('slug', 'for-sale-drop');
        $this->assertSame(['solid', 'metal', 'rubber', 'wood', 'liquid'], array_column($effect['styles'], 'id'));
        $this->assertSame([], collect($this->getJson('/api/studio/videos/catalog')->json('data.effects'))->firstWhere('slug', 'gentle-breeze')['styles']);

        $timeline = $this->timeline();
        $timeline['variants'][0]['clips'][0]['effect'] = ['preset' => 'for-sale-drop', 'style' => 'metal'];
        $data = $this->validateTimeline($timeline)->assertOk()->json('data');
        $this->assertSame(['preset' => 'for-sale-drop', 'style' => 'metal'], $data['variants'][0]['clips'][0]['effect']);

        $timeline['variants'][0]['clips'][0]['effect']['style'] = 'glass';
        $this->validateTimeline($timeline)->assertStatus(422)->assertJsonValidationErrors(['variants.0.clips.0.effect.style']);

        // Each style has its own frame and motion; the wording is filled in.
        $preset = StudioVideoEffectPreset::where('slug', 'for-sale-drop')->first();
        $steel = $preset->recipeFor('metal');
        $this->assertStringContainsString('stainless steel', $steel['endFramePrompt']);
        $this->assertStringContainsString('FOR SALE', $steel['motionPrompt']);
        $this->assertNotSame($steel['motionPrompt'], $preset->recipeFor(null)['motionPrompt']);
        $this->assertArrayNotHasKey('styles', $steel);
        $this->assertSame('locked', StudioVideoEffectPreset::where('slug', 'lights-on')->first()->recipeFor('metal')['camera']);
    }

    public function test_link_rules(): void
    {
        $lastLinked = $this->timeline();
        $lastLinked['variants'][0]['clips'][2]['linkedToNext'] = true;
        $this->validateTimeline($lastLinked)->assertUnprocessable()->assertJsonValidationErrors('variants.0.clips.2.linkedToNext');

        $reveal = $this->timeline();
        $reveal['variants'][0]['clips'][0]['effect'] = ['preset' => 'sky-lift-reveal'];
        $reveal['variants'][0]['clips'][0]['linkedToNext'] = true;
        $this->validateTimeline($reveal)->assertUnprocessable()
            ->assertJsonPath('errors', fn ($e) => str_contains($e['variants.0.clips.0.linkedToNext'][0], 'Remove this effect'));
    }

    public function test_rejects_bad_effects_media_duration_text_and_audio(): void
    {
        $cases = [
            'variants.0.clips.0.effect.preset' => fn (&$t) => $t['variants'][0]['clips'][0]['effect'] = ['preset' => 'not-real'],
            'variants.0.clips.0.effect.prompt' => fn (&$t) => $t['variants'][0]['clips'][0]['effect'] = ['prompt' => str_repeat('a', 301)],
            'variants.0.clips.1.mediaId' => fn (&$t) => $t['variants'][0]['clips'][1]['mediaId'] = 'file:999',
            'variants.0.clips.0.duration' => fn (&$t) => $t['variants'][0]['clips'][0]['duration'] = 40,
            'variants.0.text.0.duration' => fn (&$t) => $t['variants'][0]['text'][0]['start'] = 10,
            'variants.0.text.0.style' => fn (&$t) => $t['variants'][0]['text'][0]['style'] = 'comic-sans',
            'variants.0.audio' => fn (&$t) => $t['variants'][0]['audio']['uploadId'] = 'abc',
            'variants.0.clips.1.id' => fn (&$t) => $t['variants'][0]['clips'][1]['id'] = 'c1',
            'variants' => fn (&$t) => $t['variants'] = array_fill(0, 4, $t['variants'][0]),
            'resolution' => fn (&$t) => $t['resolution'] = '8K',
        ];
        foreach ($cases as $field => $mutate) {
            $timeline = $this->timeline();
            $mutate($timeline);
            $this->validateTimeline($timeline)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $disabled = $this->timeline();
        StudioVideoEffectPreset::where('slug', 'fireplace-glow')->update(['enabled' => false]);
        $disabled['variants'][0]['clips'][0]['effect'] = ['preset' => 'fireplace-glow'];
        $this->validateTimeline($disabled)->assertUnprocessable()->assertJsonValidationErrors('variants.0.clips.0.effect.preset');
    }

    private function validateTimeline(array $timeline): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/studio/videos/timeline/validate', ['timeline' => $timeline, 'mediaIds' => ['file:1', 'file:2', 'file:3']]);
    }

    private function timeline(): array
    {
        return [
            'format' => 'portrait', 'branding' => 'branded', 'resolution' => '1080p',
            'variants' => [[
                'name' => 'Video 1',
                'clips' => [
                    ['id' => 'c1', 'mediaId' => 'file:1', 'duration' => 3, 'effect' => null],
                    ['id' => 'c2', 'mediaId' => 'file:2', 'duration' => 3.5],
                    ['id' => 'c3', 'mediaId' => 'file:3', 'duration' => 4, 'crop' => ['x' => 0.1, 'y' => 0, 'width' => 0.5, 'height' => 1]],
                ],
                'transitions' => [['afterClipId' => 'c1', 'type' => 'dissolve', 'duration' => 0.6]],
                'text' => [['id' => 't1', 'content' => '123 Maple Ave', 'start' => 0, 'duration' => 3, 'style' => 'listing-intro', 'position' => 'center']],
                'audio' => ['trackId' => 'calm-cottage', 'volume' => 0.7],
            ]],
        ];
    }
}
