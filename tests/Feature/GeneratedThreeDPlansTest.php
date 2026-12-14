<?php

namespace Tests\Feature;

use App\Jobs\GenerateShootThreeDPlan;
use App\Jobs\IngestIguideThreeDArchive;
use App\Models\{Shoot, ShootFile, ShootThreeDPlan, User};
use App\Services\Shoots\{GeneratedThreeDPlans, ThreeDPlanConverter, ThreeDPlanModel};
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Cache, DB, Queue, Storage};
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GeneratedThreeDPlansTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shoot_3d_plans.enabled' => true]);
        Storage::fake('shoot_3d_plans');
        Queue::fake();
        Cache::flush();
    }

    public function test_3d_plan_job_deduplication_uses_database_locks_instead_of_default_file_cache(): void
    {
        config(['cache.default' => 'file']);
        $default = $this->mock(Repository::class, fn ($cache) => $cache->shouldNotReceive('lock'));
        $locks = new UniqueLock($default);

        foreach ([new GenerateShootThreeDPlan(42, 'generation'), new IngestIguideThreeDArchive(42, 'revision')] as $job) {
            $this->assertTrue($locks->acquire($job));
            $this->assertFalse($locks->acquire($job));
            $locks->release($job);
            $this->assertTrue($locks->acquire($job));
            $locks->release($job);
        }
    }

    private function shoot(array $overrides = []): Shoot
    {
        $client = User::factory()->create(['role' => 'client']);

        return Shoot::withoutEvents(fn () => Shoot::factory()->create($overrides + [
            'client_id' => $client->id, 'status' => 'scheduled', 'shoot_type' => 'standard',
        ]));
    }

    private function file(Shoot $shoot, array $overrides = []): ShootFile
    {
        $path = "shoots/{$shoot->id}/floorplans/plan.pdf";

        return ShootFile::create($overrides + [
            'shoot_id' => $shoot->id, 'uploaded_by' => $shoot->client_id, 'media_type' => 'floorplan',
            'filename' => 'plan.pdf', 'stored_filename' => 'plan.pdf', 'path' => $path, 'storage_path' => $path,
            'file_type' => 'application/pdf', 'mime_type' => 'application/pdf', 'file_size' => 1000,
            'scan_status' => ShootFile::SCAN_STATUS_CLEAN, 'workflow_stage' => ShootFile::STAGE_COMPLETED,
        ]);
    }

    private function planService(): GeneratedThreeDPlans
    {
        return app(GeneratedThreeDPlans::class);
    }

    private function artifact(): string
    {
        return json_encode(['schemaVersion' => 1, 'sourceType' => 'iguide-vector-pdf', 'source' => 'iGUIDE floor plan',
            'scale' => ['unit' => 'meters', 'method' => 'Printed scale'], 'alignmentVerified' => false,
            'defaultFloorId' => '1', 'warnings' => [], 'floors' => [[
                'id' => '1', 'order' => 1, 'name' => 'Main Floor', 'belowGrade' => false, 'heightMeters' => 2.5,
                'heightEstimated' => true, 'heightSource' => 'Illustrative height', 'areaSqft' => 1700,
                'areaSource' => 'iGUIDE floor plan', 'wallSolids' => [['outer' => [[0, 0], [4, 0], [4, 1], [0, 1]], 'holes' => []]],
                'walls' => [], 'rooms' => [], 'openings' => [], 'labels' => [], 'details' => [],
            ]]], JSON_THROW_ON_ERROR);
    }

    public function test_scheduler_drains_only_the_dedicated_queue_with_valid_worker_flags(): void
    {
        app(\Illuminate\Contracts\Console\Kernel::class)->all();
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($event) => $event->description === 'shoots:3d-plan-worker');
        $this->assertNotNull($event);
        $this->assertStringContainsString('floorplan-3d', $event->command);
        $this->assertStringContainsString('--stop-when-empty', $event->command);
        $this->assertStringNotContainsString('--stop-when-empty=', $event->command);
        config(['shoot_3d_plans.enabled' => false, 'shoot_3d_plans.scheduler_worker' => true]);
        $this->assertFalse($event->filtersPass(app()));
        config(['shoot_3d_plans.enabled' => true, 'shoot_3d_plans.scheduler_worker' => true]);
        $this->assertTrue($event->filtersPass(app()));
    }

    public function test_a_clean_scan_queues_after_commit_and_a_rolled_back_scan_does_not(): void
    {
        $shoot = $this->shoot();
        $file = $this->file($shoot, ['scan_status' => ShootFile::SCAN_STATUS_QUARANTINED]);
        $this->assertNull($this->planService()->current($shoot));
        Queue::assertNotPushed(GenerateShootThreeDPlan::class);

        DB::beginTransaction();
        $file->update(['scan_status' => ShootFile::SCAN_STATUS_CLEAN]);
        Queue::assertNotPushed(GenerateShootThreeDPlan::class);
        DB::rollBack();
        Queue::assertNotPushed(GenerateShootThreeDPlan::class);

        DB::transaction(fn () => $file->refresh()->update(['scan_status' => ShootFile::SCAN_STATUS_CLEAN]));
        $plan = $this->planService()->current($shoot);
        $this->assertSame(ShootThreeDPlan::QUEUED, $plan->status);
        $this->assertSame([$file->id], $plan->source_file_ids);
        Queue::assertPushed(GenerateShootThreeDPlan::class, fn ($job) => $job->generationId === $plan->generation_id);

        $file->update(['metadata' => ['preview_images' => ['generated-2d.jpg']]]);
        Queue::assertPushed(GenerateShootThreeDPlan::class, 1);
    }

    public function test_prefers_one_current_iguide_pdf_and_skips_other_variants_and_properties(): void
    {
        $shoot = $this->shoot(['iguide_property_id' => '1234']);
        $imperial = DB::transaction(function () use ($shoot) {
            $this->file($shoot, ['path' => "shoots/{$shoot->id}/metric.pdf", 'metadata' => [
                'source' => 'iguide', 'provider_identity' => '1234', 'iguide_asset_key' => 'pdf_metric',
            ]]);
            $this->file($shoot, ['path' => "shoots/{$shoot->id}/old.pdf", 'metadata' => [
                'source' => 'iguide', 'provider_identity' => 'old-property', 'iguide_asset_key' => 'pdf_imperial',
            ]]);
            $this->file($shoot, ['file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg']);

            return $this->file($shoot, ['path' => "shoots/{$shoot->id}/imperial.pdf", 'metadata' => [
                'source' => 'iguide', 'provider_identity' => '1234', 'iguide_asset_key' => 'pdf_imperial',
            ]]);
        });

        $plan = $this->planService()->current($shoot);
        $this->assertSame([$imperial->id], $plan->source_file_ids);
        Queue::assertPushed(GenerateShootThreeDPlan::class, 1);
    }

    public function test_a_raster_source_and_conflicting_manual_plans_have_actionable_staff_status(): void
    {
        $shoot = $this->shoot();
        $this->file($shoot, ['file_type' => 'image/jpeg', 'mime_type' => 'image/jpeg']);
        $this->assertSame('unsupported_source', $this->planService()->current($shoot)->error_code);
        Queue::assertNotPushed(GenerateShootThreeDPlan::class);

        $this->file($shoot);
        $this->file($shoot, ['path' => "shoots/{$shoot->id}/different.pdf"]);
        $this->assertSame('ambiguous_source', $this->planService()->current($shoot)->error_code);
        Queue::assertPushed(GenerateShootThreeDPlan::class, 1);
    }

    public function test_a_revised_source_invalidates_old_work_and_private_output_is_hash_checked(): void
    {
        $shoot = $this->shoot();
        $file = $this->file($shoot);
        $old = $this->planService()->current($shoot);
        $artifact = $this->artifact();
        $converter = $this->mock(ThreeDPlanConverter::class);
        $converter->shouldReceive('convert')->once()->andReturnUsing(function () use ($shoot, $file, $artifact) {
            $file->update(['content_version' => 2, 'path' => "shoots/{$shoot->id}/revised.pdf"]);

            return ['status' => ShootThreeDPlan::READY, 'error' => null, 'artifact' => $artifact];
        });
        $converter->shouldReceive('convert')->once()->andReturn(['status' => ShootThreeDPlan::READY, 'error' => null, 'artifact' => $artifact]);

        (new GenerateShootThreeDPlan($shoot->id, $old->generation_id))->handle($this->planService(), $converter);
        $new = $this->planService()->current($shoot);
        $this->assertNotSame($old->fingerprint, $new->fingerprint);
        $this->assertSame(ShootThreeDPlan::QUEUED, $new->status);
        Storage::disk('shoot_3d_plans')->assertMissing("{$shoot->id}/{$old->generation_id}.json");

        (new GenerateShootThreeDPlan($shoot->id, $new->generation_id))->handle($this->planService(), $converter);
        $ready = $this->planService()->current($shoot);
        $this->assertSame(ShootThreeDPlan::READY, $ready->status);
        $this->assertSame('1', $this->planService()->read($ready)['defaultFloorId']);
        $path = "{$shoot->id}/{$ready->generation_id}.json";
        Storage::disk('shoot_3d_plans')->put($path, $artifact.' ');
        $this->assertNull($this->planService()->read($ready));

        Storage::disk('shoot_3d_plans')->delete($path);
        $this->assertSame('artifact_unavailable', $this->planService()->current($shoot)->error_code);
        $retried = $this->planService()->refresh($shoot->id, true);
        $this->assertSame(ShootThreeDPlan::QUEUED, $retried->status);
        $this->assertNotSame($ready->generation_id, $retried->generation_id);
    }

    public function test_staff_status_and_retry_use_tour_visibility_permissions(): void
    {
        $shoot = $this->shoot();
        $this->file($shoot);
        $plan = $this->planService()->current($shoot);
        $this->planService()->markFailed($shoot->id, $plan->generation_id);
        $path = "/api/shoots/{$shoot->id}/3d-plan";

        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson($path)->assertForbidden();
        $this->postJson($path.'/retry')->assertForbidden();
        Sanctum::actingAs(User::findOrFail($shoot->client_id));
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.can_retry', true);
        $this->postJson($path.'/retry')->assertAccepted()->assertJsonPath('data.status', 'queued');
        $this->getJson($path.'/preview')->assertNotFound();
    }

    public function test_recovery_renews_only_current_stale_worker_leases(): void
    {
        $shoot = $this->shoot();
        $this->file($shoot);
        $plan = $this->planService()->current($shoot);
        $plan->forceFill(['updated_at' => now()->subMinutes(22), 'status' => ShootThreeDPlan::PROCESSING])->save();

        $this->assertSame(1, $this->planService()->recover());
        $current = $this->planService()->current($shoot);
        $this->assertNotSame($plan->generation_id, $current->generation_id);
        $this->assertSame(ShootThreeDPlan::QUEUED, $current->status);
        Queue::assertPushed(GenerateShootThreeDPlan::class, fn ($job) => $job->generationId === $current->generation_id);
    }

    public function test_backfill_is_dry_run_and_disabled_shoots_never_queue(): void
    {
        config(['shoot_3d_plans.enabled' => false]);
        $shoot = $this->shoot();
        $this->file($shoot);
        Queue::assertNotPushed(GenerateShootThreeDPlan::class);
        config(['shoot_3d_plans.enabled' => true, 'shoot_3d_plans.shoot_ids' => [$shoot->id]]);
        $this->artisan('shoots:3d-plans', ['--shoot-id' => [(string) $shoot->id]])->expectsOutput("#{$shoot->id} eligible")->assertSuccessful();
        Queue::assertNotPushed(GenerateShootThreeDPlan::class);
        $this->artisan('shoots:3d-plans', ['--shoot-id' => [(string) $shoot->id], '--apply' => true])->assertSuccessful();
        Queue::assertPushed(GenerateShootThreeDPlan::class, 1);

        $another = $this->shoot();
        $this->file($another);
        $this->assertNull($this->planService()->current($another));
        Queue::assertPushed(GenerateShootThreeDPlan::class, 1);
    }

    public function test_geometry_supports_only_the_versioned_data_schema(): void
    {
        $parser = app(ThreeDPlanModel::class);
        $model = $parser->decode($this->artifact());
        $this->assertIsArray($model);
        $markup = $model;
        $markup['floors'][0]['name'] = '</script><script>markup</script>';
        $this->assertNull($parser->decode(json_encode($markup, JSON_THROW_ON_ERROR)));
        $geometry = $model;
        $geometry['floors'][0]['wallSolids'][0]['outer'][0] = [1e29, 4];
        $this->assertNull($parser->decode(json_encode($geometry, JSON_THROW_ON_ERROR)));
        $model['privateProviderCredential'] = 'irrelevant';
        $this->assertNull($parser->decode(json_encode($model, JSON_THROW_ON_ERROR)));
    }

    public function test_runtime_check_fails_closed_if_the_sandbox_is_unavailable(): void
    {
        config(['shoot_3d_plans.sandbox' => '/nonexistent/bwrap']);

        $this->assertFalse(app(ThreeDPlanConverter::class)->verifyRuntime());
        $this->artisan('shoots:3d-plans', ['--check-worker' => true])->assertFailed();
    }

    public function test_landlock_check_fails_closed_outside_an_approved_dependency_root(): void
    {
        config(['shoot_3d_plans.sandbox_mode' => 'landlock', 'shoot_3d_plans.python_path' => sys_get_temp_dir()]);

        $this->assertFalse(app(ThreeDPlanConverter::class)->verifyRuntime());
    }
}
