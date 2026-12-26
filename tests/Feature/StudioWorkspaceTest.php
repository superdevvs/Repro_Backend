<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioWorkspace;
use App\Models\AiReelJob;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\FalService;
use App\Services\Studio\WorkspaceProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StudioWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        config(['studio_uploads.disk' => 'public']);
        $this->mock(\App\Services\Studio\WorkspaceAutoenhance::class)->shouldReceive('run')->andReturnUsing(fn ($w, $op, $item, $bytes, $service) => $bytes)->byDefault();
    }

    public function test_upload_sources_are_canonical_and_create_is_idempotent(): void
    {
        $user = $this->actor();
        $payload = $this->payload($user);
        $payload['requestId'] = 'one-create';
        $payload['media'][0]['url'] = 'http://127.0.0.1/private';
        $first = $this->postJson('/api/studio/workspaces', $payload)->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.config.transition', 'none');
        $this->assertStringNotContainsString('127.0.0.1', $first->json('data.media.0.url'));
        $this->postJson('/api/studio/workspaces', ['requestId' => 'one-create'])->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, StudioWorkspace::count());
        Queue::assertNothingPushed();
    }

    public function test_cross_account_and_traversal_sources_are_rejected(): void
    {
        $user = $this->actor();
        $payload = $this->payload($user);
        $payload['media'][0]['mediaRef'] = 'studio/uploads/100/999/photo.jpg';
        $this->postJson('/api/studio/workspaces', $payload)->assertForbidden();
        $payload['media'][0]['mediaRef'] = "studio/uploads/100/{$user->id}/../secret.jpg";
        $this->postJson('/api/studio/workspaces', $payload)->assertForbidden();
        unset($payload['media'][0]['mediaRef']);
        $payload['media'][0]['url'] = 'https://example.com/source.jpg';
        $this->postJson('/api/studio/workspaces', $payload)->assertForbidden();
        $this->assertSame(0, StudioWorkspace::count());
    }

    public function test_blank_optional_strings_survive_http_create_patch_and_legacy_reads_as_strings(): void
    {
        $user = $this->actor();
        $payload = $this->payload($user);
        $payload['config'] = [
            'prompt' => '', 'text' => ['title' => '', 'subtitle' => ''],
            'frames' => [['mediaId' => 'm1', 'method' => 'fit', 'prompt' => '']],
        ];
        // Use the full HTTP middleware stack, including ConvertEmptyStringsToNull.
        $response = $this->postJson('/api/studio/workspaces', $payload)->assertCreated();
        foreach (['prompt', 'text.title', 'text.subtitle', 'frames.0.prompt'] as $field) {
            $response->assertJsonPath('data.config.'.$field, '');
        }
        $record = StudioWorkspace::findOrFail($response->json('data.id'));
        $this->assertSame('', data_get($record->config, 'text.title'));
        $this->assertSame('', data_get($record->config, 'frames.0.prompt'));

        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => [
            'prompt' => null, 'text' => ['title' => '123 Test Street', 'subtitle' => null],
            'frames' => [['mediaId' => 'm1', 'method' => 'fit', 'prompt' => null]],
        ]])->assertOk()->assertJsonPath('data.config.prompt', '')
            ->assertJsonPath('data.config.text.title', '123 Test Street')
            ->assertJsonPath('data.config.text.subtitle', '')
            ->assertJsonPath('data.config.frames.0.prompt', '');
        $this->assertSame('', data_get($record->fresh()->config, 'text.subtitle'));

        $legacy = $record->fresh()->config;
        $legacy['prompt'] = $legacy['text']['title'] = $legacy['text']['subtitle'] = $legacy['frames'][0]['prompt'] = null;
        $record->update(['config' => $legacy]);
        $read = $this->getJson('/api/studio/workspaces/'.$record->id)->assertOk();
        foreach (['prompt', 'text.title', 'text.subtitle', 'frames.0.prompt'] as $field) {
            $read->assertJsonPath('data.config.'.$field, '');
        }
        $this->getJson('/api/studio/workspaces')->assertOk()->assertJsonPath('data.0.config.text.title', '');
        Queue::assertNothingPushed();
    }

    public function test_uploaded_raw_preview_is_authorized_cached_and_used_by_new_and_existing_workspaces(): void
    {
        config(['studio.client_access_enabled' => true]);
        $user = $this->actor('client');
        $upload = $this->post('/api/studio/workspaces/sources/uploads', [
            'workflow' => 'photo-enhancement',
            'files' => [\Illuminate\Http\UploadedFile::fake()->create('room.nef', 10, 'application/octet-stream')],
        ])->assertCreated()->assertJsonPath('data.accepted.0.mediaType', 'raw');
        $media = $upload->json('data.accepted.0');
        $url = $media['previewUrl'];
        $this->assertStringContainsString('/api/studio/workspaces/sources/uploads/preview?mediaRef=', $url);
        $this->partialMock(\App\Services\RawThumbnailService::class)->shouldReceive('extractFullSizeJpeg')->once()->andReturnUsing(function () {
            $path = tempnam(sys_get_temp_dir(), 'raw-preview-test-');
            file_put_contents($path, $this->image(70, 120, 180));

            return $path;
        });
        $this->mock(FalService::class)->shouldNotReceive('submitModel');
        $first = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($first->getContent())[2]);
        $this->get($url)->assertOk()->assertContent($first->getContent());
        $this->assertCount(1, Storage::disk('local')->allFiles("studio/previews/100/{$user->id}"));

        $created = $this->postJson('/api/studio/workspaces', [
            'name' => 'RAW upload', 'presetId' => 'full-shoot',
            'media' => [['id' => 'raw1', 'mediaRef' => $media['mediaRef']]],
        ])->assertCreated()->assertJsonPath('data.media.0.url', $url)->assertJsonPath('data.media.0.thumbnailUrl', $url);
        $record = StudioWorkspace::findOrFail($created->json('data.id'));
        $this->assertSame($url, $record->media[0]['url']);
        $legacy = $record->media;
        $legacy[0]['url'] = $legacy[0]['thumbnailUrl'] = 'https://example.test/old-original.nef';
        $record->update(['media' => $legacy]);
        $this->getJson('/api/studio/workspaces/'.$record->id)->assertOk()->assertJsonPath('data.media.0.url', $url);
        $this->getJson('/api/studio/workspaces')->assertOk()->assertJsonPath('data.0.media.0.thumbnailUrl', $url);

        $this->actor('client');
        $this->get($url)->assertForbidden();
        Sanctum::actingAs($user);
        $this->get('/api/studio/workspaces/sources/uploads/preview?'.http_build_query(['mediaRef' => "studio/uploads/100/{$user->id}/../other.nef"]))->assertForbidden();
        Storage::disk('public')->delete($media['mediaRef']);
        $this->get($url)->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_failed_raw_conversion_is_not_cached_and_can_be_retried(): void
    {
        $user = $this->actor();
        $ref = "studio/uploads/100/{$user->id}/room.cr2";
        Storage::disk('public')->put($ref, 'mock raw bytes');
        $url = '/api/studio/workspaces/sources/uploads/preview?'.http_build_query(['mediaRef' => $ref]);
        $attempt = 0;
        $this->partialMock(\App\Services\RawThumbnailService::class)->shouldReceive('extractFullSizeJpeg')->twice()->andReturnUsing(function () use (&$attempt) {
            if (++$attempt === 1) {
                return null;
            }
            $path = tempnam(sys_get_temp_dir(), 'raw-preview-test-');
            file_put_contents($path, $this->image(100, 100, 100));

            return $path;
        });
        $unavailable = $this->getJson($url)->assertUnprocessable()
            ->assertJsonPath('message', 'This RAW image has no supported browser preview.')
            ->assertJsonPath('code', 'raw_preview_unavailable');
        $this->assertTrue(\Illuminate\Support\Str::isUuid($unavailable->json('request_id')));
        $this->assertCount(0, Storage::disk('local')->allFiles('studio/previews'));
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        Queue::assertNothingPushed();
    }

    public function test_workspace_reads_are_isolated_by_team_and_owner(): void
    {
        $user = $this->actor('editor');
        $record = $this->create($user);
        $other = $this->actor('editor');
        $this->getJson('/api/studio/workspaces/'.$record->id)->assertForbidden();
        $this->getJson('/api/studio/workspaces')->assertOk()->assertJsonCount(0, 'data');
        $this->actor('admin', 200);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['name' => 'Overwrite'])->assertForbidden();
    }

    public function test_patch_replaces_frame_array_and_rejects_stale_versions(): void
    {
        $user = $this->actor();
        $record = $this->create($user, 2);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['version' => 1, 'config' => ['frames' => [['mediaId' => 'm1', 'method' => 'crop', 'duration' => 5]]]])->assertOk()->assertJsonCount(1, 'data.config.frames')->assertJsonPath('data.version', 2);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['version' => 1, 'name' => 'Stale'])->assertConflict();
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['frames' => []]])->assertOk()->assertJsonCount(0, 'data.config.frames');
    }

    public function test_operation_receipt_correlates_accepted_and_replayed_requests_without_provider_state(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        $record = $this->create($this->actor(), 2, 'walkthrough');
        $endpoint = '/api/studio/workspaces/'.$record->id;
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.operationReceipt', null);
        $requestId = 'native-prepare-exact-request';
        $accepted = $this->postJson($endpoint.'/prepare', [], ['Idempotency-Key' => $requestId])->assertAccepted();
        $operation = $record->fresh()->operation;
        $receipt = ['id' => $operation['id'], 'type' => 'prepare', 'requestId' => $requestId, 'startedAt' => $operation['startedAt']];
        $this->assertSame($receipt, $accepted->json('data.operationReceipt'));
        $operation['providerState'] = ['private-checkpoint' => 'not-for-clients'];
        $operation['requests'] = ['m1' => 'private-provider-request'];
        $record->update(['operation' => $operation]);
        $read = $this->getJson($endpoint)->assertOk();
        $this->assertSame($receipt, $read->json('data.operationReceipt'));
        $this->assertArrayNotHasKey('operation', $read->json('data'));
        $this->assertStringNotContainsString('not-for-clients', $read->getContent());
        $this->assertStringNotContainsString('private-provider-request', $read->getContent());
        $replay = $this->postJson($endpoint.'/prepare', [], ['Idempotency-Key' => $requestId])->assertAccepted();
        $this->assertSame($receipt, $replay->json('data.operationReceipt'));
        $this->getJson('/api/studio/workspaces')->assertOk()->assertJsonPath('data.0.operationReceipt', $receipt);
        Queue::assertPushed(ProcessStudioWorkspace::class, 1);
    }

    public function test_generation_requires_all_video_frames_and_deduplicates_preparation(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        $user = $this->actor();
        $record = $this->create($user, 2, 'walkthrough');
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertUnprocessable();
        $this->postJson('/api/studio/workspaces/'.$record->id.'/prepare')->assertAccepted()->assertJsonPath('data.status', 'preparing');
        $this->postJson('/api/studio/workspaces/'.$record->id.'/prepare')->assertAccepted();
        Queue::assertPushed(ProcessStudioWorkspace::class, 1);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['name' => 'Busy'])->assertConflict();
        $this->postJson('/api/studio/workspaces/'.$record->id.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $this->assertSame([], $record->fresh()->prepared_frames ?? []);
    }

    public function test_real_local_crop_produces_target_ratio_without_provider_call(): void
    {
        $user = $this->actor();
        $record = $this->create($user);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['ratio' => '1:1', 'frames' => [['mediaId' => 'm1', 'method' => 'crop']]]])->assertOk();
        $this->postJson('/api/studio/workspaces/'.$record->id.'/prepare')->assertAccepted();
        $this->mock(FalService::class)->shouldNotReceive('submitModel');
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $record->refresh();
        $frame = $record->prepared_frames[0];
        $this->assertSame('ready', $record->status);
        $size = getimagesizefromstring(Storage::disk('public')->get($frame['path']));
        $this->assertSame($size[0], $size[1]);
        $this->assertSame('completed', $frame['status']);
        $this->assertSame('m1', $frame['mediaId']);
        $this->assertFalse(UserActivityLog::where('event_type', UserActivityLog::STUDIO_RENDER_COMPLETED)->exists());
    }

    public function test_subset_generation_and_region_revision_keep_per_asset_versions(): void
    {
        $user = $this->actor();
        $record = $this->create($user, 2);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['frames' => [['mediaId' => 'm2', 'method' => 'fit']]]])->assertOk();
        $fal = $this->mock(FalService::class);
        $fal->shouldReceive('submitImageEditFromBuffer')->once()->andReturn(['request_id' => 'provider-1']);
        $fal->shouldReceive('imageEditStatus')->once()->andReturn(['status' => 'completed']);
        $fal->shouldReceive('imageEditResult')->once()->andReturn(['edited_image_url' => 'data:image/jpeg;base64,'.base64_encode($this->image(0, 0, 255))]);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertAccepted();
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $record->refresh();
        $this->assertCount(1, $record->outputs);
        $this->assertSame('m2', $record->outputs[0]['mediaId']);
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $event = UserActivityLog::where('event_type', UserActivityLog::STUDIO_RENDER_COMPLETED)->sole();
        $this->assertSame($user->id, $event->user_id);
        $this->assertSame(['workspace_id' => $record->id, 'output_kind' => 'image'], $event->metadata);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/revisions', ['mediaId' => 'm2', 'prompt' => 'Fix the wall', 'region' => ['x' => 0.25, 'y' => 0.25, 'width' => 0.5, 'height' => 0.5]])->assertAccepted();
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $record->refresh();
        $this->assertCount(2, $record->outputs);
        $this->assertSame(2, $record->outputs[1]['version']);
        $this->assertSame('m2', $record->history[1]['payload']['mediaId']);
    }

    public function test_invalid_region_and_unknown_frames_do_not_enqueue_work(): void
    {
        $user = $this->actor();
        $record = $this->create($user);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/revisions', ['mediaId' => 'm1', 'prompt' => 'Fix', 'region' => ['x' => 0.9, 'y' => 0.1, 'width' => 0.5, 'height' => 0.5]])->assertUnprocessable();
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['frames' => [['mediaId' => 'other', 'method' => 'crop']]]])->assertUnprocessable();
        Queue::assertNothingPushed();
    }

    public function test_a_walkthrough_prepares_and_queues_all_52_selected_photos_from_a_larger_library(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        $record = $this->create($this->actor(), 53, 'walkthrough');
        $endpoint = '/api/studio/workspaces/'.$record->id;
        $frames = array_map(fn ($i) => ['mediaId' => 'm'.$i, 'method' => 'crop', 'duration' => 5], range(2, 53));
        $this->patchJson($endpoint, ['config' => ['frames' => $frames, 'duration' => 260]])->assertOk();
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.capabilities.video.maxFrames', 300)
            ->assertJsonPath('data.capabilities.video.durationSeconds.max', 1500)
            ->assertJsonCount(53, 'data.media')->assertJsonPath('data.config.duration', 260)
            ->assertJsonPath('data.config.frames.*.mediaId', array_column($frames, 'mediaId'));

        $this->mock(FalService::class)->shouldNotReceive('submitModel');
        $this->postJson($endpoint.'/prepare')->assertAccepted()->assertJsonPath('data.status', 'preparing');
        $operationId = $record->refresh()->operation['id'];
        $batches = array_chunk($frames, 6);
        foreach ($batches as $index => $batch) {
            Queue::assertPushed(ProcessStudioWorkspace::class, $index + 1);
            $worker = Queue::pushed(ProcessStudioWorkspace::class)->last();
            $this->assertSame($record->id, $worker->workspaceId);
            $this->assertSame($operationId, $worker->operationId);
            $worker->handle(app(WorkspaceProcessor::class));
            $record->refresh();
            $this->assertCount($index * 6 + count($batch), $record->prepared_frames);
            if ($index < count($batches) - 1) {
                $this->assertSame('preparing', $record->status);
            }
        }
        $this->assertSame('ready', $record->status);
        $this->assertSame(array_column($frames, 'mediaId'), array_column($record->prepared_frames, 'mediaId'));
        $this->postJson($endpoint.'/generate')->assertAccepted()->assertJsonPath('data.status', 'generating');
        Queue::assertPushed(ProcessStudioWorkspace::class, count($batches) + 1);
    }

    public function test_a_legacy_reel_without_frame_ids_uses_the_full_300_photo_library(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        $payload = $this->payload($this->actor(), 300);
        $payload['presetId'] = 'property-reel';
        $payload['config'] = ['duration' => 1500];
        $created = $this->postJson('/api/studio/workspaces', $payload)->assertCreated()
            ->assertJsonCount(300, 'data.media')->assertJsonPath('data.config.duration', 1500)
            ->assertJsonCount(0, 'data.config.frames');
        $record = StudioWorkspace::findOrFail($created->json('data.id'));
        $endpoint = '/api/studio/workspaces/'.$record->id;
        $this->assertSame(array_column($payload['media'], 'id'), $record->reelFrameIds());
        $this->postJson($endpoint.'/prepare')->assertAccepted();
        // Simulate local preparation and prove the final source is required before generation.
        $prepared = array_map(fn ($id) => ['mediaId' => $id, 'method' => 'fit', 'status' => 'completed', 'url' => '/prepared.jpg'], $record->reelFrameIds());
        $record->refresh()->update(['prepared_frames' => array_slice($prepared, 0, -1), 'status' => 'ready']);
        $this->postJson($endpoint.'/generate')->assertUnprocessable();
        $record->update(['prepared_frames' => $prepared]);
        $this->postJson($endpoint.'/generate')->assertAccepted()->assertJsonPath('data.status', 'generating');
        Queue::assertPushed(ProcessStudioWorkspace::class, 2);
    }

    public function test_oversized_reel_inputs_fail_before_work_is_queued(): void
    {
        $user = $this->actor();
        $payload = $this->payload($user);
        $payload['presetId'] = 'walkthrough';
        $payload['media'] = array_map(fn ($i) => ['id' => 'm'.$i, 'mediaRef' => "studio/uploads/100/{$user->id}/photo-{$i}.jpg"], range(1, 301));
        $this->postJson('/api/studio/workspaces', $payload)->assertUnprocessable()->assertJsonValidationErrors('media');
        $this->assertSame(0, StudioWorkspace::count());

        $record = $this->create($user, 1, 'social-teaser');
        $endpoint = '/api/studio/workspaces/'.$record->id;
        $frames = array_map(fn ($item) => ['mediaId' => $item['id'], 'method' => 'fit'], $payload['media']);
        $this->patchJson($endpoint, ['config' => ['frames' => $frames, 'duration' => 1501]])
            ->assertUnprocessable()->assertJsonValidationErrors(['config.frames', 'config.duration']);
        $this->assertSame(1, $record->fresh()->version);
        $this->assertNull($record->fresh()->operation);
        Queue::assertNothingPushed();
    }

    public function test_six_selected_frames_from_a_52_photo_library_prepare_and_generate(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        $user = $this->actor();
        $record = $this->create($user, 52, 'walkthrough');
        $frames = array_map(fn ($i) => ['mediaId' => 'm'.$i, 'method' => 'crop', 'duration' => 5], range(1, 6));
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['frames' => $frames]])->assertOk();
        $this->postJson('/api/studio/workspaces/'.$record->id.'/prepare')->assertAccepted();
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $record->refresh();
        $this->assertCount(6, $record->prepared_frames);
        $this->assertCount(52, $record->media);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertAccepted()->assertJsonPath('data.status', 'generating');
        $operation = $record->fresh()->operation;
        $render = AiReelJob::create([
            'user_id' => $user->id, 'provider' => 'fal', 'selected_file_ids' => [],
            'workflow_config' => ['studioWorkspaceId' => $record->id],
            'status' => AiReelJob::STATUS_COMPLETED,
            'outputs' => ['16:9' => ['url' => 'https://fixture.invalid/render.mp4']],
        ]);
        $outputId = $operation['id'].'-16:9';
        // A worker may restart after saving the output but before committing completion.
        $record->update(['operation' => $operation + ['reelJobId' => $render->id],
            'outputs' => [['id' => $outputId, 'kind' => 'video', 'status' => 'completed', 'version' => 1]]]);
        $worker = new ProcessStudioWorkspace($record->id, $operation['id']);
        $worker->handle(app(WorkspaceProcessor::class));
        $worker->handle(app(WorkspaceProcessor::class));
        $record->refresh();
        $this->assertSame('completed', $record->status);
        $this->assertSame([$outputId], array_column($record->outputs, 'id'));
        $event = UserActivityLog::where('event_type', UserActivityLog::STUDIO_RENDER_COMPLETED)->sole();
        $this->assertSame($user->id, $event->user_id);
        $this->assertSame(['workspace_id' => $record->id, 'output_kind' => 'video'], $event->metadata);
    }

    public function test_failed_job_is_visible_and_retry_reuses_provider_checkpoints(): void
    {
        $user = $this->actor();
        $record = $this->create($user);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate', ['requestId' => 'same-generation'])->assertAccepted();
        $record->refresh();
        $id = $record->operation['id'];
        $operation = $record->operation;
        $operation['requests'] = ['m1' => 'existing-provider-request'];
        $record->update(['operation' => $operation]);
        (new ProcessStudioWorkspace($record->id, $id))->failed(new \RuntimeException('provider unavailable'));
        $this->getJson('/api/studio/workspaces/'.$record->id)->assertOk()->assertJsonPath('data.status', 'failed');
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate', ['requestId' => 'same-generation'])->assertAccepted();
        $this->assertSame($id, $record->fresh()->operation['id']);
        $this->assertSame('existing-provider-request', $record->fresh()->operation['requests']['m1']);
    }

    public function test_terminal_provider_failure_is_replaced_without_repeating_completed_subset_outputs(): void
    {
        $user = $this->actor();
        $record = $this->create($user, 12, 'twilight');
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['frames' => [['mediaId' => 'm2', 'method' => 'fit'], ['mediaId' => 'm3', 'method' => 'fit']]]])->assertOk();
        $fal = $this->mock(FalService::class);
        $fal->shouldReceive('submitModel')->with('fal-ai/nano-banana-pro/edit', \Mockery::type('array'))->times(3)->andReturn('done', 'failed', 'replacement');
        $fal->shouldReceive('modelStatus')->with('fal-ai/nano-banana-pro/edit', 'done')->once()->andReturn('COMPLETED');
        $fal->shouldReceive('modelStatus')->with('fal-ai/nano-banana-pro/edit', 'failed')->once()->andReturn('FAILED');
        $fal->shouldReceive('modelStatus')->with('fal-ai/nano-banana-pro/edit', 'replacement')->once()->andReturn('COMPLETED');
        $fal->shouldReceive('modelImageResult')->twice()->andReturn('data:image/jpeg;base64,'.base64_encode($this->image(0, 255, 0)));
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertAccepted();
        $record->refresh();
        $job = (new ProcessStudioWorkspace($record->id, $record->operation['id']))->withFakeQueueInteractions();
        $job->handle(app(WorkspaceProcessor::class));
        $job->assertFailedWith(\App\Exceptions\StudioProviderException::class);
        $record->refresh();
        $this->assertSame('failed', $record->status);
        $this->assertArrayNotHasKey('m3', $record->operation['requests']);
        $this->assertSame(['m2'], $record->operation['completed']);
        $savedOutput = $record->outputs[0];
        // A terminal rejection requires an explicit retry; the completed subset is reused.
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertAccepted();
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $record->refresh();
        $this->assertSame('completed', $record->status);
        $this->assertCount(2, $record->outputs);
        $this->assertSame(['m2', 'm3'], array_column($record->outputs, 'mediaId'));
        $this->assertSame($savedOutput, $record->outputs[0]);
    }

    public function test_clients_cannot_edit_raw_unreleased_or_unpaid_shoot_media(): void
    {
        config(['studio.client_access_enabled' => true]);
        $user = $this->actor('client');
        $shoot = Shoot::factory()->create(['client_id' => $user->id, 'payment_status' => 'unpaid', 'total_quote' => 100]);
        $file = ShootFile::create(['shoot_id' => $shoot->id, 'filename' => 'photo.jpg', 'path' => 'photo.jpg', 'stored_filename' => 'photo.jpg', 'file_type' => 'image/jpeg', 'file_size' => 100, 'uploaded_by' => $user->id, 'scan_status' => ShootFile::SCAN_STATUS_CLEAN, 'workflow_stage' => ShootFile::STAGE_COMPLETED]);
        $payload = ['name' => 'Client edit', 'presetId' => 'listing-ready', 'media' => [['id' => 'm1', 'fileId' => $file->id, 'shootId' => $shoot->id]], 'config' => []];
        $this->postJson('/api/studio/workspaces', $payload)->assertForbidden();
        $shoot->update(['payment_status' => 'paid']);
        $created = $this->postJson('/api/studio/workspaces', $payload)->assertCreated();
        $shoot->update(['payment_status' => 'unpaid']);
        $this->postJson('/api/studio/workspaces/'.$created->json('data.id').'/segments', ['mediaId' => 'm1'])->assertForbidden();
        $shoot->update(['payment_status' => 'paid']);
        $file->update(['workflow_stage' => ShootFile::STAGE_TODO]);
        $this->postJson('/api/studio/workspaces', $payload)->assertForbidden();
        $this->getJson('/api/studio/templates')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_client_source_aliases_resolve_only_own_released_images(): void
    {
        config(['studio.client_access_enabled' => true]);
        $user = $this->actor('client');
        $shoot = Shoot::factory()->create(['client_id' => $user->id, 'payment_status' => 'paid', 'address' => '123 Source Street']);
        $file = ShootFile::create(['shoot_id' => $shoot->id, 'filename' => 'photo.jpg', 'path' => 'photo.jpg', 'stored_filename' => 'photo.jpg', 'file_type' => 'image/jpeg', 'file_size' => 100, 'uploaded_by' => $user->id, 'scan_status' => ShootFile::SCAN_STATUS_CLEAN, 'workflow_stage' => ShootFile::STAGE_COMPLETED]);
        $this->getJson('/api/studio/workspaces/sources/shoots?q=Source')->assertOk()->assertJsonPath('data.0.id', $shoot->id);
        $this->getJson('/api/studio/workspaces/sources/shoots/'.$shoot->id.'/media?workflow=photo-enhancement')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/studio/workspaces/sources/resolve', ['destination' => 'studio', 'recordType' => 'shoot', 'recordId' => (string) $shoot->id])->assertOk()->assertJsonPath('data.record.address', '123 Source Street');
        $other = Shoot::factory()->create();
        $this->getJson('/api/studio/workspaces/sources/shoots/'.$other->id.'/media?workflow=photo-enhancement')->assertNotFound();
        $shoot->update(['payment_status' => 'unpaid']);
        $this->getJson('/api/studio/workspaces/sources/shoots/'.$shoot->id.'/media?workflow=photo-enhancement')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_changing_ratio_invalidates_prepared_frames_but_render_styling_does_not(): void
    {
        $user = $this->actor();
        $record = $this->create($user, 1, 'walkthrough');
        $record->update(['prepared_frames' => [['mediaId' => 'm1', 'status' => 'completed', 'ratio' => '9:16', 'url' => '/prepared.jpg', 'method' => 'crop']], 'status' => 'ready']);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['transition' => 'fade', 'text' => ['style' => 'graphic']]])->assertOk()->assertJsonCount(1, 'data.preparedFrames');
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['ratio' => '16:9']])->assertOk()->assertJsonCount(0, 'data.preparedFrames');
    }

    public function test_full_shoot_draft_accepts_156_sources_without_claiming_bracket_merge(): void
    {
        $user = $this->actor();
        $record = $this->create($user, 156, 'full-shoot');
        $this->assertCount(156, $record->media);
        $this->assertSame([], $record->outputs ?? []);
        Queue::assertNothingPushed();
    }

    public function test_saving_review_choices_does_not_invalidate_completed_generation(): void
    {
        $user = $this->actor();
        $record = $this->create($user);
        $record->update(['status' => 'completed', 'progress' => 100, 'operation' => ['id' => 'existing', 'type' => 'generate']]);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['config' => ['reviewedOutputIds' => ['version-1']]])->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.progress', 100);
        $this->assertSame('existing', $record->fresh()->operation['id']);
    }

    public function test_patch_can_clear_review_approvals_without_replacing_sources_or_frames(): void
    {
        $user = $this->actor();
        $record = $this->create($user);
        $config = $record->config;
        $config['reviewedOutputIds'] = ['old-output'];
        $config['reviewedFrameIds'] = ['m1'];
        $config['frames'] = [['mediaId' => 'm1', 'method' => 'fit']];
        $record->update(['config' => $config]);
        $this->patchJson('/api/studio/workspaces/'.$record->id, ['version' => $record->version, 'config' => ['reviewedOutputIds' => [], 'reviewedFrameIds' => []]])
            ->assertOk()->assertJsonPath('data.config.reviewedOutputIds', [])->assertJsonPath('data.config.reviewedFrameIds', [])
            ->assertJsonPath('data.config.frames.0.mediaId', 'm1');
        $this->assertSame($record->media, $record->fresh()->media);
    }

    public function test_source_history_limit_is_checked_before_queueing_any_provider_work(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $user = $this->actor();
        $record = $this->create($user);
        $history = array_map(fn ($i) => ['mediaRef' => "studio/uploads/100/{$user->id}/previous-{$i}.jpg"], range(1, 3000));
        $record->update(['access_media' => $history]);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertUnprocessable()->assertJsonValidationErrors('media');
        $this->assertSame('draft', $record->fresh()->status);
        Queue::assertNothingPushed();
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $record->update(['access_media' => array_slice($history, 0, 2999)]);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertAccepted();
        Queue::assertPushed(ProcessStudioWorkspace::class, 1);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_output_download_is_exact_and_scoped_and_config_cannot_seed_runtime(): void
    {
        config(['studio.client_access_enabled' => true]);
        $user = $this->actor('client');
        $payload = $this->payload($user);
        $payload['config'] = ['_studioRuntime' => ['clips' => ['/etc/passwd']], 'sourceDisk' => 'local', 'studioWorkspaceId' => 'someone-else'];
        $response = $this->postJson('/api/studio/workspaces', $payload)->assertCreated();
        $record = StudioWorkspace::findOrFail($response->json('data.id'));
        $this->assertArrayNotHasKey('_studioRuntime', $record->config);
        $this->assertArrayNotHasKey('sourceDisk', $record->config);
        $this->assertArrayNotHasKey('studioWorkspaceId', $record->config);
        $path = "studio/workspaces/{$record->id}/version-2.jpg";
        $bytes = $this->image(0, 150, 0);
        Storage::disk('public')->put($path, $bytes);
        $record->update(['outputs' => [['id' => 'v2-m1', 'mediaId' => 'm1', 'status' => 'completed', 'path' => $path, 'url' => Storage::disk('public')->url($path)]]]);
        $endpoint = '/api/studio/workspaces/'.$record->id.'/outputs/v2-m1/download';
        $download = $this->get($endpoint)->assertOk()->assertDownload('version-2.jpg');
        $this->assertSame($bytes, $download->streamedContent());
        $outputs = $record->outputs;
        $outputs[0]['name'] = '2912-park-avenue_001.jpg';
        $record->update(['outputs' => $outputs]);
        $this->get($endpoint)->assertOk()->assertDownload('2912-park-avenue_001.jpg');
        $this->get('/api/studio/workspaces/'.$record->id.'/outputs/not-an-output/download')->assertNotFound();
        $this->actor('client');
        $this->get($endpoint)->assertForbidden();
        Sanctum::actingAs($user);
        Storage::disk('public')->delete($path);
        $this->get($endpoint)->assertNotFound();
    }

    public function test_custom_edits_create_versions_without_calling_any_provider_and_retry_is_idempotent(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        $w = $this->create($this->actor(), 2, 'full-shoot');
        $outputs = [];
        foreach ($w->media as $item) {
            $path = 'studio/workspaces/'.$w->id.'/'.$item['id'].'.jpg';
            Storage::disk('public')->put($path, $this->image(64, 64, 64));
            $outputs[] = ['id' => $item['id'].'-v1', 'mediaId' => $item['id'], 'path' => $path, 'url' => Storage::disk('public')->url($path), 'version' => 1, 'kind' => 'image', 'status' => 'completed'];
        }
        // A previous generation scope must not narrow explicit custom edit targets.
        $config = $w->config;
        $config['frames'] = [['mediaId' => 'm1', 'method' => 'fit', 'duration' => 5]];
        $w->update(['outputs' => $outputs, 'status' => 'completed', 'config' => $config]);
        $payload = ['edits' => ['exposure' => 1], 'targets' => [['mediaId' => 'm1', 'outputId' => 'm1-v1'], ['mediaId' => 'm2', 'outputId' => 'm2-v1']]];
        $endpoint = '/api/studio/workspaces/'.$w->id.'/edits';
        $this->postJson($endpoint, array_replace($payload, ['edits' => ['crop' => ['x' => 0, 'y' => 0, 'width' => .5, 'height' => .5]]]))->assertUnprocessable();
        $this->postJson($endpoint, $payload)->assertAccepted()->assertJsonPath('data.status', 'generating');
        $w->refresh();
        app(WorkspaceProcessor::class)->process($w, $w->operation['id']);
        $w->refresh();
        $this->assertSame('completed', $w->status);
        $this->assertCount(4, $w->outputs);
        $output = collect($w->outputs)->firstWhere('version', 2);
        $pixels = imagecreatefromstring(Storage::disk('public')->get($output['path']));
        $this->assertEqualsWithDelta(128, (imagecolorat($pixels, 30, 30) >> 16) & 255, 3);
        $this->assertSame($outputs[0], $w->outputs[0]);
        $this->postJson($endpoint, $payload)->assertAccepted()->assertJsonPath('data.status', 'completed');
        $this->assertCount(4, $w->fresh()->outputs);
        Queue::assertPushed(ProcessStudioWorkspace::class, 1);
    }

    public function test_custom_edit_preview_is_private_and_does_not_create_versions_or_jobs(): void
    {
        $w = $this->create($this->actor());
        $path = 'studio/workspaces/'.$w->id.'/base.jpg';
        Storage::disk('public')->put($path, $this->image(64, 64, 64));
        $w->update(['outputs' => [['id' => 'v1', 'mediaId' => 'm1', 'path' => $path, 'kind' => 'image', 'status' => 'completed']]]);
        $response = $this->postJson('/api/studio/workspaces/'.$w->id.'/edit-preview', ['mediaId' => 'm1', 'outputId' => 'v1', 'edits' => ['crop' => ['x' => .25, 'y' => 0, 'width' => .5, 'height' => 1], 'rotation' => 90]])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([90, 80], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
        $this->assertCount(1, $w->fresh()->outputs);
        Queue::assertNothingPushed();
    }

    public function test_custom_instruction_on_a_staged_photo_uses_the_requested_version_and_revision_service(): void
    {
        config(['services.fal.key' => 'revision-fixture']);
        $w = $this->create($this->actor(), 1, 'virtual-staging');
        $outputs = [];
        foreach ([1, 2] as $version) {
            $path = 'studio/workspaces/'.$w->id.'/v'.$version.'.jpg';
            Storage::disk('public')->put($path, $this->image($version === 1 ? 64 : 200, 0, 0));
            $outputs[] = ['id' => 'v'.$version, 'mediaId' => 'm1', 'version' => $version, 'path' => $path, 'url' => Storage::disk('public')->url($path), 'kind' => 'image', 'status' => 'completed'];
        }
        $w->update(['status' => 'completed', 'outputs' => $outputs]);
        $this->mock(\App\Services\Studio\VirtualStagingProcessor::class)->shouldNotReceive('run');
        $this->mock(\App\Services\Studio\WorkspaceImageOperations::class)->shouldReceive('edit')->once()->andReturnUsing(function ($workspace, $operationId, $item, $source, $prompt) {
            $pixel = imagecolorat(imagecreatefromstring($source), 30, 30);
            $this->assertEqualsWithDelta(64, ($pixel >> 16) & 255, 3);
            $this->assertStringContainsString('Remove the chair.', $prompt);

            return $this->image(0, 200, 0);
        });
        $endpoint = '/api/studio/workspaces/'.$w->id.'/revisions';
        $request = ['mediaId' => 'm1', 'outputId' => 'v1', 'prompt' => 'Remove the chair.', 'customEdit' => true];
        $this->postJson($endpoint, array_replace($request, ['outputId' => 'foreign']))->assertUnprocessable();
        $this->postJson($endpoint, $request)->assertAccepted();
        $w->refresh();
        app(WorkspaceProcessor::class)->process($w, $w->operation['id']);
        $this->assertCount(3, $w->fresh()->outputs);
        $this->assertSame(3, $w->fresh()->outputs[2]['version']);
    }

    public function test_custom_edits_reject_foreign_versions_out_of_bounds_areas_and_invalid_values(): void
    {
        $w = $this->create($this->actor());
        $endpoint = '/api/studio/workspaces/'.$w->id.'/edits';
        $payload = ['targets' => [['mediaId' => 'm1', 'outputId' => 'other-account']], 'edits' => ['exposure' => 1]];
        $this->postJson($endpoint, $payload)->assertUnprocessable();
        $payload['edits'] = ['crop' => ['x' => .9, 'y' => 0, 'width' => .5, 'height' => 1]];
        $this->postJson($endpoint, $payload)->assertUnprocessable();
        $payload['edits'] = ['exposure' => 500];
        $this->postJson($endpoint, $payload)->assertUnprocessable();
        Queue::assertNothingPushed();
    }

    public function test_logo_upload_and_processing_are_scoped_to_the_workspace(): void
    {
        $user = $this->actor();
        $w = $this->create($user);
        $upload = \Illuminate\Http\UploadedFile::fake()->image('logo.png', 100, 50);
        $response = $this->post('/api/studio/workspaces/'.$w->id.'/photo-logo', ['logo' => $upload])->assertCreated();
        $id = $response->json('data.id');
        Storage::disk('public')->assertExists('studio/logos/'.$w->id.'/'.$id.'.png');
        $response->assertJsonPath('data.url', Storage::disk('public')->url('studio/logos/'.$w->id.'/'.$id.'.png'));
        $recipe = ['logo' => ['id' => $id, 'x' => .03, 'y' => .03, 'width' => .2, 'opacity' => 100]];
        $bytes = app(\App\Services\Studio\WorkspacePhotoLogo::class)->bytes($w, $recipe);
        $result = app(\App\Services\Studio\CustomPhotoEdits::class)->apply($this->image(0, 0, 0), $recipe, $bytes);
        $this->assertSame([160, 90], array_slice(getimagesizefromstring($result), 0, 2));
        $foreign = $this->create($user);
        $this->postJson('/api/studio/workspaces/'.$foreign->id.'/edits', ['edits' => $recipe, 'targets' => [['mediaId' => 'm1', 'outputId' => 'v1']]])->assertUnprocessable();
    }

    public function test_existing_workspace_logos_remain_readable_without_allowing_foreign_workspace_logos(): void
    {
        $user = $this->actor();
        $workspace = $this->create($user);
        $id = (string) \Illuminate\Support\Str::uuid();
        $bytes = $this->image(0, 0, 0);
        Storage::disk('public')->put('studio/workspaces/'.$workspace->id.'/logos/'.$id.'.png', $bytes);
        $service = app(\App\Services\Studio\WorkspacePhotoLogo::class);
        $this->assertSame($bytes, $service->bytes($workspace, ['logo' => ['id' => $id]]));

        $foreign = $this->create($user);
        $recipe = ['logo' => ['id' => $id, 'x' => .03, 'y' => .03, 'width' => .2, 'opacity' => 100]];
        $this->postJson('/api/studio/workspaces/'.$foreign->id.'/edits', ['edits' => $recipe, 'targets' => [['mediaId' => 'm1', 'outputId' => 'v1']]])->assertUnprocessable();
    }

    public function test_photo_presets_remove_irrelevant_options_and_validate_provider_values(): void
    {
        $payload = $this->payload($this->actor());
        $payload['presetId'] = 'sky-replacement';
        $payload['config']['adjustments'] = ['cloudType' => 'HIGH_CLOUD', 'roomType' => 'bed', 'furnitureStyle' => 'coastal', 'brightness' => 50, 'windowPull' => 'ONLY_WINDOWS'];
        $this->postJson('/api/studio/workspaces', $payload)->assertCreated()->assertJsonPath('data.config.adjustments', ['cloudType' => 'HIGH_CLOUD']);
        $payload['config']['adjustments']['cloudType'] = 'invented';
        $this->postJson('/api/studio/workspaces', $payload)->assertUnprocessable();
    }

    public function test_staff_edits_do_not_require_client_billing_while_source_provider_and_busy_guards_remain(): void
    {
        config(['studio.client_access_enabled' => false, 'listing-studio.paid_enabled' => false,
            'listing-studio.paid_checkout_enabled' => false, 'listing-studio.human_revisions_enabled' => false,
            'listing-studio.delegated_enabled' => false, 'listing-studio.subscription_controls_enabled' => false]);
        foreach (['staging', 'decluttering', 'grass', 'twilight'] as $service) {
            config(['listing-studio.paid_services.'.$service => false]);
        }
        foreach (['admin', 'superadmin', 'editing_manager'] as $role) {
            $staff = $this->actor($role);
            $record = $this->create($staff);
            $url = '/api/studio/workspaces/'.$record->id.'/generate';
            $this->postJson($url, [], ['Idempotency-Key' => 'staff-'.$role])->assertAccepted();
            $this->postJson($url, [], ['Idempotency-Key' => 'staff-'.$role])->assertAccepted();
            $this->postJson($url, [], ['Idempotency-Key' => 'different-'.$role])->assertConflict();
            $invalid = $this->payload($staff);
            $invalid['media'][0]['mediaRef'] = 'studio/uploads/100/999999/other-client.jpg';
            $this->postJson('/api/studio/workspaces', $invalid)->assertForbidden();
        }
        Queue::assertPushed(ProcessStudioWorkspace::class, 3);
        $settings = $this->mock(\App\Services\Studio\StudioProviderSettings::class);
        $settings->shouldReceive('route')->andReturn(['provider' => 'virtual_staging_ai', 'model' => 'fixture']);
        $settings->shouldReceive('readiness')->once()->andReturn(['ready' => false, 'reason' => 'Provider configuration unavailable.']);
        $staff = $this->actor('admin');
        $staging = $this->create($staff, 1, 'virtual-staging');
        $this->postJson('/api/studio/workspaces/'.$staging->id.'/generate')->assertUnprocessable();
        Queue::assertPushed(ProcessStudioWorkspace::class, 3);
        $client = $this->actor('client');
        $this->postJson('/api/studio/workspaces', $this->payload($client))->assertForbidden();
        foreach (['listing_studio_subscriptions', 'listing_studio_credit_entries', 'listing_studio_credit_reservations',
            'listing_studio_orders', 'listing_studio_order_items', 'listing_studio_checkout_attempts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_admin_and_editing_manager_presets_share_listing_studio_recipes_without_credit_spending(): void
    {
        foreach (['admin', 'editing_manager'] as $role) {
            $user = $this->actor($role);
            foreach (['decluttering' => 'decluttering', 'green-grass' => 'grass', 'twilight' => 'twilight'] as $preset => $service) {
                $record = $this->create($user, 1, $preset);
                $key = $role.'-'.$preset;
                $endpoint = '/api/studio/workspaces/'.$record->id.'/generate';
                $this->postJson($endpoint, ['requestId' => $key])->assertAccepted();
                $operation = $record->fresh()->operation;
                $recipe = \App\Services\ListingStudio\ListingStudioPaidRecipe::definition($service);
                $this->assertSame($recipe['version'], $operation['recipeVersion']);
                $this->assertSame($service === 'decluttering' ? $recipe['payload']['prompt'] : $recipe['prompt'], $operation['presetPrompt']);
                $this->assertSame($recipe['route'], $operation['routing'][$preset]);
                $this->postJson($endpoint, ['requestId' => $key])->assertAccepted();
                $this->assertSame($operation, $record->fresh()->operation);
            }
        }
        Queue::assertPushed(ProcessStudioWorkspace::class, 6);
        foreach (['listing_studio_orders', 'listing_studio_credit_entries', 'listing_studio_credit_reservations'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $client = $this->actor('client');
        $payload = $this->payload($client);
        $payload['presetId'] = 'decluttering';
        $this->postJson('/api/studio/workspaces', $payload)->assertForbidden();
    }

    public function test_new_decluttering_preset_uses_the_original_and_one_specialist_request(): void
    {
        $record = $this->create($this->actor('editing_manager'), 1, 'decluttering');
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate')->assertAccepted();
        $record->refresh();
        $this->mock(\App\Services\Studio\WorkspaceAutoenhance::class)->shouldNotReceive('run');
        $fal = $this->mock(FalService::class);
        $fal->shouldReceive('submitModel')->once()->withArgs(function ($model, $payload) {
            $this->assertSame('fal-ai/nano-banana-pro/edit', $model);
            $this->assertStringStartsWith(\App\Services\ListingStudio\ListingStudioPaidRecipe::DECLUTTER_PROMPT, $payload['prompt']);
            $this->assertSame(1, $payload['num_images']);

            return true;
        })->andReturn('declutter-request');
        $fal->shouldReceive('modelStatus')->once()->andReturn('COMPLETED');
        $fal->shouldReceive('modelImageResult')->once()->andReturn('data:image/jpeg;base64,'.base64_encode($this->image(255, 0, 0)));
        app(WorkspaceProcessor::class)->process($record, $record->operation['id']);
        $this->assertSame('completed', $record->fresh()->status);
        $this->assertCount(1, $record->fresh()->outputs);
    }

    public function test_retry_preserves_legacy_grass_route_and_accepted_checkpoint(): void
    {
        $record = $this->create($this->actor(), 1, 'green-grass');
        $old = ['id' => 'legacy-operation', 'key' => 'legacy-request', 'type' => 'generate', 'payload' => [], 'completed' => [], 'requests' => [],
            'providerState' => ['autoenhance-checkpoint' => ['imageId' => 'already-paid']]];
        $record->update(['status' => 'failed', 'operation' => $old]);
        $this->postJson('/api/studio/workspaces/'.$record->id.'/generate', ['requestId' => 'legacy-request'])->assertAccepted();
        $operation = $record->fresh()->operation;
        $this->assertSame('legacy-operation', $operation['id']);
        $this->assertSame($old['providerState'], $operation['providerState']);
        $this->assertArrayNotHasKey('presetPrompt', $operation);
        $this->assertArrayNotHasKey('recipeVersion', $operation);
        $this->assertSame('autoenhance', $operation['routing']['green-grass']['provider']);
        $legacy = $old;
        $record->update(['operation' => $legacy]);
        $state = new \App\Services\Studio\WorkspaceProviderState($record, 'legacy-operation');
        $this->assertSame('autoenhance', $state->route('green-grass')['provider']);
        $this->assertSame(config('services.fal.image_model', 'fal-ai/flux-kontext/dev'), $state->route('twilight')['model']);
    }

    public function test_scene_preview_is_private_regenerable_and_only_kept_pixels_reach_video(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        $user = $this->actor();
        config(['services.fal.key' => 'fixture-key', 'services.fal.api_key' => 'fixture-key']);
        $record = $this->create($user, 2, 'property-reel');
        $endpoint = '/api/studio/workspaces/'.$record->id;
        $this->mock(\App\Services\Studio\WorkspaceImageOperations::class)->shouldReceive('edit')->twice()
            ->andReturn($this->image(0, 255, 0), $this->image(0, 0, 255));
        $request = ['mediaId' => 'm1', 'version' => $record->version, 'requestId' => 'first-scene-preview',
            'treatment' => 'green-grass', 'strength' => 'balanced'];

        $this->postJson($endpoint.'/scene-previews', $request)->assertAccepted()->assertJsonPath('data.status', 'generating');
        $this->postJson($endpoint.'/scene-previews', $request)->assertAccepted();
        Queue::assertPushed(ProcessStudioWorkspace::class, 1);
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $first = $this->getJson($endpoint)->assertOk()->assertJsonPath('data.status', 'ready')
            ->assertJsonCount(0, 'data.outputs')->json('data.sceneTreatments.m1.preview');
        $this->get($first['url'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actor('admin', 200);
        $this->get($first['url'])->assertForbidden();
        Sanctum::actingAs($user);
        $record->refresh();
        $keep = ['mediaId' => 'm1', 'version' => $record->version, 'previewId' => $first['id']];
        $this->postJson($endpoint.'/scene-previews/keep', $keep)->assertOk()
            ->assertJsonPath('data.sceneTreatments.m1.kept.id', $first['id']);
        $this->postJson($endpoint.'/scene-previews/keep', $keep)->assertOk();
        $record->refresh();

        $request['version'] = $record->version;
        $request['requestId'] = 'regenerated-scene-preview';
        $this->postJson($endpoint.'/scene-previews', $request)->assertAccepted();
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.sceneTreatments.m1.kept.id', $first['id'])
            ->assertJsonMissingPath('data.sceneTreatments.m2');
        $this->postJson($endpoint.'/prepare')->assertAccepted();
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $frames = collect($record->fresh()->prepared_frames)->keyBy('mediaId');
        foreach (['m1' => 'green', 'm2' => 'red'] as $mediaId => $channel) {
            $image = imagecreatefromstring(Storage::disk('public')->get($frames[$mediaId]['path']));
            $pixel = imagecolorsforindex($image, imagecolorat($image, (int) (imagesx($image) / 2), (int) (imagesy($image) / 2)));
            $this->assertGreaterThan(230, $pixel[$channel]);
            $this->assertLessThan(20, $pixel['blue']);
        }
        $this->assertDatabaseCount('ai_reel_jobs', 0);
        $this->assertFalse(UserActivityLog::where('event_type', UserActivityLog::STUDIO_RENDER_COMPLETED)->exists());

        // A subsequent extension uses the green kept frame over both the red
        // original and the blue preview generated afterward.
        $record->refresh();
        $this->postJson($endpoint.'/scene-previews', ['mediaId' => 'm1', 'version' => $record->version,
            'treatment' => 'extend', 'ratio' => '1:1', 'requestId' => 'extend-kept-scene'])->assertAccepted();
        $this->mock(\App\Services\Studio\WorkspaceImageOperations::class)->shouldReceive('outpaint')->once()
            ->andReturnUsing(function ($workspace, $operation, $id, $bytes, $ratio) {
                $source = imagecreatefromstring($bytes);
                $pixel = imagecolorsforindex($source, imagecolorat($source, 10, 10));
                $this->assertGreaterThan(230, $pixel['green']);
                $this->assertSame('1:1', $ratio);

                return $this->image(100, 110, 120);
            });
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $this->getJson($endpoint)->assertOk()->assertJsonPath('data.sceneTreatments.m1.preview.ratio', '1:1')
            ->assertJsonPath('data.sceneTreatments.m1.kept.id', $first['id']);
    }

    public function test_keeping_a_photo_preview_adds_one_downloadable_version(): void
    {
        $user = $this->actor();
        config(['services.fal.key' => 'fixture-key', 'services.fal.api_key' => 'fixture-key']);
        $record = $this->create($user);
        $endpoint = '/api/studio/workspaces/'.$record->id;
        $this->mock(\App\Services\Studio\WorkspaceImageOperations::class)->shouldReceive('edit')->once()
            ->andReturn($this->image(0, 0, 255));
        $this->postJson($endpoint.'/scene-previews', ['mediaId' => 'm1', 'treatment' => 'virtual-staging',
            'version' => $record->version, 'requestId' => 'one-preview'])->assertAccepted();
        $record->refresh();
        (new ProcessStudioWorkspace($record->id, $record->operation['id']))->handle(app(WorkspaceProcessor::class));
        $record->refresh();
        $keep = ['mediaId' => 'm1', 'version' => $record->version, 'previewId' => $record->operation['id']];
        $saved = $this->postJson($endpoint.'/scene-previews/keep', $keep)->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonCount(1, 'data.outputs');
        $this->postJson($endpoint.'/scene-previews/keep', $keep)->assertOk()->assertJsonCount(1, 'data.outputs');
        $this->get($endpoint.'/outputs/'.$saved->json('data.outputs.0.id').'/download')->assertOk();
    }

    public function test_video_accepts_bundled_music_and_new_title_styles(): void
    {
        $user = $this->actor();
        $record = $this->create($user, 2, 'property-reel');
        $endpoint = '/api/studio/workspaces/'.$record->id;
        $this->patchJson($endpoint, ['config' => ['audio' => ['bundledTrack' => 'sunroom'], 'text' => ['style' => 'classic']]])
            ->assertOk()->assertJsonPath('data.config.audio.bundledTrack', 'sunroom')
            ->assertJsonPath('data.config.text.style', 'classic');
        $this->patchJson($endpoint, ['config' => ['audio' => ['bundledTrack' => '../../other']]])->assertUnprocessable();
        $this->assertCount(5, \App\Services\Studio\WorkspaceVideoAudio::BUNDLED_TRACKS);
        foreach (\App\Services\Studio\WorkspaceVideoAudio::BUNDLED_TRACKS as $slug => $name) {
            $this->assertFileExists(\App\Services\Studio\WorkspaceVideoAudio::bundledPath($slug));
        }
        Queue::assertNothingPushed();
    }

    private function actor(string $role = 'admin', int $team = 100): User
    {
        $user = User::factory()->create(['role' => $role, 'metadata' => ['team_id' => $team]]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function create(User $user, int $count = 1, string $preset = 'listing-ready'): StudioWorkspace
    {
        $payload = $this->payload($user, $count);
        $payload['presetId'] = $preset;
        $response = $this->postJson('/api/studio/workspaces', $payload)->assertCreated();

        return StudioWorkspace::findOrFail($response->json('data.id'));
    }

    private function payload(User $user, int $count = 1): array
    {
        $media = [];
        for ($i = 1; $i <= $count; $i++) {
            $ref = "studio/uploads/100/{$user->id}/photo-{$i}.jpg";
            Storage::disk('public')->put($ref, $this->image(255, 0, 0));
            $media[] = ['id' => 'm'.$i, 'mediaRef' => $ref];
        }

        return ['name' => 'Property edit', 'presetId' => 'listing-ready', 'media' => $media, 'config' => []];
    }

    private function image(int $r, int $g, int $b): string
    {
        $image = imagecreatetruecolor(160, 90);
        imagefill($image, 0, 0, imagecolorallocate($image, $r, $g, $b));
        ob_start();
        imagejpeg($image, null, 95);

        return ob_get_clean();
    }
}
