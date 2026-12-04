<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioVideo;
use App\Models\StudioVideoEffectPreset;
use App\Models\StudioVideoRender;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\StudioVideo\EffectPresetDefinitions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Create video: AI clips are generated once (checkpointed, reused), then every variant is rendered. */
class StudioVideoGenerationTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private array $submits = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        $this->root = storage_path('app/private/studio/videos-test-'.uniqid());
        $render = storage_path('app/private/studio/render-test-'.uniqid());
        File::ensureDirectoryExists($render.'/bundle');
        File::put($render.'/render.mjs', '// fake');
        config([
            'studio_uploads.disk' => 'public', 'studio_videos.enabled' => true, 'studio_videos.generation_enabled' => true,
            'filesystems.disks.studio_videos.root' => $this->root,
            'studio_videos.render.script' => $render.'/render.mjs', 'studio_videos.render.bundle' => $render.'/bundle',
            'services.fal.key' => 'test-key',
        ]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->root) && File::deleteDirectory($render));
        EffectPresetDefinitions::sync();
        $this->fakeFal();
        $this->fakeRenderer();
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

    private function runJob(string $id): void
    {
        for ($i = 0; $i < 12; $i++) {
            $workspace = StudioWorkspace::findOrFail($id);
            if (! $workspace->isBusy()) {
                return;
            }
            app()->call([new ProcessStudioVideo($id, $workspace->operation['id']), 'handle']);
        }
    }

    private function fakeFal(): void
    {
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'storage/upload/initiate')) {
                return Http::response(['upload_url' => 'https://upload.fal.test/put', 'file_url' => 'https://v3.fal.media/photo.jpg']);
            }
            if (str_starts_with($url, 'https://upload.fal.test')) {
                return Http::response('', 200);
            }
            if ($request->method() === 'POST' && str_starts_with($url, 'https://queue.fal.run/')) {
                $this->submits[] = $request->data();

                return Http::response(['request_id' => 'req-'.count($this->submits)]);
            }
            if (str_ends_with($url, '/status')) {
                return Http::response(['status' => 'COMPLETED']);
            }
            if (str_contains($url, '/requests/')) {
                return Http::response(['video' => ['url' => 'https://v3.fal.media/clip.mp4'], 'images' => [['url' => 'https://v3.fal.media/frame.jpg']]]);
            }
            if (str_starts_with($url, 'https://v3.fal.media/')) {
                return Http::response('fake-media-bytes', 200);
            }

            return Http::response('unexpected', 500);
        });
    }

    private function fakeRenderer(): void
    {
        Process::fake(function (PendingProcess $process) {
            $command = $process->command;
            $arg = fn (string $name) => $command[array_search('--'.$name, $command, true) + 1];
            File::put($arg('out'), 'fake-mp4');
            File::put($arg('poster-out'), 'fake-jpg');
            $props = json_decode(File::get($arg('props')), true);
            $this->assertNotEmpty($props['media']);

            return Process::result(json_encode(['ok' => true, 'frames' => 300, 'width' => 1920, 'height' => 1080]));
        });
    }

    private function actor(): User
    {
        $user = User::factory()->create(['role' => 'admin', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function workspace(User $user): StudioWorkspace
    {
        $media = [];
        foreach ([1, 2, 3] as $i) {
            $ref = "studio/uploads/100/{$user->id}/photo-{$i}.jpg";
            $image = imagecreatetruecolor(160, 90);
            ob_start();
            imagejpeg($image);
            Storage::disk('public')->put($ref, ob_get_clean());
            $media[] = ['id' => 'm'.$i, 'mediaRef' => $ref];
        }
        $motion = StudioVideoEffectPreset::query()->where('category', 'motion')->orderBy('sort_order')->value('slug');
        $timeline = [
            'format' => 'landscape', 'branding' => 'both', 'resolution' => '1080p',
            'variants' => [[
                'name' => 'Video 1',
                'clips' => [
                    ['id' => 'c1', 'mediaId' => 'm1', 'duration' => 3, 'effect' => ['preset' => $motion]],
                    ['id' => 'c2', 'mediaId' => 'm2', 'duration' => 3.5, 'linkedToNext' => true],
                    ['id' => 'c3', 'mediaId' => 'm3', 'duration' => 3.5],
                ],
                'transitions' => [['afterClipId' => 'c1', 'type' => 'dissolve', 'duration' => 0.6]],
                'text' => [['id' => 't1', 'content' => '12 Oak Lane', 'start' => 0, 'duration' => 2.5, 'style' => 'listing-intro', 'position' => 'center']],
                'audio' => null,
            ]],
        ];
        $id = $this->postJson('/api/studio/workspaces', ['name' => 'Listing video', 'presetId' => 'video-editor', 'media' => $media,
            'config' => ['ratio' => '16:9', 'duration' => 10, 'timeline' => $timeline]])->assertCreated()->json('data.id');

        return StudioWorkspace::findOrFail($id);
    }
}
