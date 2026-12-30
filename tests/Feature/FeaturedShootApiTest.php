<?php

namespace Tests\Feature;

use App\Jobs\GenerateShootMediaArchiveJob;
use App\Models\FeaturedShootImage;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Jobs\ProcessUpdatedShootSideEffectsJob;
use App\Jobs\SyncShootToGoogleCalendarJob;
use App\Services\ReproApiSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeaturedShootApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Featured metadata fixtures are not downloadable media archives.
        Queue::fake([GenerateShootMediaArchiveJob::class]);
    }

    #[Test]
    public function featured_feeds_accept_the_marketing_booking_key_and_preserve_the_featured_key(): void
    {
        config([
            'services.external_booking.api_key' => 'marketing-booking-token',
            'services.repro_dashboard.api_key' => 'existing-featured-token',
        ]);

        foreach (['marketing-booking-token', 'existing-featured-token'] as $token) {
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/featured-shoot')->assertOk()->assertContent('null');
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->getJson('/api/v1/featured-shoots')->assertOk()->assertJson(['shoots' => []]);
        }
        $this->withHeader('Authorization', 'Bearer invalid-token')
            ->getJson('/api/v1/featured-shoot')->assertUnauthorized();
    }

    #[Test]
    public function featured_feeds_accept_the_configured_marketing_settings_key(): void
    {
        $this->mock(ReproApiSettingsService::class, function ($mock) {
            $mock->shouldReceive('featuredShootApiKey')->andReturnNull();
            $mock->shouldReceive('externalBookingApiKey')->andReturn('settings-marketing-token');
        });
        $this->withHeader('Authorization', 'Bearer settings-marketing-token')
            ->getJson('/api/v1/featured-shoot')->assertOk();
        $this->withHeader('Authorization', 'Bearer settings-marketing-token')
            ->getJson('/api/v1/featured-shoots')->assertOk();
    }

    #[Test]
    public function featured_shoot_endpoint_requires_the_configured_bearer_token(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);

        $this->getJson('/api/v1/featured-shoot')
            ->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer wrong-token')
            ->getJson('/api/v1/featured-shoot')
            ->assertUnauthorized();

        $this->getJson('/api/v1/featured-shoots')
            ->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer wrong-token')
            ->getJson('/api/v1/featured-shoots')
            ->assertUnauthorized();
    }

    #[Test]
    public function featured_shoot_endpoint_returns_null_when_nothing_is_featured(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);

        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/v1/featured-shoot')
            ->assertOk()
            ->assertContent('null');
    }

    #[Test]
    public function featured_shoots_endpoint_returns_an_empty_list_when_nothing_is_featured(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);

        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/v1/featured-shoots')
            ->assertOk()
            ->assertJson(['shoots' => []]);
    }

    #[Test]
    public function featured_shoot_endpoint_returns_ordered_images_and_excludes_unusable_files(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);
        Storage::fake('public');
        Storage::disk('public')->put('shoots/1/hero-a-640.webp', 'a');
        Storage::disk('public')->put('shoots/1/hero-a-1280.webp', 'a');
        Storage::disk('public')->put('shoots/1/hero-a-1920.webp', 'a');
        Storage::disk('public')->put('shoots/1/hero-b-640.webp', 'b');
        Storage::disk('public')->put('shoots/1/hero-b-1280.webp', 'b');
        Storage::disk('public')->put('shoots/1/hero-b-1920.webp', 'b');

        $uploader = User::factory()->admin()->create();
        $shoot = Shoot::factory()->create([
            'is_featured' => true,
            'address' => '123 Modern Lane',
            'city' => 'Arlington',
            'state' => 'VA',
            'featured_homepage_title' => 'Modern Arlington Townhouse',
            'featured_homepage_location' => 'Arlington, VA',
            'featured_homepage_subtitle' => 'Twilight + Drone',
            'featured_homepage_cta_label' => 'See the shoot',
            'featured_homepage_cta_href' => '/projects/modern-arlington',
            'package_name' => 'Premium Photos',
            'service_category' => 'Residential',
            'listing_type' => 'for_sale',
        ]);

        $first = $this->makeShootFile($shoot, $uploader, 'hero-a.jpg', 'shoots/1/hero-a-1920.webp');
        $second = $this->makeShootFile($shoot, $uploader, 'hero-b.jpg', 'shoots/1/hero-b-1920.webp');
        $hidden = $this->makeShootFile($shoot, $uploader, 'hidden.jpg', 'shoots/1/hidden.webp', ['is_hidden' => true]);
        $infected = $this->makeShootFile($shoot, $uploader, 'infected.jpg', 'shoots/1/infected.webp', ['scan_status' => ShootFile::SCAN_STATUS_INFECTED]);

        FeaturedShootImage::create([
            'shoot_id' => $shoot->id,
            'shoot_file_id' => $second->id,
            'sort_order' => 1,
            'alt_text' => 'Kitchen at dusk',
            'focal_point' => '45% 35%',
            'variant_640_path' => 'shoots/1/hero-b-640.webp',
            'variant_1280_path' => 'shoots/1/hero-b-1280.webp',
            'variant_1920_path' => 'shoots/1/hero-b-1920.webp',
            'width' => 1920,
            'height' => 1080,
        ]);
        FeaturedShootImage::create([
            'shoot_id' => $shoot->id,
            'shoot_file_id' => $first->id,
            'sort_order' => 2,
            'alt_text' => 'Living room at dusk',
            'focal_point' => '50% 35%',
            'variant_640_path' => 'shoots/1/hero-a-640.webp',
            'variant_1280_path' => 'shoots/1/hero-a-1280.webp',
            'variant_1920_path' => 'shoots/1/hero-a-1920.webp',
            'width' => 1920,
            'height' => 1080,
        ]);
        FeaturedShootImage::create([
            'shoot_id' => $shoot->id,
            'shoot_file_id' => $hidden->id,
            'sort_order' => 3,
        ]);
        FeaturedShootImage::create([
            'shoot_id' => $shoot->id,
            'shoot_file_id' => $infected->id,
            'sort_order' => 4,
        ]);

        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/v1/featured-shoot')
            ->assertOk()
            ->assertJsonPath('id', 'shoot_' . $shoot->id)
            ->assertJsonPath('title', 'Modern Arlington Townhouse')
            ->assertJsonPath('images.0.alt', 'Kitchen at dusk')
            ->assertJsonPath('cover_image.alt', 'Kitchen at dusk')
            ->assertJsonPath('images.0.focal', '45% 35%')
            ->assertJsonPath('images.0.sort', 1)
            ->assertJsonPath('images.1.alt', 'Living room at dusk')
            ->assertJsonCount(2, 'images')
            ->assertJsonPath('tags.0', 'Premium Photos')
            ->assertJsonPath('tags.1', 'Residential')
            ->assertJsonPath('tags.2', 'for_sale')
            ->assertJsonPath('cta.href', '/projects/modern-arlington');
    }

    #[Test]
    public function featured_feeds_sign_images_for_the_public_site_when_the_proxy_uses_another_host(): void
    {
        config([
            'services.repro_dashboard.api_key' => 'secret-token',
            'app.url' => 'https://reprodashboard.com',
            'media.download_origin' => 'https://downloads.reprodashboard.com',
            'media.read_from_r2' => false, 'media.r2_only' => false,
        ]);
        Storage::fake('public');
        $shoot = Shoot::factory()->create(['is_featured' => true]);
        $key = "shoots/{$shoot->id}/web/featured photo.webp";
        Storage::disk('public')->put($key, 'preview');
        $file = $this->makeShootFile($shoot, User::factory()->admin()->create(), 'photo.jpg', $key);
        $shoot->featuredHomepageImages()->create(['shoot_file_id' => $file->id, 'sort_order' => 1]);
        foreach (['featured-shoot' => 'images.0.url', 'featured-shoots' => 'shoots.0.cover_image.srcset.1280'] as $route => $path) {
            $url = $this->withHeader('Authorization', 'Bearer secret-token')
                ->getJson('https://proxy.example.test/api/v1/'.$route)->assertOk()->json($path);
            $this->assertStringStartsWith('https://reprodashboard.com/api/public/shoot-media/file/', $url);
            $this->assertTrue(\Illuminate\Support\Facades\URL::hasValidSignature(\Illuminate\Http\Request::create($url)));
            $this->assertSame('https://proxy.example.test', url('/'));
        }
    }

    #[Test]
    public function featured_shoots_endpoint_returns_multiple_featured_shoots(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);
        Storage::fake('public');
        Storage::disk('public')->put('shoots/1/a.webp', 'a');
        Storage::disk('public')->put('shoots/2/b.webp', 'b');

        $uploader = User::factory()->admin()->create();
        $older = Shoot::factory()->create([
            'is_featured' => true,
            'address' => '100 First Street',
            'updated_at' => now()->subMinute(),
        ]);
        $newer = Shoot::factory()->create([
            'is_featured' => true,
            'address' => '200 Second Street',
            'updated_at' => now(),
        ]);

        $olderFile = $this->makeShootFile($older, $uploader, 'older.jpg', 'shoots/1/a.webp');
        $newerFile = $this->makeShootFile($newer, $uploader, 'newer.jpg', 'shoots/2/b.webp');

        FeaturedShootImage::create([
            'shoot_id' => $older->id,
            'shoot_file_id' => $olderFile->id,
            'sort_order' => 1,
        ]);
        FeaturedShootImage::create([
            'shoot_id' => $newer->id,
            'shoot_file_id' => $newerFile->id,
            'sort_order' => 1,
        ]);

        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/v1/featured-shoots')
            ->assertOk()
            ->assertJsonCount(2, 'shoots')
            ->assertJsonPath('shoots.0.id', 'shoot_' . $newer->id)
            ->assertJsonPath('shoots.1.id', 'shoot_' . $older->id);
    }

    #[Test]
    public function featured_shoots_endpoint_caps_each_gallery_at_ten_images(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);
        Storage::fake('public');

        $uploader = User::factory()->admin()->create();
        $shoot = Shoot::factory()->create(['is_featured' => true]);

        for ($index = 1; $index <= 12; $index++) {
            $path = "shoots/1/gallery-{$index}.webp";
            Storage::disk('public')->put($path, (string) $index);
            $file = $this->makeShootFile($shoot, $uploader, "gallery-{$index}.jpg", $path);

            FeaturedShootImage::create([
                'shoot_id' => $shoot->id,
                'shoot_file_id' => $file->id,
                'sort_order' => $index,
                'alt_text' => "Gallery {$index}",
            ]);
        }

        $this->withHeader('Authorization', 'Bearer secret-token')
            ->getJson('/api/v1/featured-shoots')
            ->assertOk()
            ->assertJsonCount(10, 'shoots.0.images')
            ->assertJsonPath('shoots.0.images.0.alt', 'Gallery 1')
            ->assertJsonPath('shoots.0.images.9.alt', 'Gallery 10');
    }

    #[Test]
    public function setting_one_shoot_featured_preserves_previous_featured_shoots(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $previous = Shoot::factory()->create(['is_featured' => true]);
        $next = Shoot::factory()->create(['is_featured' => false]);

        $this->patchJson('/api/shoots/' . $next->id, ['is_featured' => true])
            ->assertOk()
            ->assertJsonPath('data.is_featured', true);

        $this->assertTrue((bool) $previous->fresh()->is_featured);
        $this->assertTrue((bool) $next->fresh()->is_featured);
    }

    #[Test]
    public function approval_saves_only_the_selected_hero_and_both_feeds_use_that_snapshot(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);
        Storage::fake('public');
        $admin = User::factory()->admin()->create();
        $rep = User::factory()->create(['role' => 'salesRep']);
        $shoot = Shoot::factory()->create(['rep_id' => $rep->id, 'address' => 'Current address']);
        $other = $this->makeShootFile($shoot, $admin, 'other.jpg', 'shoots/1/other.jpg');
        $hero = $this->makeShootFile($shoot, $admin, 'old-address.jpg', 'shoots/1/original.jpg', [
            'is_cover' => true, 'workflow_stage' => ShootFile::STAGE_VERIFIED, 'mime_type' => null,
            'thumbnail_path' => 'shoots/1/thumb.webp', 'web_path' => 'shoots/1/web.webp',
        ]);
        Storage::disk('public')->put($hero->web_path, 'web');
        Storage::disk('public')->put($hero->thumbnail_path, 'thumb');
        Queue::fake([GenerateShootMediaArchiveJob::class, ProcessUpdatedShootSideEffectsJob::class, SyncShootToGoogleCalendarJob::class]);

        Sanctum::actingAs($rep);
        $this->patchJson('/api/shoots/'.$shoot->id, ['is_featured' => true])
            ->assertOk()->assertJsonPath('data.featured_pending', true)->assertJsonCount(0, 'data.featured_homepage_images');
        Sanctum::actingAs($admin);
        $this->patchJson('/api/shoots/'.$shoot->id, ['is_featured' => true])
            ->assertOk()->assertJsonPath('data.is_featured', true)
            ->assertJsonCount(1, 'data.featured_homepage_images')
            ->assertJsonPath('data.featured_homepage_images.0.shoot_file_id', $hero->id)
            ->assertJsonPath('data.featured_homepage_images.0.alt_text', 'Current address');
        $this->assertDatabaseHas('featured_shoot_images', [
            'shoot_id' => $shoot->id, 'shoot_file_id' => $hero->id, 'sort_order' => 1,
            'variant_640_path' => $hero->thumbnail_path, 'variant_1280_path' => $hero->web_path,
            'variant_1920_path' => $hero->web_path,
        ]);
        Queue::assertNotPushed(ProcessUpdatedShootSideEffectsJob::class);
        Queue::assertNotPushed(SyncShootToGoogleCalendarJob::class);

        $hero->update(['is_cover' => false]);
        $other->update(['is_cover' => true]);
        $this->patchJson('/api/shoots/'.$shoot->id, ['is_featured' => true])->assertOk();
        $this->withHeader('Authorization', 'Bearer secret-token');
        $this->getJson('/api/v1/featured-shoot')
            ->assertOk()->assertJsonPath('id', 'shoot_'.$shoot->id)
            ->assertJsonPath('cover_image.alt', 'Current address')
            ->assertJsonPath('images.0.srcset.1280', fn ($url) => str_contains($url, 'web.webp'));
        $this->getJson('/api/v1/featured-shoots')
            ->assertOk()->assertJsonCount(1, 'shoots.0.images')
            ->assertJsonPath('shoots.0.cover_image.alt', 'Current address');
        $hero->update(['is_hidden' => true]);
        $this->getJson('/api/v1/featured-shoot')->assertOk()->assertContent('null');
        $this->getJson('/api/v1/featured-shoots')->assertOk()->assertJsonCount(0, 'shoots');
    }

    #[Test]
    public function approval_respects_gallery_order_explicit_clearing_and_unfeaturing(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $shoot = Shoot::factory()->create();
        $this->makeShootFile($shoot, $admin, 'hero.jpg', 'shoots/1/hero.jpg', ['is_cover' => true]);
        $first = $this->makeShootFile($shoot, $admin, 'first.jpg', 'shoots/1/first.jpg');
        $second = $this->makeShootFile($shoot, $admin, 'second.jpg', 'shoots/1/second.jpg');
        $uri = '/api/shoots/'.$shoot->id;
        $this->patchJson($uri, ['is_featured' => true, 'featured_homepage_images' => [
            ['shoot_file_id' => $second->id, 'sort' => 1, 'alt' => 'Selected'],
            ['shoot_file_id' => $first->id, 'sort' => 2],
        ]])->assertOk();
        $this->patchJson($uri, ['is_featured' => false])->assertOk();
        $this->patchJson($uri, ['is_featured' => true])->assertOk()
            ->assertJsonCount(2, 'data.featured_homepage_images')
            ->assertJsonPath('data.featured_homepage_images.0.alt_text', 'Selected')
            ->assertJsonPath('data.featured_homepage_images.1.shoot_file_id', $first->id);
        $this->patchJson($uri, ['is_featured' => true, 'featured_homepage_images' => []])
            ->assertOk()->assertJsonCount(0, 'data.featured_homepage_images');
        $this->patchJson($uri, ['is_featured' => false])->assertOk()->assertJsonCount(0, 'data.featured_homepage_images');
    }

    #[Test]
    public function approval_never_guesses_a_cover_or_automatically_publishes_restricted_media(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        foreach ([
            [['is_private_listing' => true], []],
            [['is_listing_hidden' => true], []],
            [['workflow_status' => Shoot::STATUS_SCHEDULED, 'status' => Shoot::STATUS_SCHEDULED], []],
            [[], ['is_cover' => false]],
            [[], ['is_client_hidden' => true]],
            [[], ['is_hidden' => true]],
            [[], ['is_extra' => true]],
            [[], ['workflow_stage' => ShootFile::STAGE_TODO]],
            [[], ['media_type' => 'raw']],
            [[], ['media_type' => 'video']],
            [[], ['media_type' => 'floorplan']],
            [[], ['metadata' => ['reference_only' => true]]],
            [[], ['metadata' => ['requires_release_review' => true]]],
            [[], ['scan_status' => ShootFile::SCAN_STATUS_QUARANTINED]],
            [[], ['web_path' => null, 'thumbnail_path' => null]],
        ] as [$attributes, $file]) {
            $shoot = Shoot::factory()->create($attributes);
            $this->makeShootFile($shoot, $admin, 'photo.jpg', 'shoots/1/photo.jpg', $file + ['is_cover' => true]);
            $this->patchJson('/api/shoots/'.$shoot->id, ['is_featured' => true])
                ->assertOk()->assertJsonPath('data.is_featured', true)->assertJsonCount(0, 'data.featured_homepage_images');
        }
    }

    #[Test]
    public function featured_homepage_images_accepts_ten_images(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $shoot = Shoot::factory()->create();
        $files = collect(range(1, 10))->map(
            fn (int $index) => $this->makeShootFile($shoot, $admin, "project-{$index}.jpg", "shoots/1/project-{$index}.webp")
        );

        $this->patchJson('/api/shoots/' . $shoot->id, [
            'featured_homepage_images' => $files
                ->map(fn (ShootFile $file, int $index) => [
                    'shoot_file_id' => $file->id,
                    'sort' => $index + 1,
                ])
                ->values()
                ->all(),
        ])
            ->assertOk()
            ->assertJsonCount(10, 'data.featured_homepage_images');
    }

    #[Test]
    public function invalid_homepage_images_are_rejected_without_erasing_the_existing_gallery(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $shoot = Shoot::factory()->create(['featured_homepage_title' => 'Existing title']);
        $existing = $this->makeShootFile($shoot, $admin, 'existing.jpg', 'shoots/1/existing.webp');
        FeaturedShootImage::create(['shoot_id' => $shoot->id, 'shoot_file_id' => $existing->id, 'sort_order' => 1]);

        $invalidFiles = [
            $this->makeShootFile($shoot, $admin, 'raw.jpg', 'shoots/1/raw.jpg', ['workflow_stage' => 'uploaded']),
            $this->makeShootFile($shoot, $admin, 'hidden.jpg', 'shoots/1/hidden.jpg', ['is_hidden' => true]),
            $this->makeShootFile($shoot, $admin, 'quarantined.jpg', 'shoots/1/quarantined.jpg', ['scan_status' => ShootFile::SCAN_STATUS_QUARANTINED]),
            $this->makeShootFile($shoot, $admin, 'failed.jpg', 'shoots/1/failed.jpg', ['scan_status' => ShootFile::SCAN_STATUS_FAILED]),
            $this->makeShootFile($shoot, $admin, 'clip.mp4', 'shoots/1/clip.mp4', ['mime_type' => 'video/mp4', 'file_type' => 'video/mp4', 'media_type' => 'video']),
            $this->makeShootFile(Shoot::factory()->create(), $admin, 'other.jpg', 'shoots/other/other.jpg'),
        ];

        foreach ($invalidFiles as $invalid) {
            $this->patchJson('/api/shoots/' . $shoot->id, [
                'featured_homepage_title' => 'Must roll back',
                'featured_homepage_images' => [['shoot_file_id' => $invalid->id, 'sort' => 1]],
            ])->assertUnprocessable()->assertJsonValidationErrors('featured_homepage_images.0.shoot_file_id');

            $this->assertSame('Existing title', $shoot->fresh()->featured_homepage_title);
            $this->assertSame([$existing->id], $shoot->featuredHomepageImages()->pluck('shoot_file_id')->all());
        }
    }

    #[Test]
    public function reordered_homepage_cover_is_returned_first_by_the_public_feed(): void
    {
        config(['services.repro_dashboard.api_key' => 'secret-token']);
        Storage::fake('public');
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $shoot = Shoot::factory()->create(['is_featured' => true]);
        $images = collect(range(1, 3))->map(function ($number) use ($shoot, $admin) {
            $path = 'shoots/1/cover-' . $number . '.webp';
            Storage::disk('public')->put($path, (string) $number);
            return $this->makeShootFile($shoot, $admin, 'cover-' . $number . '.jpg', $path);
        });

        $this->patchJson('/api/shoots/' . $shoot->id, [
            'featured_homepage_images' => [
                ['shoot_file_id' => $images[2]->id, 'sort' => 1, 'alt' => 'Chosen cover', 'focal' => '40% 30%'],
                ['shoot_file_id' => $images[0]->id, 'sort' => 2, 'alt' => 'First gallery image'],
                ['shoot_file_id' => $images[1]->id, 'sort' => 3, 'alt' => 'Second gallery image'],
            ],
        ])->assertOk()->assertJsonCount(3, 'data.featured_homepage_images');

        $this->withHeader('Authorization', 'Bearer secret-token')->getJson('/api/v1/featured-shoots')
            ->assertOk()->assertJsonPath('shoots.0.cover_image.alt', 'Chosen cover')
            ->assertJsonPath('shoots.0.cover_image.focal', '40% 30%')
            ->assertJsonPath('shoots.0.images.1.alt', 'First gallery image')
            ->assertJsonCount(3, 'shoots.0.images');
    }

    #[Test]
    public function homepage_marketing_changes_do_not_queue_booking_notifications_or_calendar_sync(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $shoot = Shoot::factory()->create();
        $file = $this->makeShootFile($shoot, $admin, 'cover.jpg', 'shoots/1/cover.webp');
        Queue::fake([ProcessUpdatedShootSideEffectsJob::class, SyncShootToGoogleCalendarJob::class]);

        foreach ([
            ['featured_homepage_images' => [['shoot_file_id' => $file->id, 'sort' => 1]]],
            ['is_featured' => true, 'featured_homepage_title' => 'Public title', 'featured_homepage_location' => 'Arlington, VA'],
            ['featured_homepage_subtitle' => 'Photos and video', 'featured_homepage_cta_label' => 'View project', 'featured_homepage_cta_href' => '/projects/example'],
        ] as $payload) {
            $this->patchJson('/api/shoots/' . $shoot->id, $payload)->assertOk();
        }

        Queue::assertNotPushed(ProcessUpdatedShootSideEffectsJob::class);
        Queue::assertNotPushed(SyncShootToGoogleCalendarJob::class);
    }

    #[Test]
    public function booking_edits_still_queue_side_effects_when_combined_with_marketing_changes(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);
        $shoot = Shoot::factory()->create();
        Queue::fake([ProcessUpdatedShootSideEffectsJob::class, SyncShootToGoogleCalendarJob::class]);

        $this->patchJson('/api/shoots/' . $shoot->id, [
            'featured_homepage_title' => 'Public title',
            'notes' => 'Updated appointment instructions',
        ])->assertOk();

        Queue::assertPushed(ProcessUpdatedShootSideEffectsJob::class);
        Queue::assertPushed(SyncShootToGoogleCalendarJob::class);
    }

    private function makeShootFile(Shoot $shoot, User $uploader, string $filename, string $path, array $overrides = []): ShootFile
    {
        return ShootFile::create(array_merge([
            'shoot_id' => $shoot->id,
            'filename' => $filename,
            'stored_filename' => $filename,
            'path' => $path,
            'storage_path' => $path,
            'thumbnail_path' => $path,
            'web_path' => $path,
            'file_type' => 'image/webp',
            'mime_type' => 'image/webp',
            'media_type' => 'image',
            'file_size' => 1234,
            'scan_status' => ShootFile::SCAN_STATUS_CLEAN,
            'uploaded_by' => $uploader->id,
            'workflow_stage' => ShootFile::STAGE_COMPLETED,
            'metadata' => ['width' => 1920, 'height' => 1080],
        ], $overrides));
    }
}
