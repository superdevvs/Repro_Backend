<?php

namespace Tests\Feature;

use App\Jobs\ProcessLightboxAiEdit;
use App\Models\{LightboxAiEdit, ShootFile};
use App\Services\LightboxAi\{EditAccess, EditArtifacts, EditAutoenhance, EditFiles, EditGeneration, EditRecipes, EditSources, RenderEdit};
use App\Services\MediaEnhance\PhotoEnhancement;
use App\Services\Studio\HdrExposureFusion;
use App\Services\Studio\Providers\OpenAiImageProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\{Http, Schema, Storage};
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LightboxAiRenderTest extends TestCase
{
    private string $jpeg;
    private string $png;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_02_230000_create_lightbox_ai_edits.php'))->up();
        Schema::create('cache_locks', function (Blueprint $t) {
            $t->string('key')->primary(); $t->string('owner'); $t->integer('expiration');
        });
        Storage::fake('studio_media_enhancements', config('filesystems.disks.studio_media_enhancements'));
        config(['services.fal.key' => 'qa-fal', 'services.autoenhance.api_key' => 'qa-photo',
            'services.autoenhance.api_version' => '2026-09-02', 'studio_providers.virtualstagingai.api_key' => 'qa-staging']);
        $image = imagecreatetruecolor(128, 96);
        imagefilledrectangle($image, 20, 20, 88, 70, imagecolorallocate($image, 40, 160, 60));
        ob_start(); imagejpeg($image); $this->jpeg = ob_get_clean();
        ob_start(); imagepng($image); $this->png = ob_get_clean();
        Http::preventStrayRequests();
        $members = collect([$this->file(6)]);
        $this->mock(EditAccess::class)->shouldReceive('assertCurrent')->andReturn($members);
        $this->mock(PhotoEnhancement::class)->shouldReceive('readFullExposure')->andReturn($this->jpeg);
    }

    public static function tools(): array
    {
        return [
            ['green-grass', [], EditGeneration::NANO], ['virtual-staging', ['room_type' => 'living', 'style' => 'modern'], null],
            ['twilight', [], EditGeneration::NANO], ['golden-hour', [], EditGeneration::TIME_OF_DAY],
            ['extend-vertically', ['ratio' => '9:16'], EditGeneration::OUTPAINT],
            ['sky-replacement', ['sky' => 'HIGH_CLOUD'], null], ['declutter', [], EditGeneration::NANO],
        ];
    }

    #[DataProvider('tools')]
    public function test_private_output_uses_expected_provider_and_replays_without_another_submission(string $tool, array $options, ?string $model): void
    {
        $edit = $this->row($tool, $options);
        $this->fakeProviders();
        $this->advance($edit);
        $edit->refresh();
        $this->assertSame('ready', $edit->status, $edit->error ?? $edit->phase);
        $this->assertSame('consumed', $edit->quota_state);
        $this->assertTrue($edit->expires_at->greaterThan(now()->addDays(29)));
        $this->assertSame('image/jpeg', getimagesize(EditFiles::disk()->path($edit->preview_path))['mime']);
        $this->assertSame(128, $edit->provider_state['source_width']);
        $this->assertTrue(EditFiles::disk()->exists($edit->provider_state['source_preview_path']));
        $this->advance($edit);
        $posts = Http::recorded(fn (Request $req) => $req->method() === 'POST');
        $this->assertCount(in_array($tool, ['green-grass', 'twilight'], true) ? 2 : 1, $posts);
        if ($model) {
            Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === 'https://queue.fal.run/'.$model);
            $this->assertSame('f1', $edit->provider_state['generation']['id']);
        }
        if ($tool === 'golden-hour') Http::assertSent(fn ($r) => ($r['prompt'] ?? null) === 'golden hour' && str_starts_with($r['image_url'], 'data:image/jpeg;base64,'));
        if ($tool === 'virtual-staging') Http::assertSent(fn ($r) => ($r['variation_count'] ?? null) === 1 && $r['config']['add_furniture']['room_type'] === 'living');
        if ($tool === 'green-grass') Http::assertSent(fn ($r) => ($r['restage']['grass'] ?? null) === 'GREEN');
        if ($tool === 'sky-replacement') {
            Http::assertSent(fn ($r) => ($r['restage']['sky'] ?? '') === 'HIGH_CLOUD' && ! isset($r['sky_replacement']));
            $this->assertNull($edit->result_path);
            Http::assertNotSent(fn ($r) => str_contains($r->url(), 'preview=false'));
            $path = app(EditArtifacts::class)->clean($edit);
            $this->assertSame($path, app(EditArtifacts::class)->clean($edit));
            $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), '/a1/enhanced?') && str_contains($r->url(), 'preview=false')));
            $this->assertSame('a1', $edit->fresh()->provider_state['autoenhance']['id']);
        } else {
            $this->assertTrue(EditFiles::disk()->exists($edit->result_path));
            $this->assertTrue(EditFiles::disk()->exists(EditFiles::path($edit->id, 'native')));
        }
        if ($tool === 'extend-vertically') $this->assertEqualsWithDelta(9 / 16, $edit->width / $edit->height, .003);
    }

    public static function approvedTools(): array
    {
        $regions = [[[0.2, 0.2], [0.6, 0.25], [0.5, 0.7]]];
        return [
            ['twilight', [], EditRecipes::FLARE, 'image/png'],
            ['green-grass', ['regions' => $regions], EditRecipes::FLARE, 'image/png'],
            ['golden-hour', ['source_scene' => 'interior'], EditRecipes::FLARE, 'image/png'],
            ['golden-hour', ['source_scene' => 'exterior'], EditRecipes::NANO_21, 'image/png'],
            ['declutter', ['regions' => $regions], EditGeneration::NANO, 'image/png'],
            ['virtual-staging', ['room_type' => 'living', 'style' => 'modern', 'regions' => $regions], 'v2', 'image/png'],
            ['virtual-staging', ['room_type' => 'living', 'style' => 'modern'], 'v2', 'image/jpeg'],
            ['extend-vertically', ['ratio' => '4:5'], EditGeneration::OUTPAINT, 'image/png'],
            ['sky-replacement', ['sky' => 'LOW_CLOUD'], 'v3', 'image/jpeg'],
        ];
    }

    #[DataProvider('approvedTools')]
    public function test_approved_recipe_produces_only_one_provider_submission(string $tool, array $options, string $model, string $mime): void
    {
        foreach (array_keys(EditRecipes::REFERENCES) as $name) EditFiles::put(EditRecipes::referencePath($name), $this->jpeg);
        $this->fakeProviders();
        $edit = $this->row($tool, $options, ['recipe_version' => 'lightbox-v2']);
        if (isset($options['regions']) || ($options['source_scene'] ?? null) === 'interior') {
            $composite = $this->mock(\App\Services\LightboxAi\EditComposite::class);
            $method = $tool === 'green-grass' ? 'grass' : (isset($options['regions']) ? 'regions' : 'lighting');
            $composite->shouldReceive($method)->once()->withArgs(function ($original, $native, $regions = null, $automaticMask = null) use ($options) {
                if (isset($options['regions'])) $this->assertSame($options['regions'], $regions);
                $this->assertNull($automaticMask);
                $this->assertNotEmpty($original); $this->assertNotEmpty($native);
                return true;
            })->andReturn($this->png);
        }
        if ($tool === 'twilight' || ($options['source_scene'] ?? null) === 'exterior') {
            $this->mock(\App\Services\LightboxAi\EditComposite::class)->shouldReceive('exteriorLighting')->once()
                ->withArgs(fn ($source, $guide, $twilight) => $source !== '' && $guide === $this->png && $twilight === ($tool === 'twilight'))
                ->andReturn($this->png);
        }
        $this->advance($edit); $this->advance($edit);
        $edit->refresh();
        $this->assertSame('ready', $edit->status, $edit->error ?? $edit->phase);
        $this->assertSame('consumed', $edit->quota_state);
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() === 'POST'));
        $receipt = $edit->provider_state[$tool === 'sky-replacement' ? 'autoenhance' : 'generation'];
        $this->assertSame($model, $receipt['model']);
        if ($tool === 'sky-replacement') {
            Http::assertSent(fn ($r) => ($r['restage']['sky'] ?? '') === 'LOW_CLOUD' && $r['lens_correction'] === false && $r['perspective_correction'] === false);
            Http::assertSent(fn ($r) => str_contains($r->url(), 'quality=90') && str_contains($r->url(), 'preview=true'));
            $this->assertNull($edit->result_path);
        } else {
            $this->assertSame($mime, $edit->result_mime);
            $this->assertSame($mime, EditFiles::dimensions(EditFiles::disk()->get($edit->result_path))['mime']);
            $this->assertTrue(EditFiles::disk()->exists(EditFiles::path($edit->id, 'native')));
        }
        if (in_array($tool, ['twilight', 'golden-hour', 'declutter', 'green-grass'], true)) {
            $post = Http::recorded(fn ($r) => $r->method() === 'POST')->first()[0];
            $this->assertSame('https://queue.fal.run/'.$model, $post->url());
            $this->assertCount(2, $post['image_urls']);
            foreach ($post['image_urls'] as $input) $this->assertStringStartsWith('data:image/jpeg;base64,', $input);
            if ($model === EditRecipes::FLARE) $this->assertSame('high', $post['quality']);
            if ($model === EditRecipes::NANO_21) $this->assertSame('4K', $post['resolution']);
            if ($tool === 'declutter') $this->assertNotSame($post['image_urls'][0], $post['image_urls'][1]);
        }
    }

    public function test_unavailable_reference_fails_before_a_paid_request(): void
    {
        $this->assertFalse(EditRecipes::referencesReady('twilight'));
        EditFiles::put(EditRecipes::referencePath('golden-exterior'), $this->jpeg);
        $this->assertTrue(EditRecipes::referencesReady('golden-hour', 'exterior'));
        $this->assertFalse(EditRecipes::referencesReady('golden-hour', 'interior'));
        $edit = $this->row('twilight', [], ['recipe_version' => 'lightbox-v2']);
        $this->advance($edit);
        $this->assertSame('released', $edit->fresh()->quota_state);
        Http::assertNothingSent();
    }

    public function test_automatic_grass_waits_for_a_mask_before_rendering_and_never_serves_the_native_guide(): void
    {
        EditFiles::put(EditRecipes::referencePath('green-grass'), $this->jpeg);
        $this->fakeProviders();
        $edit = $this->row('green-grass', [], ['recipe_version' => 'lightbox-v2']);
        $this->mock(\App\Services\LightboxAi\LawnMask::class)->shouldReceive('detect')->twice()->andReturn(null, $this->png);
        $protected = imagecreatetruecolor(128, 96);
        imagefilledrectangle($protected, 0, 0, 60, 50, imagecolorallocate($protected, 60, 110, 40));
        ob_start(); imagepng($protected); $final = ob_get_clean();
        $this->mock(\App\Services\LightboxAi\EditComposite::class)->shouldReceive('grass')->once()
            ->withArgs(fn ($original, $guide, $polygons, $mask) => $guide === $this->png && $polygons === [] && $mask === $this->png)->andReturn($final);
        $this->advance($edit);
        Http::assertNothingSent();
        $this->advance($edit); $this->advance($edit); $edit->refresh();
        $this->assertSame('ready', $edit->status);
        $this->assertSame($final, EditFiles::disk()->get($edit->result_path));
        $this->assertSame($this->png, EditFiles::disk()->get(EditFiles::path($edit->id, 'native')));
        $this->assertSame($this->png, EditFiles::disk()->get(EditFiles::path($edit->id, 'lawn-mask.png')));
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), EditRecipes::FLARE)));
    }

    public function test_confirmed_old_model_receipt_is_polled_without_new_recipe_submission(): void
    {
        $this->fakeProviders();
        $edit = $this->row('golden-hour', [], ['recipe_version' => 'lightbox-v2', 'provider_state' => [
            'generation' => ['model' => EditGeneration::TIME_OF_DAY, 'provider' => 'fal', 'id' => 'already-issued', 'account' => hash('sha256', 'qa-fal')],
        ]]);
        $this->advance($edit);
        $this->assertSame('ready', $edit->fresh()->status);
        Http::assertNotSent(fn ($r) => $r->method() === 'POST');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/fal-ai/image-editing/requests/already-issued/status'));
    }

    public function test_unaligned_protected_edit_preserves_paid_guide_and_releases_usage_without_reposting(): void
    {
        $this->fakeProviders();
        $regions = [[[0.15, 0.2], [0.75, 0.3], [0.5, 0.8]]];
        $edit = $this->row('declutter', ['regions' => $regions], ['recipe_version' => 'lightbox-v2']);
        $this->mock(\App\Services\LightboxAi\EditComposite::class)->shouldReceive('regions')
            ->once()->andThrow(new \App\Exceptions\EnhancementInputException('No reliable registration.'));
        $this->advance($edit); $this->advance($edit);
        $edit->refresh();
        $this->assertSame('failed', $edit->status);
        $this->assertSame('released', $edit->quota_state);
        $this->assertNull($edit->result_path);
        $this->assertTrue(EditFiles::disk()->exists(EditFiles::path($edit->id, 'native')));
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() === 'POST'));
    }

    public function test_grass_processing_retry_reuses_native_guide_and_existing_receipt(): void
    {
        EditFiles::put(EditRecipes::referencePath('green-grass'), $this->jpeg);
        $this->fakeProviders();
        $edit = $this->row('green-grass', ['regions' => [[[0.1, 0.3], [0.8, 0.7], [0.3, 0.9]]]], ['recipe_version' => 'lightbox-v2']);
        $composite = $this->mock(\App\Services\LightboxAi\EditComposite::class);
        $composite->shouldReceive('grass')->once()->ordered()->andThrow(new \RuntimeException('Temporary image processing failure.'));
        $composite->shouldReceive('grass')->once()->ordered()->andReturn($this->png);
        $this->advance($edit);
        $this->assertSame('reserved', $edit->fresh()->quota_state);
        $this->assertTrue(EditFiles::disk()->exists(EditFiles::path($edit->id, 'native')));
        $this->advance($edit);
        $this->assertSame('ready', $edit->fresh()->status);
        Http::assertSentCount(4); // Submit, status, result, and private guide download.
    }

    public function test_cached_merge_uses_every_full_exposure_and_invalidates_on_changed_version(): void
    {
        $edit = $this->row('twilight');
        $members = collect([$this->file(9), $this->file(6), $this->file(8)]);
        $seen = [];
        $photo = $this->mock(PhotoEnhancement::class);
        $photo->shouldReceive('readFullExposure')->times(6)->andReturnUsing(function ($file) use (&$seen) {
            $seen[] = $file->id;
            return $this->jpeg;
        });
        $fusion = $this->mock(HdrExposureFusion::class);
        $fusion->shouldReceive('merge')->twice()->andReturnUsing(function ($sources, $edge) {
            $this->assertNull($edge);
            $this->assertCount(3, iterator_to_array($sources));
            return $this->jpeg;
        });
        $cache = app(EditSources::class);
        $first = $cache->neutral($edit, $members);
        $this->assertSame($first, $cache->neutral($edit, $members));
        $members->last()->content_version++;
        $this->assertNotSame($first, $cache->neutral($edit, $members));
        $this->assertSame([9, 6, 8, 9, 6, 8], $seen);
    }

    public function test_ambiguous_fal_submission_never_reposts_or_falls_back_and_releases_after_24_hours(): void
    {
        config(['services.openai.api_key' => 'qa-backup']);
        Http::fake(['https://queue.fal.run/*' => Http::response([], 503)]);
        $edit = $this->row('extend-vertically', ['ratio' => '4:5']);
        $this->advance($edit); $this->advance($edit); $this->advance($edit);
        $this->assertSame('reconciling', $edit->fresh()->status);
        $this->assertSame('reserved', $edit->fresh()->quota_state);
        $this->travel(25)->hours();
        $this->advance($edit);
        $this->assertCount(1, Http::recorded());
        $this->assertSame('released', $edit->fresh()->quota_state);
        $this->assertSame('fal', $edit->fresh()->provider_state['generation']['provider']);
    }

    public function test_confirmed_fal_account_rejection_before_receipt_uses_backup_once(): void
    {
        config(['services.openai.api_key' => 'qa-backup']);
        Http::fake(['https://queue.fal.run/*' => Http::response([], 402)]);
        $backup = $this->mock(OpenAiImageProvider::class);
        $backup->shouldReceive('configured')->andReturn(true);
        $backup->shouldReceive('outpaint')->once()->andReturn($this->png);
        $edit = $this->row('extend-vertically', ['ratio' => '4:5']);
        $this->advance($edit); $this->advance($edit);
        $this->assertSame('ready', $edit->fresh()->status);
        $this->assertSame('openai', $edit->fresh()->provider_state['generation']['provider']);
        Http::assertSentCount(1);
    }

    public function test_sky_child_materializes_same_parent_once_without_using_preview(): void
    {
        $this->fakeProviders();
        $parent = $this->row('sky-replacement', ['sky' => 'LOW_CLOUD']);
        $this->advance($parent);
        $child = $this->row('golden-hour', [], ['parent_id' => $parent->id]);
        $this->advance($child); $this->advance($child);
        $parent->refresh(); $child->refresh();
        $this->assertSame('ready', $child->status);
        $this->assertSame($parent->result_path, $child->provider_state['source_preview_path']);
        $this->assertNotSame($parent->preview_path, $child->provider_state['source_preview_path']);
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), '/a1/enhanced?') && str_contains($r->url(), 'preview=false')));
        $this->assertCount(2, Http::recorded(fn ($r) => $r->method() === 'POST'));
    }

    public function test_previous_autoenhance_version_emits_legacy_sky_fields(): void
    {
        $payload = EditAutoenhance::payload('sky-replacement', ['sky' => 'LOW_CLOUD'], '2026-06-01');
        $this->assertTrue($payload['sky_replacement']);
        $this->assertSame('LOW_CLOUD', $payload['cloud_type']);
        $this->assertArrayNotHasKey('restage', $payload);
    }

    private function fakeProviders(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_starts_with($url, 'https://queue.fal.run/')) {
                if ($request->method() === 'POST') return Http::response(['request_id' => 'f1']);
                if (str_ends_with($url, '/status')) return Http::response(['status' => 'COMPLETED']);
                return Http::response(['images' => [['url' => 'https://v3.fal.media/final.png']]]);
            }
            if ($url === 'https://v3.fal.media/final.png') return Http::response($this->png);
            if ($url === 'https://api.autoenhance.ai/v3/images/') return Http::response(['image_id' => 'a1', 'upload_url' => 'https://api.autoenhance.ai/upload']);
            if ($url === 'https://api.autoenhance.ai/upload') return Http::response();
            if ($url === 'https://api.autoenhance.ai/v3/images/a1') return Http::response(['status' => 'processed']);
            if (str_contains($url, '/a1/enhanced?')) return Http::response($this->jpeg);
            if ($url === 'https://api.virtualstagingai.app/v2/renders') return Http::response(['id' => 'v1']);
            if (str_contains($url, '/renders/v1?')) return Http::response(['variations' => ['items' => [
                ['id' => 'v1a', 'type' => 'staging', 'status' => 'done', 'result' => ['url' => 'https://media.example.com/room.jpg']],
            ]]]);
            if ($url === 'https://media.example.com/room.jpg') return Http::response($this->jpeg);
            $this->fail('Unexpected provider request '.strtok($url, '?'));
        });
    }

    private function file(int $id): ShootFile
    {
        return (new ShootFile)->forceFill(['id' => $id, 'content_version' => 1]);
    }

    private function row(string $tool, array $options = [], array $overrides = []): LightboxAiEdit
    {
        return LightboxAiEdit::create($overrides + ['actor_id' => 2, 'quota_owner_id' => 2, 'shoot_id' => 12, 'shoot_file_id' => 6,
            'source_version' => 1, 'source_signature' => str_repeat('a', 64), 'source_kind' => 'raw', 'source_ids' => [6],
            'tool' => $tool, 'options' => $options, 'lineage' => [], 'recipe_version' => 'lightbox-v1', 'provider_state' => [],
            'quota_bucket' => 'lifetime', 'identity_key' => str_repeat('b', 64), 'quota_state' => 'reserved', 'status' => 'queued']);
    }

    private function advance(LightboxAiEdit $edit): void
    {
        (new ProcessLightboxAiEdit($edit->id))->handle(app(RenderEdit::class));
    }
}
