<?php

namespace Tests\Feature;

use App\Jobs\{IngestIguideAssetsJob, IngestIguideThreeDArchive};
use App\Models\{Shoot, ShootFile, ShootThreeDPlanArchive, User};
use App\Services\IguideService;
use App\Services\Scanning\{ClamAvClient, ClamAvScanResult};
use App\Services\Shoots\{IguideThreeDArchive, ReviewedThreeDPlan, ThreeDPlanSources};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{Http, Queue, Storage};
use Illuminate\Support\Testing\Fakes\QueueFake;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

final class IguideThreeDArchiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['shoot_3d_plans.enabled' => true]);
        Queue::fake();
        Storage::fake('shoot_3d_plans');
        Http::preventStrayRequests();
    }

    public function test_current_private_scanned_svg_is_selected_only_at_its_pdf_scope_and_view_revision(): void
    {
        $shoot = $this->shoot();
        $pdf = $this->makePdf($shoot);
        $sources = app(ThreeDPlanSources::class);
        $before = $sources->select($shoot);
        $this->assertNull($before['svg']);
        $this->assertSame([$pdf->id], array_map(fn ($file) => $file->id, $before['files']));

        $zip = $this->zip();
        Http::fake(['https://youriguide.com/synthetic-home/doc/svg.zip?*' => Http::response($zip, 200)]);
        $scanner = $this->mock(ClamAvClient::class);
        $scanner->shouldReceive('scan')->once()->andReturnUsing(function ($stream, int $timeout) use ($zip) {
            $this->assertIsResource($stream);
            $this->assertSame($zip, stream_get_contents($stream));
            $this->assertSame(20, $timeout);

            return ClamAvScanResult::clean();
        });

        $archive = $this->receive($shoot);
        $this->assertNull($sources->select($shoot)['svg']);
        app(IguideThreeDArchive::class)->ingest($shoot->id, $archive->revision);
        $archive->refresh();
        $selected = $sources->select($shoot);
        $this->assertNotSame($before['fingerprint'], $selected['fingerprint']);
        $this->assertSame(hash('sha256', $zip), $selected['svg']['sha256']);
        $this->assertSame($pdf->id, $selected['files'][0]->id);
        $this->assertSame(['height' => 2670], $selected['svg']['metadata']['floors'][0]['rooms'][0]['wallSegments'][0]);
        $this->assertSame($zip, Storage::disk('shoot_3d_plans')->get($selected['svg']['path']));
        $this->assertSame('https://youriguide.com/synthetic-home/doc/svg.zip', $archive->url);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(),
            'https://youriguide.com/synthetic-home/doc/svg.zip?accessToken='));

        $archive->update(['shoot_service_id' => 99999]);
        $this->assertSame($before['fingerprint'], $sources->select($shoot)['fingerprint']);
        $archive->update(['shoot_service_id' => null, 'view_id' => 'stale-view']);
        $this->assertNull($sources->select($shoot)['svg']);
    }

    public function test_tainted_source_or_wrong_provider_route_cannot_replace_pdf_fallback(): void
    {
        $shoot = $this->shoot();
        $this->makePdf($shoot);
        $bad = $this->payload() + ['ignored' => true];
        $bad['svg_zip_url'] = 'https://youriguide.com.invalid/synthetic-home/doc/svg.zip';
        app(IguideThreeDArchive::class)->observe($shoot, $bad);
        $this->assertDatabaseCount('shoot_3d_plan_archives', 0);
        Queue::assertNotPushed(IngestIguideThreeDArchive::class);

        $archive = $this->receive($shoot);
        Http::fake(['https://youriguide.com/synthetic-home/doc/svg.zip?*' => Http::response($this->zip(), 200)]);
        $this->mock(ClamAvClient::class)->shouldReceive('scan')->once()->andReturn(ClamAvScanResult::infected('synthetic'));
        app(IguideThreeDArchive::class)->ingest($shoot->id, $archive->revision);

        $this->assertNull($archive->fresh()->archive_sha256);
        $this->assertNull(app(ThreeDPlanSources::class)->select($shoot)['svg']);
        $this->assertSame([], Storage::disk('shoot_3d_plans')->allFiles());
    }

    public function test_a_document_signed_for_the_same_provider_route_works_without_a_separate_view_token(): void
    {
        $shoot = $this->shoot(['iguide_data' => ['iguide_alias' => 'synthetic-home', 'default_view_id' => 'view1']]);
        $payload = $this->payload();
        unset($payload['authtoken']);
        $signed = 'https://youriguide.com/synthetic-home/doc/svg_en.zip?authtoken='.$this->token();
        $payload['svg_zip_url'] = $signed;
        Http::fake([$signed => Http::response($this->zip(), 200)]);
        $this->mock(ClamAvClient::class)->shouldReceive('scan')->once()->andReturn(ClamAvScanResult::clean());

        app(IguideService::class)->applyShootData($shoot, $payload, trustedProvider: true);
        $record = ShootThreeDPlanArchive::findOrFail($shoot->id);
        app(IguideThreeDArchive::class)->ingest($shoot->id, $record->revision);

        $this->assertNotNull($record->fresh()->archive_sha256);
        $this->assertSame('https://youriguide.com/synthetic-home/doc/svg_en.zip', $record->url);
        Http::assertSent(fn (Request $request) => $request->url() === $signed);
    }

    public function test_raw_untrusted_provider_payload_does_not_queue_a_native_archive(): void
    {
        $shoot = $this->shoot();
        app(IguideService::class)->applyShootData($shoot, $this->payload());
        Queue::assertNotPushed(IngestIguideThreeDArchive::class);
        $this->assertDatabaseCount('shoot_3d_plan_archives', 0);
    }

    public function test_native_queue_failure_preserves_authenticated_webhook_and_pdf_ingest(): void
    {
        config(['services.iguide.webhook_secret' => '', 'services.iguide.webhook_token' => 'synthetic-webhook-token']);
        $shoot = $this->shoot(['service_category' => 'iGUIDE', 'iguide_work_order_id' => 'synthetic-work']);
        $failingQueue = new class(app()) extends QueueFake
        {
            public int $nativeAttempts = 0;

            public function push($job, $data = '', $queue = null)
            {
                if ($job instanceof IngestIguideThreeDArchive) {
                    $this->nativeAttempts++;

                    throw new RuntimeException('synthetic queue failure');
                }

                return parent::push($job, $data, $queue);
            }
        };
        Queue::swap($failingQueue);
        $this->postJson('/iguide_webhook.php?token=synthetic-webhook-token', [
            'type' => 'ready', 'iguideId' => 'property1', 'iguideAlias' => 'synthetic-home',
            'defaultViewId' => 'view1', 'workOrderId' => 'synthetic-work', 'authtoken' => $this->token(),
            'urls' => [
                'publicUrl' => 'https://youriguide.com/synthetic-home/',
                'mediaUrls' => ['en' => [
                    'svgZip' => 'https://youriguide.com/synthetic-home/doc/svg.zip',
                    'pdfImperial' => 'https://youriguide.com/synthetic-home/doc/floorplan_imperial.pdf',
                ]],
            ],
            'summary' => $this->payload()['summary'],
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, $failingQueue->nativeAttempts);
        $this->assertSame('ready', data_get($shoot->fresh()->iguide_data, 'delivery_readiness.state'));
        Queue::assertPushed(IngestIguideAssetsJob::class,
            fn (IngestIguideAssetsJob $job) => $job->shootId === $shoot->id
                && $job->floorplans[0]['asset_key'] === 'pdf_imperial');
        Http::assertNothingSent();
    }

    public function test_exact_reviewed_property_is_not_regenerated_or_enriched(): void
    {
        $shoot = $this->shoot(['id' => ReviewedThreeDPlan::SHOOT_ID]);
        $this->makePdf($shoot);
        app(IguideService::class)->applyShootData($shoot, $this->payload(), trustedProvider: true, eventRevision: 'ready-v1');

        $this->assertNull(app(ThreeDPlanSources::class)->select($shoot));
        $this->assertDatabaseCount('shoot_3d_plan_archives', 0);
        Queue::assertNotPushed(IngestIguideThreeDArchive::class);
    }

    private function receive(Shoot $shoot): ShootThreeDPlanArchive
    {
        app(IguideService::class)->applyShootData($shoot, $this->payload(), trustedProvider: true, eventRevision: 'ready-v1');
        $archive = ShootThreeDPlanArchive::findOrFail($shoot->id);
        Queue::assertPushed(IngestIguideThreeDArchive::class,
            fn (IngestIguideThreeDArchive $job) => $job->shootId === $shoot->id
                && $job->revision === $archive->revision && $job->queue === config('shoot_3d_plans.queue'));

        return $archive;
    }

    private function shoot(array $overrides = []): Shoot
    {
        $user = User::factory()->create(['role' => 'client']);

        return Shoot::withoutEvents(fn () => Shoot::factory()->create($overrides + [
            'client_id' => $user->id, 'status' => 'scheduled', 'shoot_type' => 'standard', 'service_category' => 'iGUIDE',
            'iguide_property_id' => 'property1',
            'iguide_data' => ['iguide_alias' => 'synthetic-home', 'default_view_id' => 'view1', 'authtoken' => $this->token()],
        ]));
    }

    private function makePdf(Shoot $shoot): ShootFile
    {
        $path = "shoots/{$shoot->id}/floorplans/plan.pdf";

        return ShootFile::create([
            'shoot_id' => $shoot->id, 'uploaded_by' => $shoot->client_id, 'media_type' => 'floorplan',
            'filename' => 'plan.pdf', 'stored_filename' => 'plan.pdf', 'path' => $path, 'storage_path' => $path,
            'file_type' => 'application/pdf', 'mime_type' => 'application/pdf', 'file_size' => 1000,
            'scan_status' => ShootFile::SCAN_STATUS_CLEAN, 'workflow_stage' => ShootFile::STAGE_COMPLETED,
            'metadata' => [
                'source' => 'iguide', 'provider_identity' => 'property1',
                'iguide_asset_key' => 'pdf_imperial', 'provider_content_sha256' => hash('sha256', 'synthetic-pdf'),
            ],
        ]);
    }

    private function payload(): array
    {
        return [
            'property_id' => 'property1', 'default_view_id' => 'view1', 'iguide_alias' => 'synthetic-home',
            'svg_zip_url' => 'https://youriguide.com/synthetic-home/doc/svg.zip?accessToken=private',
            'delivery_readiness' => ['state' => 'ready'], 'authtoken' => $this->token(),
            'summary' => ['buildings' => [['floors' => [[
                'id' => 1, 'name' => 'Main floor', 'finishedArea' => 30_000_000, 'rooms' => [[
                    'id' => 1, 'type' => 'Bedroom', 'name' => 'Bedroom', 'area' => 15_000_000,
                    'wallSegments' => [['height' => 2670, 'length' => 1000]],
                ]],
            ]]]]],
        ];
    }

    private function token(): string
    {
        return 'x.'.rtrim(strtr(base64_encode(json_encode(['exp' => time() + 2000])), '+/', '-_'), '=').'.x';
    }

    private function zip(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'three-d-svg-');
        try {
            $zip = new ZipArchive;
            $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $zip->addFromString('floor_imperial_en_1.svg', '<svg xmlns="http://www.w3.org/2000/svg" id="floor1"/>');
            $zip->close();

            return file_get_contents($file);
        } finally {
            unlink($file);
        }
    }
}
