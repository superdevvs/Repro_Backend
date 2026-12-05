<?php

namespace Tests\Feature;

use App\Exceptions\Scanning\ClamAvUnavailable;
use App\Models\{Category, Service, Shoot, ShootDeliveryAttachment, ShootService, User};
use App\Services\Scanning\{ClamAvClient, ClamAvScanResult};
use App\Services\Shoots\ShootDeliveryAttachments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;
use ZipArchive;

class ShootDeliveryAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private const PDF = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ShootDeliveryAttachments::DISK);
        $this->mock(ClamAvClient::class, fn ($mock) => $mock->shouldReceive('scan')->andReturn(ClamAvScanResult::clean()));
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) unlink($file);
        }
        parent::tearDown();
    }

    public function test_commercial_archive_is_private_until_release_and_shoot_payment_then_downloads_exact_bytes(): void
    {
        [$shoot, $owner, $staff] = $this->shootWithCommercialService();
        Sanctum::actingAs($staff);
        $url = $this->attachmentsUrl($shoot);
        $this->getJson($url)->assertOk()->assertJsonPath('capabilities.allowed_kinds', ShootDeliveryAttachment::KINDS);

        $package = $this->zip([
            'Elevation - East.dwg' => "AC1032\0\0Drawing data",
            'floor1.dxf' => "0\nSECTION\n2\nHEADER\n0\nENDSEC\n0\nEOF\n",
            'Drawing set.pdf' => self::PDF,
        ]);
        $bytes = file_get_contents($package->getRealPath());
        $key = (string) Str::uuid();
        $id = $this->upload($shoot, $package, ShootDeliveryAttachment::CAD_ZIP, $key)
            ->assertCreated()->assertJsonPath('attachment.released_at', null)->json('attachment.id');
        $this->upload($shoot, $package, ShootDeliveryAttachment::CAD_ZIP, $key)
            ->assertOk()->assertJsonPath('attachment.id', $id);
        $this->upload($shoot, $this->zip(['another.dwg' => 'AC1032Different']), ShootDeliveryAttachment::CAD_ZIP, $key)
            ->assertConflict();
        $this->assertDatabaseCount('shoot_delivery_attachments', 1);
        $this->assertDatabaseCount('shoot_files', 0);
        $attachment = ShootDeliveryAttachment::findOrFail($id);
        $this->assertSame($bytes, Storage::disk(ShootDeliveryAttachments::DISK)->get($attachment->path));

        Sanctum::actingAs($owner);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'attachments');
        $this->getJson("$url/$id/download")->assertNotFound();
        $this->getJson('/api/shoots/'.$shoot->id)->assertOk()->assertJsonPath('data.has_released_delivery_attachments', false);
        $this->postJson("$url/$id/release")->assertForbidden();

        Sanctum::actingAs($staff);
        $this->postJson("$url/$id/release")->assertOk()->assertJsonPath('attachment.id', $id);
        $this->assertNotNull($attachment->fresh()->released_at);
        Sanctum::actingAs($owner);
        $this->getJson('/api/shoots/'.$shoot->id)->assertOk()->assertJsonPath('data.has_released_delivery_attachments', true);
        $this->getJson($url)->assertOk()->assertJsonPath('attachments.0.can_download', false);
        $this->getJson("$url/$id/download")->assertForbidden()->assertJsonPath('code', 'payment_required');

        $shoot->updateQuietly(['payment_status' => 'paid']);
        $this->getJson($url)->assertOk()->assertJsonPath('attachments.0.can_download', true);
        $response = $this->get("$url/$id/download")->assertOk()->assertDownload('cad-package.zip')
            ->assertHeader('Content-Type', 'application/zip')->assertHeader('Content-Length', (string) strlen($bytes));
        $this->assertSame($bytes, $response->streamedContent());

        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson($url)->assertForbidden();
        $this->getJson("$url/$id/download")->assertForbidden();

        Sanctum::actingAs($staff);
        $otherShoot = Shoot::factory()->create();
        $this->getJson($this->attachmentsUrl($otherShoot)."/$id/download")->assertNotFound();
        $this->deleteJson("$url/$id")->assertConflict();
        $this->deleteJson("$url/$id/release")->assertOk()->assertJsonPath('attachment.released_at', null);
        Sanctum::actingAs($owner);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'attachments');
        $this->getJson("$url/$id/download")->assertNotFound();

        Sanctum::actingAs($staff);
        $this->deleteJson("$url/$id")->assertNoContent();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'attachments');
        $this->upload($shoot, $package, ShootDeliveryAttachment::CAD_ZIP, $key)->assertConflict();
    }

    public function test_commercial_release_is_available_on_any_shoot_and_upload_checks_type_and_role(): void
    {
        $staff = User::factory()->create(['role' => 'admin']);
        $photographer = User::factory()->create(['role' => 'photographer']);
        $shoot = Shoot::factory()->create(['photographer_id' => $photographer->id, 'shoot_type' => 'standard']);
        $file = $this->file('release.pdf', self::PDF);
        Sanctum::actingAs($photographer);
        $this->upload($shoot, $file, ShootDeliveryAttachment::COMMERCIAL_RELEASE_PDF)->assertForbidden();

        Sanctum::actingAs($staff);
        $this->getJson($this->attachmentsUrl($shoot))->assertOk()
            ->assertJsonPath('capabilities.allowed_kinds', [ShootDeliveryAttachment::COMMERCIAL_RELEASE_PDF]);
        $this->upload($shoot, $file, ShootDeliveryAttachment::DELIVERY_PDF)->assertUnprocessable()->assertJsonValidationErrors('kind');
        $this->upload($shoot, $this->file('release.pdf', 'Not a PDF'), ShootDeliveryAttachment::COMMERCIAL_RELEASE_PDF)
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($shoot, $file, ShootDeliveryAttachment::COMMERCIAL_RELEASE_PDF)->assertCreated()
            ->assertJsonPath('attachment.kind', ShootDeliveryAttachment::COMMERCIAL_RELEASE_PDF);
    }

    public function test_archive_members_and_scanner_failures_leave_no_stored_attachment(): void
    {
        [$shoot, , $staff] = $this->shootWithCommercialService();
        Sanctum::actingAs($staff);
        $scanner = Mockery::mock(ClamAvClient::class);
        $scans = 0;
        $scanner->shouldReceive('scan')->times(3)->andReturnUsing(function () use (&$scans) {
            return match (++$scans) {
                1 => ClamAvScanResult::clean(),
                2 => ClamAvScanResult::infected('test fixture'),
                default => throw new ClamAvUnavailable('test scanner offline'),
            };
        });
        $this->app->instance(ClamAvClient::class, $scanner);

        $this->upload($shoot, $this->zip(['only.pdf' => self::PDF]), ShootDeliveryAttachment::CAD_ZIP)
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($shoot, $this->zip(['drawing.dwg' => 'AC1032Drawing', 'readme.txt' => 'Document']), ShootDeliveryAttachment::CAD_ZIP)
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($shoot, $this->zip(['drawing.dwg' => 'AC1032Drawing', '__MACOSX/readme.txt' => 'Document']), ShootDeliveryAttachment::CAD_ZIP)
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $valid = $this->zip(['drawing.dwg' => 'AC1032Drawing']);
        $this->upload($shoot, $valid, ShootDeliveryAttachment::CAD_ZIP)->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->upload($shoot, $valid, ShootDeliveryAttachment::CAD_ZIP)->assertServiceUnavailable();
        $this->assertDatabaseCount('shoot_delivery_attachments', 0);
        $this->assertSame([], Storage::disk(ShootDeliveryAttachments::DISK)->allFiles());
    }

    private function shootWithCommercialService(): array
    {
        $staff = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['role' => 'client']);
        $shoot = Shoot::factory()->create(['client_id' => $owner->id, 'shoot_type' => 'standard',
            'payment_status' => 'unpaid', 'total_quote' => 100, 'bypass_paywall' => false]);
        $category = Category::create(['name' => 'Commercial Services']);
        $service = Service::factory()->create(['category_id' => $category->id]);
        ShootService::create(['shoot_id' => $shoot->id, 'service_id' => $service->id, 'price' => 100, 'quantity' => 1]);

        return [$shoot, $owner, $staff];
    }

    private function attachmentsUrl(Shoot $shoot): string
    {
        return '/api/shoots/'.$shoot->id.'/delivery-attachments';
    }

    private function upload(Shoot $shoot, UploadedFile $file, string $kind, ?string $key = null)
    {
        return $this->post($this->attachmentsUrl($shoot), [
            'file' => $file,
            'kind' => $kind,
            'idempotency_key' => $key ?? (string) Str::uuid(),
        ], ['Accept' => 'application/json']);
    }

    private function zip(array $entries): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cad-upload-');
        $this->temporaryFiles[] = $path;
        $archive = new ZipArchive;
        $this->assertTrue($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $bytes) $archive->addFromString($name, $bytes);
        $archive->close();

        return new UploadedFile($path, 'cad-package.zip', null, null, true);
    }

    private function file(string $name, string $bytes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'delivery-pdf-');
        $this->temporaryFiles[] = $path;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }
}
