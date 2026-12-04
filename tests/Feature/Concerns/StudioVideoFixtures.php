<?php

namespace Tests\Feature\Concerns;

use App\Jobs\ProcessStudioVideo;
use App\Models\StudioVideoEffectPreset;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\StudioVideo\EffectPresetDefinitions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/** Shared fakes for Studio Videos tests: fal queue, renderer process, a three-photo video project. */
trait StudioVideoFixtures
{
    protected string $root;

    protected array $submits = [];

    /** What the fake moderation endpoint answers for AI Motion text. */
    protected bool $flagMotion = false;

    protected function setUpStudioVideos(): void
    {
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

    protected function runJob(string $id): void
    {
        for ($i = 0; $i < 12; $i++) {
            $workspace = StudioWorkspace::findOrFail($id);
            if (! $workspace->isBusy()) {
                return;
            }
            app()->call([new ProcessStudioVideo($id, $workspace->operation['id']), 'handle']);
        }
    }

    protected function fakeFal(): void
    {
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'api.openai.com/v1/moderations')) {
                return Http::response(['results' => [['flagged' => $this->flagMotion]]]);
            }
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

    protected function fakeRenderer(): void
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

    protected function actor(): User
    {
        $user = User::factory()->create(['role' => 'admin', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($user);

        return $user;
    }

    protected function workspace(User $user): StudioWorkspace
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
