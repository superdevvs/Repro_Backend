<?php

namespace Tests\Feature;

use App\Exceptions\StudioProviderException;
use App\Jobs\ProcessStudioWorkspace;
use App\Models\{Category, Service, Shoot, ShootFile, StudioWorkspace, User};
use App\Services\Studio\{FullShootPhotoGroups, WorkspaceFullShoot, WorkspaceMediaService, WorkspaceProcessor};
use App\Services\Studio\Providers\{FotelloClient, FotelloException};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Http, Queue, Storage};
use Mockery;
use Tests\TestCase;

class WorkspaceFullShootTest extends TestCase
{
    use RefreshDatabase;

    private array $uploaded = [];
    private array $enhancements = [];
    private bool $ready = false;
    private string $jpeg;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('studio_receipts', config('filesystems.disks.studio_receipts'));
        Http::preventStrayRequests();
        config(['studio_providers.fotello.api_key' => 'test-key', 'studio_providers.fotello.team_id' => 'test-team']);
        $image = imagecreatetruecolor(32, 24);
        ob_start(); imagejpeg($image); $this->jpeg = ob_get_clean(); imagedestroy($image);
    }

    private function workspace(): StudioWorkspace
    {
        $user = User::factory()->create(['role' => 'admin']);
        $shoot = Shoot::factory()->create(['status' => 'editing', 'workflow_status' => 'editing']);
        $service = Service::factory()->create(['name' => 'HDR Photos', 'uses_hdr_brackets' => true, 'category_id' => Category::firstOrCreate(['name' => 'Photos'])->id]);
        $shoot->services()->attach($service->id, ['price' => 100, 'quantity' => 1, 'bracket_mode' => 5]);
        $serviceId = $shoot->services()->first()->pivot->id;
        $media = [];
        for ($i = 1; $i <= 6; $i++) {
            $name = $i <= 5 ? 'exposure-'.$i.'.CR3' : 'single.jpg';
            $path = 'shoots/'.$shoot->id.'/'.$name;
            Storage::disk('public')->put($path, $i <= 5 ? 'original-raw-'.$i : $this->jpeg);
            $file = ShootFile::create(['shoot_id' => $shoot->id, 'shoot_service_id' => $serviceId,
                'filename' => $name, 'stored_filename' => $name, 'path' => $path, 'storage_path' => $path,
                'file_size' => 100, 'uploaded_by' => $user->id, 'workflow_stage' => 'todo', 'scan_status' => 'clean',
                'media_type' => $i <= 5 ? 'raw' : 'photo', 'file_type' => $i <= 5 ? 'image/x-canon-cr3' : 'image/jpeg',
                'bracket_group' => $i <= 5 ? 1 : null, 'sequence' => $i <= 5 ? $i : null]);
            $media[] = ['id' => 'file:'.$file->id, 'fileId' => $file->id, 'shootId' => $shoot->id, 'name' => $name, 'kind' => $i <= 5 ? 'raw' : 'image'];
        }
        return StudioWorkspace::create(['team_id' => $user->id, 'created_by' => $user->id, 'shoot_id' => $shoot->id,
            'name' => 'HDR test', 'preset_id' => 'full-shoot', 'media' => $media, 'status' => 'generating', 'outputs' => [],
            'config' => ['ratio' => '16:9', 'prompt' => '', 'frames' => [], 'adjustments' => ['sceneType' => 'interior']],
            'operation' => ['id' => 'operation-1', 'type' => 'generate', 'payload' => [], 'completed' => [],
                'routing' => ['full-shoot' => ['provider' => 'fotello', 'model' => 'enhance']]]]);
    }

    private function provider(): FotelloClient
    {
        $client = Mockery::mock(FotelloClient::class);
        $this->app->bind(FotelloClient::class, fn () => $client);
        $client->shouldReceive('createListing')->once()->with(['name' => 'HDR test'])->andReturn(['id' => 'listing']);
        $client->shouldReceive('createUpload')->times(6)->andReturnUsing(function ($body) {
            $this->assertSame(['filename'], array_keys($body), 'Source exposures must be generic inputs, not listing gallery photos.');
            return ['id' => $body['filename'], 'url' => 'https://storage.test/upload', 'uri' => 'gs://test/source', 'expires' => '2099-01-01T00:00:00Z'];
        });
        $client->shouldReceive('uploadBytes')->times(6)->andReturnUsing(function ($upload, $bytes) { $this->uploaded[$upload['id']] = $bytes; });
        $client->shouldReceive('createEnhance')->twice()->andReturnUsing(function ($body) {
            $this->enhancements[] = $body;
            return ['id' => 'enhance-'.count($this->enhancements)];
        });
        $client->shouldReceive('getEnhance')->andReturnUsing(fn ($id) => ['id' => $id, 'status' => $this->ready ? 'completed' : 'in_progress', 'enhanced_image_url' => 'https://storage.test/'.$id.'.jpg']);
        $client->shouldReceive('downloadBytes')->twice()->andReturn($this->jpeg);
        return $client;
    }

    public function test_original_exposures_are_merged_per_stack_and_return_to_edited_without_duplicate_jobs(): void
    {
        $workspace = $this->workspace();
        $media = $workspace->media;
        $media[0]['name'] = 'Renamed.CR3';
        $media[1]['name'] = 'Another.CR3';
        ShootFile::findOrFail($media[0]['fileId'])->update(['filename' => 'Renamed.CR3', 'metadata' => ['intake_filename' => 'exposure-1.CR3']]);
        ShootFile::findOrFail($media[1]['fileId'])->update(['filename' => 'Another.CR3', 'stored_filename' => 'TODO_68abcdef123450_12345678_exposure-2.CR3']);
        $workspace->update(['media' => $media]);
        $config = $workspace->config;
        $config['adjustments']['cloud_style'] = 'clear_fade';
        $config['adjustments']['custom_style_id'] = 'saved-style';
        $workspace->update(['config' => $config]);
        Shoot::findOrFail($workspace->shoot_id)->update(['address' => '2912 Park Avenue']);
        $this->provider();
        $processor = app(WorkspaceProcessor::class);
        $processor->process($workspace, 'operation-1');
        $this->assertCount(6, $this->uploaded);
        $this->assertSame('original-raw-1', $this->uploaded['exposure-1.CR3']);
        $this->assertCount(5, $this->enhancements[0]['upload_ids']);
        $this->assertCount(1, $this->enhancements[1]['upload_ids']);
        $this->assertSame(['cloud_style' => 'clear_fade', 'custom_style_id' => 'saved-style'], $this->enhancements[0]['preferences']);
        $this->assertSame(['listing', 'listing'], array_column($this->enhancements, 'listing_id'));
        $this->assertSame(['exposure-1.CR3', 'exposure-2.CR3', 'exposure-3.CR3', 'exposure-4.CR3', 'exposure-5.CR3'], $this->enhancements[0]['upload_ids']);
        $this->assertContains($this->enhancements[0]['input_preview_image_id'], $this->enhancements[0]['upload_ids']);
        $this->assertSame('generating', $workspace->fresh()->status);
        Queue::assertPushed(ProcessStudioWorkspace::class, 1);
        $this->ready = true;
        $processor->process($workspace->fresh(), 'operation-1');
        $workspace->refresh();
        $this->assertSame('completed', $workspace->status);
        $this->assertCount(2, $workspace->outputs);
        $receipt = collect($workspace->operation['providerState'])->first(fn ($row) => ($row['id'] ?? null) === 'enhance-1');
        $this->assertSame('listing', $receipt['listingId']);
        $this->assertSame('exposure-1.CR3', $receipt['sources'][0]['filename']);
        $this->assertSame('exposure-1.CR3', $receipt['sources'][0]['uploadId']);
        $this->assertSame($media[0]['fileId'], $receipt['sources'][0]['fileId']);
        $this->assertSame($workspace->outputs[0]['id'], $receipt['outputKey']);
        $this->assertCount(5, $workspace->outputs[0]['sourceFileIds']);
        $files = ShootFile::where('shoot_id', $workspace->shoot_id)->where('is_ai_edited', true)->get();
        $this->assertCount(2, $files);
        $names = app(\App\Services\Studio\AiEditedFilename::class);
        $this->assertSame(['2912-park-avenue_001.jpg', '2912-park-avenue_002.jpg'], $files->pluck('filename')->all());
        $this->assertSame($files->pluck('filename')->all(), array_column($workspace->outputs, 'name'));
        $formatter = app(\App\Services\Shoots\DeliveryFilenameFormatter::class);
        $this->assertSame($files->first()->filename, $formatter->formatForFile($files->first(), 9, 10));
        $this->assertSame(3, $names->next($workspace->shoot_id)['number']);
        $this->assertTrue($files->every(fn ($file) => $file->workflow_stage === 'verified' && ! $file->ai_editing_metadata['requires_review']));
        $this->assertSame(6, ShootFile::where('shoot_id', $workspace->shoot_id)->where('workflow_stage', 'todo')->count());
        $this->assertCount(2, $workspace->present()['photoGroups']);
        $this->assertFalse($workspace->present()['requiresReview']);
        $this->assertSame('ready', Shoot::find($workspace->shoot_id)->status);
        (new ProcessStudioWorkspace($workspace->id, 'operation-1'))->handle($processor);
        $this->assertSame(2, ShootFile::where('shoot_id', $workspace->shoot_id)->where('is_ai_edited', true)->count());
        Http::assertNothingSent();
    }

    public function test_database_queue_lock_excludes_duplicates_and_releases_after_failure(): void
    {
        $job = new class { public ?int $delay = null; public function release($delay): void { $this->delay = $delay; } };
        $middleware = (new \App\Jobs\Middleware\StudioWorkspaceLock('test-shoot'))->releaseAfter(30)->expireAfter(7260);
        $called = 0;
        try {
            $middleware->handle($job, function () use ($middleware, $job, &$called) {
                $middleware->handle($job, function () use (&$called) { $called++; });
                throw new \RuntimeException('worker stopped');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('worker stopped', $exception->getMessage());
        }
        $this->assertSame(0, $called);
        $this->assertSame(30, $job->delay);
        $middleware->handle($job, function () use (&$called) { $called++; });
        $this->assertSame(1, $called);
    }

    public function test_hdr_retry_recovers_an_unconfirmed_upload_slot_without_duplicate_enhancements(): void
    {
        $workspace = $this->workspace();
        $operation = $workspace->operation;
        $uploadKey = 'hdr-upload-'.hash('sha256', $workspace->media[0]['id']);
        $operation['providerState'][$uploadKey] = ['submitting' => true];
        $workspace->update(['operation' => $operation]);
        $this->provider();
        $this->ready = true;
        app(WorkspaceProcessor::class)->process($workspace, 'operation-1');
        $this->assertSame('completed', $workspace->fresh()->status);
        $this->assertCount(2, $this->enhancements);
        $this->assertCount(6, $this->uploaded);
        $this->assertSame('exposure-1.CR3', $workspace->fresh()->operation['providerState'][$uploadKey]['id']);
    }

    public function test_same_stack_numbers_in_different_services_are_kept_separate(): void
    {
        $workspace = $this->workspace();
        $file = ShootFile::find($workspace->media[4]['fileId']);
        $file->update(['shoot_service_id' => null]);
        $groups = app(FullShootPhotoGroups::class)->forWorkspace($workspace);
        $this->assertCount(3, $groups);
        $this->assertCount(4, $groups[0]['sourceFileIds']);
        $this->assertCount(1, $groups[1]['sourceFileIds']);
    }

    public function test_ambiguous_submission_is_not_submitted_again(): void
    {
        $workspace = $this->workspace();
        $groups = app(FullShootPhotoGroups::class)->forWorkspace($workspace);
        $key = 'hdr-'.hash('sha256', implode('|', $groups[0]['sourceMediaIds']));
        $operation = $workspace->operation;
        $operation['providerState'] = ['full-shoot-groups' => $groups, $key.'-enhance' => ['submitting' => true]];
        $workspace->update(['operation' => $operation]);
        $client = Mockery::mock(FotelloClient::class);
        $client->shouldNotReceive('createEnhance');
        $this->app->bind(FotelloClient::class, fn () => $client);
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('could not be confirmed');
        app(WorkspaceFullShoot::class)->run($workspace, 'operation-1');
    }

    public function test_changed_stacks_stop_before_any_provider_request(): void
    {
        $workspace = $this->workspace();
        $operation = $workspace->operation;
        $operation['providerState']['full-shoot-groups'] = app(FullShootPhotoGroups::class)->forWorkspace($workspace);
        $workspace->update(['operation' => $operation]);
        ShootFile::find($workspace->media[0]['fileId'])->update(['bracket_group' => 2]);
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('stacks changed');
        app(WorkspaceFullShoot::class)->run($workspace, 'operation-1');
    }

    public function test_missing_source_in_last_group_blocks_the_first_listing(): void
    {
        $workspace = $this->workspace();
        $id = $workspace->media[5]['fileId'];
        Storage::disk('public')->delete(ShootFile::findOrFail($id)->path);
        $this->mock(FotelloClient::class)->shouldNotReceive('createListing');
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage("file #{$id} (single.jpg) is missing");
        app(WorkspaceFullShoot::class)->run($workspace, 'operation-1');
    }

    public function test_intake_metadata_survives_display_rename_and_repeated_names_never_collapse_file_ids(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $shoot = Shoot::factory()->create();
        $first = app(\App\Services\ShootMediaStorageService::class)->uploadToTodo(
            $shoot, \Illuminate\Http\UploadedFile::fake()->image('North Room.JPG'), $user->id);
        $first->update(['filename' => 'Renamed.JPG']);
        $this->assertSame('North Room.JPG', $first->fresh()->metadata['intake_filename']);
        $second = app(\App\Services\ShootMediaStorageService::class)->uploadToTodo(
            $shoot, \Illuminate\Http\UploadedFile::fake()->image('North Room.JPG'), $user->id);
        $items = [['id' => 'left', 'fileId' => $first->id], ['id' => 'right', 'fileId' => $second->id]];
        $manifest = app(\App\Services\Studio\FotelloOriginals::class)->manifest($items, [], true);
        $this->assertSame(['North Room.JPG', 'North Room.JPG'], array_column($manifest, 'filename'));
        $this->assertNotSame($manifest['left']['fileId'], $manifest['right']['fileId']);
        $first->increment('content_version');
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('changed during editing');
        app(\App\Services\Studio\FotelloOriginals::class)->manifest($items, ['fotello-originals' => $manifest], true);
    }

    public function test_unknown_intake_name_cannot_fall_back_to_a_renamed_photo(): void
    {
        $workspace = $this->workspace();
        $id = $workspace->media[0]['fileId'];
        ShootFile::findOrFail($id)->update(['filename' => 'Edited.CR3', 'stored_filename' => 'opaque.CR3']);
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage("intake filename for file #{$id}");
        app(WorkspaceFullShoot::class)->run($workspace, 'operation-1');
    }

    public function test_local_merge_is_never_used_in_place_of_an_original_exposure(): void
    {
        $workspace = $this->workspace();
        $media = $workspace->media;
        $media[0]['stackFileIds'] = array_column(array_slice($media, 0, 5), 'fileId');
        $workspace->update(['media' => $media]);
        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('A local HDR preview cannot be sent');
        app(WorkspaceFullShoot::class)->run($workspace, 'operation-1');
    }

    public function test_scene_detection_failure_does_not_create_a_fotello_listing_or_upload(): void
    {
        $workspace = $this->workspace();
        $config = $workspace->config;
        $config['adjustments']['sceneType'] = 'auto';
        $workspace->update(['config' => $config]);
        $media = Mockery::mock(WorkspaceMediaService::class);
        $media->shouldReceive('filePreview')->once()->andReturn($this->jpeg);
        $this->app->instance(WorkspaceMediaService::class, $media);
        $classifier = Mockery::mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $classifier->shouldReceive('classify')->once()->andThrow(new StudioProviderException('Photo type detection unavailable.'));
        $this->app->instance(\App\Services\Studio\WorkspaceSceneClassifier::class, $classifier);
        $client = Mockery::mock(FotelloClient::class);
        $client->shouldNotReceive('createListing');
        $client->shouldNotReceive('createUpload');
        $client->shouldNotReceive('createEnhance');
        $this->app->bind(FotelloClient::class, fn () => $client);
        try {
            app(WorkspaceFullShoot::class)->run($workspace, 'operation-1');
            $this->fail('Unavailable classifier must stop the submission.');
        } catch (StudioProviderException $e) {
            $this->assertSame('Photo type detection unavailable.', $e->getMessage());
        }
        $this->assertSame('operation-1', $workspace->fresh()->operation['id']);
        $this->assertArrayNotHasKey('hdr-listing-'.$workspace->shoot_id, $workspace->fresh()->operation['providerState']);
    }
}
