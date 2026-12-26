<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioVideo;
use App\Models\StudioVideoEffectPreset;
use App\Models\StudioVideoRender;
use App\Models\StudioWorkspace;
use App\Services\ReproAi\LlmClient;
use App\Services\StudioVideo\FitFrameCheck;
use App\Services\StudioVideo\VideoPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

/** Create video: AI clips are generated once (checkpointed, reused), then every variant is rendered. */
class StudioVideoGenerationTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027, 1, 2));
        $this->setUpStudioVideos();
    }

    public function test_generate_is_refused_until_switched_on_and_rendering_is_installed(): void
    {
        $user = $this->actor();
        $id = $this->workspace($user)->id;

        config(['studio_videos.generation_enabled' => false]);
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1])->assertUnprocessable();

        config(['studio_videos.generation_enabled' => true, 'studio_videos.render.script' => null]);
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1])->assertStatus(503);
        Queue::assertNothingPushed();
    }

    public function test_clips_are_generated_once_then_every_variant_is_rendered_and_served(): void
    {
        $user = $this->actor();
        $id = $this->workspace($user)->id;
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'first'])->assertAccepted()
            ->assertJsonPath('data.status', 'generating');
        Queue::assertPushed(ProcessStudioVideo::class);

        $this->runJob($id);
        $workspace = StudioWorkspace::findOrFail($id);
        $this->assertSame('completed', $workspace->status, (string) $workspace->error);

        // One effect clip (image-to-video) and one linked clip (start + tail frame): two paid submissions.
        $this->assertCount(2, $this->submits);
        $this->assertCount(1, array_filter($this->submits, fn ($payload) => isset($payload['tail_image_url'])));
        // Branding "both": a branded and an unbranded render of the one variant.
        $this->assertSame(2, StudioVideoRender::where('workspace_id', $id)->where('status', 'completed')->count());
        Process::assertRanTimes(fn (PendingProcess $process) => in_array('--bundle', $process->command, true), 2);

        $response = $this->getJson("/api/studio/workspaces/{$id}")->assertOk()
            ->assertJsonCount(2, 'data.outputs')
            ->assertJsonPath('data.outputs.0.kind', 'video');
        $files = $response->json('data.videoFiles');
        $this->assertCount(2, $files['renders']);
        $this->assertArrayHasKey('c1', $files['clips']);
        $this->assertArrayHasKey('c2', $files['clips']);

        $render = array_values($files['renders'])[0];
        $this->get($render['url'])->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->get($render['url'].'x')->assertForbidden();

        // Editing only text re-renders without paying for clips again.
        $timeline = $workspace->config['timeline'];
        $timeline['variants'][0]['text'][0]['content'] = 'Just listed';
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => $workspace->version, 'config' => ['timeline' => $timeline]])->assertOk();
        $version = StudioWorkspace::findOrFail($id)->version;
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => $version, 'requestId' => 'second'])->assertAccepted();
        $this->runJob($id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($id)->status);
        $this->assertCount(2, $this->submits);
    }

    public function test_render_only_effects_use_project_references_without_an_ai_clip_charge(): void
    {
        $workspace = $this->workspace($this->actor());
        $id = $workspace->id;
        $timeline = $workspace->config['timeline'];
        $timeline['branding'] = 'unbranded';
        $timeline['resolution'] = '720p';
        $timeline['variants'][0]['clips'] = [[
            'id' => 'c1', 'mediaId' => 'm1', 'duration' => 6,
            'effect' => ['preset' => 'finish-triptych', 'referenceMediaIds' => ['m2', 'm3']],
        ]];
        $timeline['variants'][0]['transitions'] = [];
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 1, 'config' => ['timeline' => $timeline]])->assertOk();
        $quote = app(VideoPricing::class)->quote($workspace->fresh());
        $this->assertSame(0, $quote['aiClips']);
        $this->assertSame(0, $quote['reusedClips']);

        $received = [];
        Process::fake(function (PendingProcess $process) use (&$received) {
            $arg = fn (string $name) => $process->command[array_search('--'.$name, $process->command, true) + 1];
            $props = json_decode(File::get($arg('props')), true);
            $received = [
                'photoIds' => array_keys($props['media']),
                'effect' => $props['variant']['clips'][0]['effect'],
                'clipMedia' => $props['clipMedia'],
                'assetCount' => count(File::files($arg('assets'))),
                'scale' => $arg('scale'),
            ];
            File::put($arg('out'), 'fake-mp4');

            return Process::result(json_encode(['ok' => true, 'frames' => 180, 'width' => 1280, 'height' => 720]));
        });

        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 2, 'requestId' => 'triptych'])->assertAccepted();
        $this->runJob($id);
        $this->assertSame('completed', $workspace->fresh()->status);
        $this->assertSame([
            'photoIds' => ['m1', 'm2', 'm3'],
            'effect' => ['preset' => 'finish-triptych', 'referenceMediaIds' => ['m2', 'm3']],
            'clipMedia' => [],
            'assetCount' => 3,
            'scale' => '0.6666666666666666',
        ], $received);
        $this->assertSame([], $this->submits);
    }

    public function test_a_reel_generates_every_clip_and_reveal_frame_in_the_vertical_shape(): void
    {
        $user = $this->actor();
        // A reveal effect: the image model makes the first frame, the clip ends on the real photo.
        $reveal = StudioVideoEffectPreset::query()->get()
            ->first(fn (StudioVideoEffectPreset $preset) => ($preset->recipe['startFrame'] ?? 'photo') === 'generated')->slug;
        $id = $this->workspace($user, 'portrait', $reveal)->id;
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'reel'])->assertAccepted();
        $this->runJob($id);
        $workspace = StudioWorkspace::findOrFail($id);
        $this->assertSame('completed', $workspace->status, (string) $workspace->error);

        // Each of the three photos is first extended to a full-width vertical frame: the image model gets the
        // whole 3:2 photo and is asked for 9:16. Everything after that reaches the providers as 9:16.
        $fits = array_values(array_filter($this->submits, fn (array $payload) => ($payload['aspect_ratio'] ?? null) === '9:16'));
        $this->assertCount(3, $fits);
        $this->assertStringContainsString('full width', $fits[0]['prompt']);
        $whole = 0;
        foreach ($this->uploads as $bytes) {
            [$width, $height] = getimagesizefromstring($bytes);
            if (abs($width / $height - 3 / 2) < 0.01) {
                $whole++;

                continue;
            }
            $this->assertEqualsWithDelta(9 / 16, $width / $height, 0.01, "{$width}x{$height}");
        }
        $this->assertSame(3, $whole);
        $this->assertGreaterThanOrEqual(8, count($this->uploads));
    }

    public function test_a_wrong_extended_frame_is_made_again_and_a_plain_reel_photo_renders_full_width(): void
    {
        $user = $this->actor();
        $workspace = $this->workspace($user, 'portrait');
        $quote = app(VideoPricing::class)->quote($workspace);
        $this->assertSame(3, $quote['extendedPhotos']);
        $this->assertNotContains('Extended photo', array_column($quote['lines'], 'label'));
        config(['listing-studio.video_pricing.extended_photo_cents' => 50]);
        $this->assertContains(['label' => 'Extended photo', 'quantity' => 3, 'unitCents' => 50, 'cents' => 150], app(VideoPricing::class)->quote($workspace)['lines']);

        // The first extension comes back as a different picture (white instead of the dark photo): thrown away, made again.
        $this->frames = [$this->jpeg(768, 1344, 255)];
        $clipMedia = null;
        Process::fake(function (PendingProcess $process) use (&$clipMedia) {
            $arg = fn (string $name) => $process->command[array_search('--'.$name, $process->command, true) + 1];
            $clipMedia = json_decode(File::get($arg('props')), true)['clipMedia'];
            foreach ($clipMedia as $media) {
                $this->assertFileExists($arg('assets').'/'.substr($media['src'], 7));
            }
            File::put($arg('out'), 'fake-mp4');

            return Process::result(json_encode(['ok' => true, 'frames' => 300, 'width' => 1080, 'height' => 1920]));
        });
        $this->postJson("/api/studio/workspaces/{$workspace->id}/generate", ['version' => 1, 'requestId' => 'checked'])->assertAccepted();
        $this->runJob($workspace->id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($workspace->id)->status);

        $this->assertCount(4, array_filter($this->submits, fn (array $payload) => ($payload['aspect_ratio'] ?? null) === '9:16'));
        // The last photo has no effect and no link of its own: it shows its extended frame instead of a centre cut.
        $this->assertSame(['c1' => 'video', 'c2' => 'video', 'c3' => 'image'], array_map(fn (array $media) => $media['kind'], $clipMedia));
        $this->assertSame(0, app(VideoPricing::class)->quote($workspace->fresh())['extendedPhotos']);
    }

    public function test_a_photo_that_cannot_be_extended_well_is_cut_to_the_frame_instead(): void
    {
        $user = $this->actor();
        $workspace = $this->workspace($user, 'portrait');
        config(['studio_videos.fit.attempts' => 2]);
        $this->frames = [$this->jpeg(768, 1344, 255), $this->jpeg(768, 1344, 255), $this->jpeg(768, 1344, 255), $this->jpeg(768, 1344, 255)];
        $this->postJson("/api/studio/workspaces/{$workspace->id}/generate", ['version' => 1, 'requestId' => 'fallback'])->assertAccepted();
        $this->runJob($workspace->id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($workspace->id)->status);

        // All three photos fail once; the first fails again and is given up on, the other two extend on their second attempt.
        $this->assertCount(6, array_filter($this->submits, fn (array $payload) => ($payload['aspect_ratio'] ?? null) === '9:16'));
        $this->assertCount(2, File::files($this->root.'/frames/'.$workspace->id));
    }

    public function test_the_extended_frame_review_rejects_invented_objects_and_never_blocks_when_it_fails(): void
    {
        $photo = $this->jpeg(600, 400);
        $frame = $this->jpeg(768, 1344);
        config(['studio_videos.fit.review' => true, 'services.openai.api_key' => 'test-key']);
        $answer = fn (array $verdict) => ['choices' => [['message' => ['content' => json_encode($verdict)]]]];
        $this->mock(LlmClient::class, fn ($mock) => $mock->shouldReceive('chatCompletion')->times(4)->andReturn(
            $answer(['sameScene' => true, 'addedObjects' => [], 'seam' => false]),
            $answer(['sameScene' => true, 'addedObjects' => ['rug'], 'seam' => false]),
            $answer(['sameScene' => true, 'addedObjects' => [], 'seam' => true]),
            ['choices' => [['message' => ['content' => '']]]],
        ));
        $check = app(FitFrameCheck::class);
        $this->assertNull($check->problem($photo, $frame));
        $this->assertSame('something was added', $check->problem($photo, $frame));
        $this->assertSame('a seam shows', $check->problem($photo, $frame));
        $this->assertNull($check->problem($photo, $frame));
        // A changed photo is caught by the pixel check before any review is paid for.
        $this->assertSame('the photo was changed', $check->problem($photo, $this->jpeg(768, 1344, 255)));
    }

    public function test_a_reel_set_to_fill_the_frame_cuts_the_photo_instead_of_extending_it(): void
    {
        $user = $this->actor();
        $workspace = $this->workspace($user, 'portrait');
        $timeline = $workspace->config['timeline'];
        $this->assertSame('full', $timeline['framing']);
        $timeline['framing'] = 'fill';
        $this->patchJson("/api/studio/workspaces/{$workspace->id}", ['version' => $workspace->version, 'config' => ['timeline' => $timeline]])->assertOk();
        $this->postJson("/api/studio/workspaces/{$workspace->id}/generate", ['version' => StudioWorkspace::findOrFail($workspace->id)->version, 'requestId' => 'fill'])->assertAccepted();
        $this->runJob($workspace->id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($workspace->id)->status);

        $this->assertCount(2, $this->submits);
        foreach ($this->uploads as $bytes) {
            [$width, $height] = getimagesizefromstring($bytes);
            $this->assertEqualsWithDelta(9 / 16, $width / $height, 0.01);
        }
    }

    public function test_changing_the_video_shape_generates_new_clips_instead_of_reusing_the_old_shape(): void
    {
        $user = $this->actor();
        $id = $this->workspace($user)->id;
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'wide'])->assertAccepted();
        $this->runJob($id);
        $this->assertCount(2, $this->submits);
        foreach ($this->uploads as $bytes) {
            [$width, $height] = getimagesizefromstring($bytes);
            $this->assertEqualsWithDelta(16 / 9, $width / $height, 0.01);
        }

        $workspace = StudioWorkspace::findOrFail($id);
        $timeline = $workspace->config['timeline'];
        $timeline['format'] = 'portrait';
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => $workspace->version, 'config' => ['timeline' => $timeline]])->assertOk();
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => StudioWorkspace::findOrFail($id)->version, 'requestId' => 'tall'])->assertAccepted();
        $this->runJob($id);
        $this->assertSame('completed', StudioWorkspace::findOrFail($id)->status);
        $this->assertCount(7, $this->submits);
    }

    public function test_an_unconfirmed_submission_stops_instead_of_paying_twice(): void
    {
        $user = $this->actor();
        $id = $this->workspace($user)->id;
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'first'])->assertAccepted();
        $workspace = StudioWorkspace::findOrFail($id);
        $operation = $workspace->operation;
        $fingerprint = array_key_first(app(\App\Services\StudioVideo\ClipPlanner::class)->plan($workspace));
        $operation['providerState']['submitting-clip-'.$fingerprint] = true;
        $workspace->update(['operation' => $operation]);

        $this->runJob($id);
        $workspace->refresh();
        $this->assertSame('failed', $workspace->status);
        $this->assertStringContainsString('not confirmed', (string) $workspace->error);
        $this->assertCount(0, $this->submits);
    }
}
