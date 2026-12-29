<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioVideo;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\StudioVideo\ClipPlanner;
use App\Services\StudioVideo\ContinuousReel;
use App\Services\StudioVideo\TimelineValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

class ContinuousReelLoopPlanTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    private function timeline(array $lengths = [4, 3, 3, 4, 4, 4, 3, 5]): array
    {
        $beats = $clips = [];
        foreach ($lengths as $i => $seconds) {
            $beats[] = ['seconds' => $seconds, 'caption' => 'Caption '.$i];
            $clips[] = [
                'id' => 'take'.$i, 'mediaId' => $i === 0 || $i === count($lengths) - 1 ? 'deck' : 'room',
                'duration' => $seconds,
                'effect' => ['prompt' => $i === 7 ? 'Return to the deck.' : 'Follow the path '.$i.'.'],
            ];
        }

        return [
            'version' => 2, 'format' => 'portrait', 'branding' => 'unbranded', 'resolution' => '720p',
            'continuousReel' => ['templateId' => 1003, 'title' => 'Home again', 'loop' => true, 'beats' => $beats],
            'variants' => [['name' => 'Reel takes', 'clips' => $clips]],
        ];
    }

    private function validate(array $timeline): array
    {
        return app(TimelineValidator::class)->validate($timeline, ['deck', 'room']);
    }

    public function test_rejects_invalid_loop_flags_templates_references_and_timing_even_when_the_total_is_thirty_seconds(): void
    {
        $invalid = [
            'short opening' => $this->timeline([3, 4, 3, 4, 4, 4, 3, 5]),
            'short return' => $this->timeline([4, 3, 3, 4, 4, 4, 4, 4]),
            'six beats' => $this->timeline([4, 5, 5, 5, 6, 5]),
        ];
        foreach ([
            'continuousReel.loop' => 'true',
            'continuousReel.hideCaptions' => 1,
            'continuousReel.templateId' => 1001,
            'variants.0.clips.7.mediaId' => 'room',
            'variants.0.clips.7.effect.prompt' => 'Use @Image99 instead.',
        ] as $field => $value) {
            $invalid[$field] = $this->timeline();
            data_set($invalid[$field], $field, $value);
        }
        foreach ([1015, 1016, 1026, 1035, 1050, 1176] as $id) {
            $invalid[$id] = $this->timeline();
            $invalid[$id]['continuousReel']['templateId'] = $id;
        }
        foreach ($invalid as $reason => $timeline) {
            try {
                $this->validate($timeline);
                $this->fail('Accepted an invalid loop for '.$reason);
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('timeline.continuousReel', $error->errors(), $reason);
            }
        }
    }

    public function test_non_loop_reel_can_restore_clean_edition_without_changing_the_master_or_enabling_a_return(): void
    {
        $timeline = $this->timeline([5, 5, 5, 5, 5, 5]);
        $timeline['continuousReel']['templateId'] = 1199;
        unset($timeline['continuousReel']['loop']);
        $captioned = $this->validate($timeline);
        $timeline['continuousReel']['hideCaptions'] = true;
        $clean = $this->validate($timeline);

        $this->assertTrue($clean['continuousReel']['hideCaptions']);
        $this->assertArrayNotHasKey('loop', $clean['continuousReel']);
        $this->assertSame($captioned['continuousReel']['beats'], $clean['continuousReel']['beats']);
        $workspace = new StudioWorkspace(['media' => [
            ['id' => 'deck', 'mediaRef' => 'deck.jpg'], ['id' => 'room', 'mediaRef' => 'room.jpg'],
        ], 'config' => ['timeline' => $captioned]]);
        $original = ContinuousReel::plan($workspace);
        $workspace->config = ['timeline' => $clean];
        $this->assertSame($original, ContinuousReel::plan($workspace));
        $this->assertArrayNotHasKey('returnPrompt', reset($original));
    }

    public function test_only_server_owned_prompts_and_models_reach_the_loop_plan(): void
    {
        $timeline = $this->timeline();
        $timeline['continuousReel'] += [
            'returnPrompt' => 'Unreviewed action', 'returnModel' => 'untrusted/model', 'start_image_url' => 'untrusted input',
        ];
        $clean = $this->validate($timeline);
        $this->assertSame($this->validate($this->timeline()), $clean);
        $this->assertSame('Return to the deck.', $clean['variants'][0]['clips'][7]['effect']['prompt']);
    }

    public function test_only_caption_changes_and_the_clean_edition_share_the_story_master(): void
    {
        $disk = Storage::fake('studio_reels');
        config(['filesystems.disks.studio_reels.root' => $disk->path('')]);
        $workspace = new StudioWorkspace([
            'id' => 'loop-plan',
            'media' => [['id' => 'deck', 'fileId' => 1], ['id' => 'room', 'fileId' => 2]],
        ]);
        $reserve = function (array $timeline) use ($workspace): array {
            $workspace->config = ['timeline' => $this->validate($timeline)];

            return ContinuousReel::reservation($workspace);
        };
        $timeline = $this->timeline();
        $key = $reserve($timeline)['fingerprint'];
        $loop = ContinuousReel::plan($workspace)[$key];
        $this->assertStringContainsString('continuous circuit', $loop['prompt']);
        $this->assertStringContainsString('Leave the final curve in motion', $loop['prompt']);
        $this->assertStringNotContainsString('Slow for the final reveal', $loop['prompt']);
        $this->assertStringContainsString('Never retrace', $loop['prompt']);
        $this->assertStringContainsString('Continue the camera arc', $loop['returnPrompt']);
        $this->assertStringContainsString('No reverse playback', $loop['returnPrompt']);
        $disk->put(ClipPlanner::clipPath($workspace, $key), 'approved master');
        $disk->put(ClipPlanner::framePath($workspace, $key), 'opening frame');
        $clean = $timeline;
        $clean['continuousReel']['hideCaptions'] = true;
        $clean['continuousReel']['beats'][7]['caption'] = 'Again?';
        $this->assertSame(['fingerprint' => $key, 'reuse' => true], $reserve($clean));

        $changed = $timeline;
        $changed['variants'][0]['clips'][7]['effect']['prompt'] = 'Arc left to the first position.';
        $this->assertFalse($reserve($changed)['reuse']);
        $legacy = $timeline;
        unset($legacy['continuousReel']['loop']);
        $original = $reserve($legacy);
        $this->assertNotSame($key, $original['fingerprint']);
        $this->assertFalse($original['reuse']);
        $this->assertArrayNotHasKey('returnPrompt', ContinuousReel::plan($workspace)[$original['fingerprint']]);
        $legacy['continuousReel']['loop'] = false;
        $this->assertSame($original, $reserve($legacy));
    }

    protected function fakeFal(): void
    {
        Http::fake(['https://api.openai.com/v1/moderations' => fn (Request $request) =>
            Http::response(['results' => [['flagged' => str_contains($request['input'], 'Return to the deck.')]]])]);
    }

    public function test_moderates_the_exact_return_before_any_paid_submission_or_queue_dispatch(): void
    {
        Http::preventStrayRequests();
        $this->setUpStudioVideos();
        Storage::fake('studio_receipts');
        config([
            'services.openai.api_key' => 'moderate-only', 'studio_videos.continuous_reels' => true,
            'filesystems.disks.studio_reels.root' => $this->root.'/dedicated-reels',
        ]);
        $user = User::factory()->create(['role' => 'superadmin', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($user);
        $media = [];
        foreach (['deck', 'room'] as $name) {
            $ref = "studio/uploads/100/{$user->id}/{$name}.jpg";
            Storage::disk('public')->put($ref, $this->jpeg(600, 400));
            $media[] = ['id' => $name, 'mediaRef' => $ref];
        }
        $id = $this->postJson('/api/studio/workspaces', [
            'name' => 'Home again', 'presetId' => 'video-editor', 'media' => $media,
            'config' => ['ratio' => '9:16', 'duration' => 30, 'timeline' => $this->timeline()],
        ])->assertCreated()->json('data.id');
        $workspace = StudioWorkspace::findOrFail($id);
        $spec = array_values(ContinuousReel::plan($workspace))[0];
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'blocked-loop'])
            ->assertUnprocessable();
        Http::assertSentCount(2);
        foreach ([$spec['prompt'], $spec['returnPrompt']] as $prompt) {
            Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/moderations') && $r['input'] === $prompt);
        }
        Queue::assertNotPushed(ProcessStudioVideo::class);
        $this->assertSame('draft', $workspace->refresh()->status);
        $this->assertDatabaseCount('listing_studio_orders', 0);
    }
}
