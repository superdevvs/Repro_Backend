<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioWorkspace;
use App\Models\AiReelJob;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\FalService;
use App\Services\Studio\ReelCompositionService;
use App\Services\Studio\WorkspaceClipReuse;
use App\Services\Studio\WorkspaceProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WorkspaceClipReuseFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027, 1, 2));
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        config(['studio_uploads.disk' => 'public', 'services.fal.test_mode' => false, 'services.fal.walkthrough_model' => 'kling-pinned']);
    }

    public function test_walkthrough_links_adjacent_photos_and_revises_only_the_two_affected_moves(): void
    {
        $workspace = $this->workspace();
        $this->assertSame('none', $workspace->config['transition']);
        $submitted = 0;
        $paths = [];
        $fal = $this->mock(FalService::class);
        $uploads = 0;
        $fal->shouldReceive('uploadImage')->times(9)->andReturnUsing(function () use (&$uploads) {
            return 'https://fixture.test/'.++$uploads.'.jpg';
        });
        $fal->shouldReceive('submitWalkthroughClip')->times(8)->andReturnUsing(function ($image, $tail, $prompt) use (&$submitted) {
            $start = $submitted + 1;
            $this->assertSame("https://fixture.test/{$start}.jpg", $image);
            if ($start === 6) {
                $this->assertNull($tail);
            } else {
                $this->assertSame('https://fixture.test/'.($start + 1).'.jpg', $tail);
                $this->assertStringContainsString('Keep solid walls solid', $prompt);
                $this->assertStringContainsString('turn alongside it', $prompt);
            }

            return 'request-'.++$submitted;
        });
        $fal->shouldReceive('modelStatus')->times(8)->andReturn('COMPLETED');
        $fal->shouldReceive('modelVideoResult')->times(8)->andReturnUsing(function ($model, $request) use (&$paths) {
            $path = tempnam(sys_get_temp_dir(), 'original-scene-');
            file_put_contents($path, 'original-motion-'.$request);
            $paths[] = $path;

            return $path;
        });
        $assemblies = [];
        $this->mock(ReelCompositionService::class)->shouldReceive('compose')->times(3)->andReturnUsing(function ($clips, $output, $directory, $config) use (&$assemblies) {
            $assemblies[] = ['clips' => array_map('file_get_contents', $clips), 'config' => $config];
            file_put_contents($output, 'rendered-fixture');

            return ['resolution' => $config['resolution'] ?? '1080p', 'width' => 1080, 'height' => 1920, 'hasAudio' => false];
        });
        try {
            $this->generate($workspace);
            $this->assertSame(6, $submitted);
            $this->getJson('/api/studio/workspaces/'.$workspace->id)->assertOk()
                ->assertJsonPath('data.outputs.0.resolution', '1080p')->assertJsonPath('data.outputs.0.hasAudio', false);
            $firstJob = AiReelJob::findOrFail($workspace->outputs[0]['reelJobId']);
            $this->assertCount(6, data_get($firstJob->workflow_config, '_studioRuntime.localClips'));
            foreach (data_get($firstJob->workflow_config, '_studioRuntime.localClips') as $path) {
                Storage::disk('local')->assertExists($path);
            }

            $this->patchJson('/api/studio/workspaces/'.$workspace->id, ['config' => ['duration' => 45, 'resolution' => '720p', 'audio' => ['original' => true], 'transition' => 'fade', 'text' => ['style' => 'graphic', 'title' => 'New property title']]])->assertOk();
            $this->generate($workspace);
            $this->assertSame(6, $submitted, 'Finishing changes must not submit any motion generation.');
            $this->assertSame($assemblies[0]['clips'], $assemblies[1]['clips']);
            $this->assertSame(45, $assemblies[1]['config']['duration']);
            $this->assertSame('fade', $assemblies[1]['config']['transition']);
            $this->assertSame('720p', $assemblies[1]['config']['resolution']);
            $this->assertTrue($assemblies[1]['config']['audio']['original']);
            $this->getJson('/api/studio/workspaces/'.$workspace->id)->assertOk()
                ->assertJsonPath('data.outputs.0.resolution', '1080p')->assertJsonPath('data.outputs.1.resolution', '720p')
                ->assertJsonPath('data.outputs.1.hasAudio', false);
            $this->get('/api/studio/workspaces/'.$workspace->id.'/outputs/'.$workspace->outputs[1]['id'].'/download')->assertOk();

            $prepared = $workspace->prepared_frames;
            $prepared[3]['path'] = "studio/workspaces/{$workspace->id}/scene4-v2.jpg";
            $prepared[3]['url'] = Storage::disk('public')->url($prepared[3]['path']);
            $prepared[3]['version'] = 2;
            Storage::disk('public')->put($prepared[3]['path'], $this->image());
            $workspace->update(['prepared_frames' => $prepared, 'operation' => null, 'status' => 'ready']);
            $this->generate($workspace);
            $this->assertSame(8, $submitted);
            $this->assertSame([2, 3], array_keys(array_diff_assoc($assemblies[1]['clips'], $assemblies[2]['clips'])));
            $this->assertCount(3, $workspace->outputs);
            $this->assertSame($workspace->outputs[2]['reelJobId'], $workspace->history[2]['reelJobId']);
            $this->getJson('/api/studio/workspaces/'.$workspace->id)->assertOk()->assertJsonMissingPath('data.outputs.0.reelJobId');
        } finally {
            foreach ($paths as $path) {
                @unlink($path);
            }
        }
    }

    public function test_a_long_walkthrough_resumes_pending_requests_and_finishes_once_across_batches(): void
    {
        Http::preventStrayRequests();
        $workspace = $this->workspace(25);
        $endpoint = '/api/studio/workspaces/'.$workspace->id;
        $submitted = [];
        $interrupt = true;
        $fal = $this->mock(FalService::class);
        $fal->shouldReceive('uploadImage')->andReturn('https://fixture.test/photo.jpg');
        $fal->shouldReceive('submitWalkthroughClip')->times(25)->andReturnUsing(function ($image, $tail) use (&$submitted) {
            $index = count($submitted);
            $this->assertSame($index === 24, $tail === null, 'Batch boundaries must still use the next photo.');

            return $submitted[] = 'request-'.$index;
        });
        $fal->shouldReceive('modelStatus')->andReturnUsing(function () use (&$interrupt) {
            if ($interrupt) {
                $interrupt = false;
                throw new \RuntimeException('Interrupted first status poll');
            }

            return 'COMPLETED';
        });
        $fal->shouldReceive('modelVideoResult')->times(25)->andReturnUsing(function ($model, $request) {
            $path = 'provider-fixtures/'.$request.'.mp4';
            Storage::disk('local')->put($path, $request);

            return Storage::disk('local')->path($path);
        });
        $this->mock(ReelCompositionService::class)->shouldReceive('compose')->once()->andReturnUsing(function ($clips, $output, $directory, $config) use (&$submitted) {
            $this->assertSame($submitted, array_map('file_get_contents', $clips));
            $this->assertSame(125, $config['duration']);
            file_put_contents($output, 'rendered-fixture');

            return ['durationSeconds' => 125, 'hasAudio' => false];
        });

        $this->postJson($endpoint.'/generate')->assertAccepted();
        $worker = Queue::pushed(ProcessStudioWorkspace::class)->sole();
        try {
            $worker->handle(app(WorkspaceProcessor::class));
            $this->fail('Expected the simulated provider interruption.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Interrupted first status poll', $error->getMessage());
        }
        $job = AiReelJob::sole();
        $this->assertCount(6, $submitted);
        $this->assertSame($submitted, data_get($job->workflow_config, '_studioRuntime.requests'));

        // Replaying the interrupted worker must poll the six saved requests without paying for them twice.
        foreach ([6, 12, 18, 24, 25] as $pass => $count) {
            Queue::assertPushed(ProcessStudioWorkspace::class, $pass + 1);
            $next = Queue::pushed(ProcessStudioWorkspace::class)->last();
            $this->assertSame($worker->operationId, $next->operationId);
            $next->handle(app(WorkspaceProcessor::class));
            $workspace->refresh();
            $job->refresh();
            $this->assertSame($job->id, $workspace->operation['reelJobId']);
            $this->assertCount($count, $submitted);
            $cached = data_get($job->workflow_config, '_studioRuntime.localClips');
            $this->assertCount($count, $cached);
            Storage::disk('local')->assertExists($cached);
            $this->getJson($endpoint)->assertOk()->assertJsonPath('data.status', 'generating')
                ->assertJsonPath('data.generation.total', 25)->assertJsonPath('data.generation.completed', $count);
            if ($count < 25) {
                $this->assertSame(AiReelJob::STATUS_PROCESSING, $job->status);
            }
        }
        // Rendering receives its own worker budget after all clips are durable.
        Queue::assertPushed(ProcessStudioWorkspace::class, 6);
        $assembly = Queue::pushed(ProcessStudioWorkspace::class)->last();
        $this->assertSame($worker->operationId, $assembly->operationId);
        $assembly->handle(app(WorkspaceProcessor::class));
        $this->assertSame(AiReelJob::STATUS_COMPLETED, $job->refresh()->status);
        $this->assertSame('completed', $workspace->refresh()->status);
        $this->assertSame(1, AiReelJob::count());
        $this->assertCount(1, $workspace->outputs);
        Queue::assertPushed(ProcessStudioWorkspace::class, 6);
        Http::assertNothingSent();
    }

    public function test_reuse_rejects_other_workspaces_owners_and_missing_cached_files(): void
    {
        $workspace = $this->workspace();
        $refs = array_column($workspace->prepared_frames, 'path');
        $config = array_merge($workspace->config, ['presetId' => 'walkthrough', 'studioWorkspaceId' => $workspace->id]);
        $fingerprints = WorkspaceClipReuse::fingerprints($refs, $config);
        $path = "studio/workspaces/{$workspace->id}/clips/{$fingerprints[0]}.mp4";
        Storage::disk('local')->put($path, 'original-motion');
        $config['_studioRuntime'] = ['fingerprints' => $fingerprints, 'localClips' => [$path]];
        $job = AiReelJob::create(['user_id' => $workspace->created_by, 'provider' => 'fal', 'selected_file_ids' => [], 'source_media_refs' => [], 'status' => 'completed', 'workflow_config' => $config]);
        $workspace->update(['outputs' => [['reelJobId' => $job->id]]]);
        $reuse = app(WorkspaceClipReuse::class);
        $this->assertSame([$path], $reuse->seed($workspace, $refs, $config)['localClips']);
        $forged = AiReelJob::create(['user_id' => $workspace->created_by, 'provider' => 'fal', 'selected_file_ids' => [], 'source_media_refs' => [], 'status' => 'completed', 'workflow_config' => $config]);
        $this->assertNull($reuse->localPath($forged, 0), 'Copied runtime config is insufficient without a server-owned workspace/job association.');

        $otherConfig = $config;
        $otherConfig['studioWorkspaceId'] = (string) Str::uuid();
        $job->update(['workflow_config' => $otherConfig]);
        $this->assertSame([], $reuse->seed($workspace, $refs, $config)['localClips']);
        $job->update(['workflow_config' => $config, 'user_id' => User::factory()->create()->id]);
        $this->assertSame([], $reuse->seed($workspace, $refs, $config)['localClips']);
        $job->update(['user_id' => $workspace->created_by]);
        Storage::disk('local')->delete($path);
        $this->assertSame([], $reuse->seed($workspace, $refs, $config)['localClips']);
    }

    private function generate(StudioWorkspace $workspace): void
    {
        $this->postJson('/api/studio/workspaces/'.$workspace->id.'/generate')->assertAccepted();
        $workspace->refresh();
        (new ProcessStudioWorkspace($workspace->id, $workspace->operation['id']))->handle(app(WorkspaceProcessor::class));
        $workspace->refresh();
        $this->assertSame('completed', $workspace->status);
    }

    private function workspace(int $count = 6): StudioWorkspace
    {
        $user = User::factory()->create(['role' => 'admin', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($user);
        $media = $frames = [];
        for ($i = 0; $i < $count; $i++) {
            $ref = "studio/uploads/100/{$user->id}/source{$i}.jpg";
            Storage::disk('public')->put($ref, $this->image());
            $media[] = ['id' => 'm'.$i, 'mediaRef' => $ref];
            $frames[] = ['mediaId' => 'm'.$i, 'method' => 'fit', 'duration' => 5];
        }
        $response = $this->postJson('/api/studio/workspaces', ['name' => 'Walkthrough', 'presetId' => 'walkthrough', 'media' => $media, 'config' => ['frames' => $frames, 'duration' => $count * 5]])->assertCreated();
        $workspace = StudioWorkspace::findOrFail($response->json('data.id'));
        $prepared = [];
        foreach ($frames as $i => $frame) {
            $path = "studio/workspaces/{$workspace->id}/prepared{$i}.jpg";
            Storage::disk('public')->put($path, $this->image());
            $prepared[] = array_merge($frame, ['path' => $path, 'url' => Storage::disk('public')->url($path), 'status' => 'completed', 'ratio' => '9:16', 'version' => 1]);
        }
        $workspace->update(['prepared_frames' => $prepared, 'status' => 'ready']);

        return $workspace;
    }

    private function image(): string
    {
        $image = imagecreatetruecolor(16, 16);
        ob_start();
        imagejpeg($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
