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
            'Christmas weather' => ['holiday', ['snow' => 'none', 'decorations' => 'maximum', 'style' => 'woodland'], EditGeneration::NANO, 'image/jpeg'],
            ['green-grass', ['regions' => $regions], EditRecipes::FLARE, 'image/png'],
            ['green-grass', ['regions' => $regions, 'style' => 'deep'], EditRecipes::FLARE, 'image/png'],
            ['twilight', ['style' => 'indigo'], EditRecipes::FLARE, 'image/png'],
            ['golden-hour', ['source_scene' => 'interior', 'style' => 'peach'], EditRecipes::FLARE, 'image/png'],
            ['golden-hour', ['source_scene' => 'exterior', 'style' => 'honey'], EditRecipes::NANO_21, 'image/png'],
            ['golden-hour', ['source_scene' => 'interior'], EditRecipes::FLARE, 'image/png'],
            ['golden-hour', ['source_scene' => 'exterior'], EditRecipes::NANO_21, 'image/png'],
            ['declutter', ['regions' => $regions], EditGeneration::NANO, 'image/png'],
            'declutter with reflected light cleanup' => ['declutter', ['regions' => $regions], EditGeneration::NANO, 'image/png', EditRecipes::DECLUTTER],
            ['virtual-staging', ['room_type' => 'living', 'style' => 'modern', 'regions' => $regions], 'v2', 'image/png'],
            ['virtual-staging', ['room_type' => 'living', 'style' => 'modern'], 'v2', 'image/jpeg'],
            ['extend-vertically', ['ratio' => '4:5'], EditGeneration::OUTPAINT, 'image/png'],
            ['sky-replacement', ['sky' => 'LOW_CLOUD'], 'v3', 'image/jpeg'],
        ];
    }

    #[DataProvider('approvedTools')]
    public function test_approved_recipe_produces_only_one_provider_submission(string $tool, array $options, string $model, string $mime, string $recipe = 'lightbox-v2'): void
    {
        foreach (array_keys(EditRecipes::REFERENCES) as $name) EditFiles::put(EditRecipes::referencePath($name), $this->jpeg);
        $this->fakeProviders();
        $edit = $this->row($tool, $options, ['recipe_version' => $recipe]);
        if (isset($options['regions']) || ($options['source_scene'] ?? null) === 'interior') {
            $composite = $this->mock(\App\Services\LightboxAi\EditComposite::class);
            $method = match (true) {
                $tool === 'green-grass' => 'grass',
                $recipe === EditRecipes::DECLUTTER => 'declutter',
                isset($options['regions']) => 'regions',
                default => 'lighting',
            };
            $composite->shouldReceive($method)->once()->withArgs(function ($original, $native, $regionsOrStyle = null, $automaticMask = null, $style = null) use ($options, $method) {
                if (isset($options['regions'])) $this->assertSame($options['regions'], $regionsOrStyle);
                if ($method === 'grass') $this->assertSame($options['style'] ?? null, $style);
                if ($method === 'lighting') $this->assertSame($options['style'] ?? null, $regionsOrStyle);
                $this->assertNull($automaticMask);
                $this->assertNotEmpty($original); $this->assertNotEmpty($native);
                return true;
            })->andReturn($this->png);
        }
        if ($tool === 'twilight' || ($options['source_scene'] ?? null) === 'exterior') {
            $this->mock(\App\Services\LightboxAi\EditComposite::class)->shouldReceive('exteriorLighting')->once()
                ->withArgs(fn ($source, $guide, $twilight, $style) => $source !== '' && $guide === $this->png
                    && $twilight === ($tool === 'twilight') && $style === ($options['style'] ?? null))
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
        if ($tool === 'holiday') {
            $post = Http::recorded(fn ($r) => $r->method() === 'POST')->first()[0];
            $this->assertSame('https://queue.fal.run/'.$model, $post->url());
            $source = EditFiles::disk()->get($edit->provider_state['source_preview_path']);
            $this->assertSame(['data:image/jpeg;base64,'.base64_encode($source)], $post['image_urls']);
            $this->assertStringContainsString('Remove outdoor snow', $post['prompt']);
            $this->assertStringContainsString('Rustic cedar', $post['prompt']);
            $this->assertStringContainsString('hand-carved snow sculptures depicting a sitting fox', $post['prompt']);
            $this->assertStringContainsString('The sculptures are the only snow', $post['prompt']);
        }
        if (in_array($tool, ['twilight', 'golden-hour', 'declutter', 'green-grass'], true)) {
            $post = Http::recorded(fn ($r) => $r->method() === 'POST')->first()[0];
            $this->assertSame('https://queue.fal.run/'.$model, $post->url());
            $this->assertCount(2, $post['image_urls']);
            foreach ($post['image_urls'] as $input) $this->assertStringStartsWith('data:image/jpeg;base64,', $input);
            if ($model === EditRecipes::FLARE) $this->assertSame('high', $post['quality']);
            if ($model === EditRecipes::NANO_21) $this->assertSame('4K', $post['resolution']);
            if ($tool === 'declutter') {
                $this->assertNotSame($post['image_urls'][0], $post['image_urls'][1]);
                if ($recipe === EditRecipes::DECLUTTER) {
                    $this->assertStringContainsString('reflected color spill', $post['prompt']);
                    $this->assertStringContainsString('tile and grout lines', $post['prompt']);
                    $this->assertStringContainsString('visible ends of the same rail', $post['prompt']);
                    $this->assertStringNotContainsString('Leave every area outside the outlines unchanged', $post['prompt']);
                } else {
                    $this->assertStringContainsString('Leave every area outside the outlines unchanged', $post['prompt']);
                }
            }
        }
    }

    public function test_selected_sky_is_composited_for_proof_and_clean_export_and_reuses_the_provider(): void
    {
        $this->fakeProviders();
        $regions = [[[0.05, 0.05], [0.85, 0.05], [0.8, 0.4], [0.1, 0.4]]];
        $edit = $this->row('sky-replacement', ['sky' => 'LOW_CLOUD', 'regions' => $regions], ['recipe_version' => 'lightbox-v2']);
        $composite = $this->mock(\App\Services\LightboxAi\EditComposite::class);
        foreach ([true, false] as $proof) {
            $composite->shouldReceive('sky')->once()->withArgs(fn ($source, $guide, $selected, $mask, $isProof) =>
                $source !== '' && $guide !== '' && $selected === $regions && $mask === null && $isProof === $proof)->andReturn($this->png);
        }
        $this->advance($edit);
        $edit->refresh();
        $this->assertSame('ready', $edit->status, $edit->error ?? '');
        $this->assertNull($edit->result_path);
        $this->assertCount(0, Http::recorded(fn ($r) => str_contains($r->url(), 'preview=false')));
        $path = app(EditArtifacts::class)->clean($edit);
        $this->assertSame($this->png, EditFiles::disk()->get($path));
        $this->assertSame($path, app(EditArtifacts::class)->clean($edit));
        $this->assertSame('image/png', $edit->fresh()->result_mime);
        $this->assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), 'preview=false')));
        $this->assertCount(1, Http::recorded(fn ($r) => $r->method() === 'POST'));
    }

    public static function skyOutputSizes(): array
    {
        return [[true, false, false], [true, true, false], [false, true, false], [true, true, true]];
    }

    #[DataProvider('skyOutputSizes')]
    public function test_soft_sky_matte_advertises_native_export_size_separately_from_proof_size(bool $soft, bool $cachedProof, bool $rotatedParent): void
    {
        $sourceSize = $rotatedParent ? [96, 128] : [128, 96];
        $reviewSize = $rotatedParent ? [48, 64] : [64, 48];
        $overrides = [];
        if ($rotatedParent) {
            // Some short-edge provider JPEGs retain their camera orientation.
            $exif = "Exif\0\0II".pack('vVv', 42, 8, 1).pack('vvVv', 274, 3, 1, 6).str_repeat("\0", 6);
            $rotated = substr($this->jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($this->jpeg, 2);
            EditFiles::put('rotated-parent.jpg', $rotated);
            $overrides = ['parent_id' => 100, 'provider_state' => ['source_preview_path' => 'rotated-parent.jpg']];
        }
        $edit = $this->row('sky-replacement', ['sky' => 'CLEAR', 'auto_mask' => str_repeat('e', 64)], $overrides);
        $png = imagecreatetruecolor(...$reviewSize);
        ob_start(); imagepng($png); $proof = ob_get_clean();
        $chunk = fn ($name, $content) => pack('N', strlen($content)).$name.$content.pack('N', crc32($name.$content));
        $matte = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 128, 96, 8, 0, 0, 0, 0))
            .($soft ? $chunk('tEXt', "lightbox_sky_matte\x001") : '')
            .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\x80", 128), 96))).$chunk('IEND', '');
        EditFiles::put(EditFiles::path($edit->id, 'area.png'), $matte);
        if ($cachedProof) {
            EditFiles::put(EditFiles::path($edit->id, 'proof.jpg'), EditFiles::jpeg($proof));
        } else {
            $this->fakeProviders();
            $this->mock(\App\Services\LightboxAi\EditComposite::class)->shouldReceive('sky')->once()
                ->withArgs(fn ($source, $guide, $regions, $mask, $isProof) => $mask === $matte && $isProof)->andReturn($proof);
        }
        $this->advance($edit);
        $edit->refresh();
        $this->assertSame('ready', $edit->status, $edit->error ?? '');
        $this->assertEquals($soft ? $sourceSize : $reviewSize, [$edit->width, $edit->height]);
        $this->assertSame($reviewSize, [$edit->provider_state['review_width'], $edit->provider_state['review_height']]);
        if ($cachedProof) Http::assertNothingSent();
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

    public function test_all_native_sky_styles_reach_the_provider_in_its_versioned_field(): void
    {
        foreach (['CLEAR', 'LOW_CLOUD', 'HIGH_CLOUD', 'LOW_CLOUD_LOW_SAT'] as $sky) {
            $old = EditAutoenhance::payload('sky-replacement', ['sky' => $sky], '2026-06-01');
            $this->assertTrue($old['sky_replacement']);
            $this->assertSame($sky, $old['cloud_type']);
            $this->assertArrayNotHasKey('restage', $old);
            $new = EditAutoenhance::payload('sky-replacement', ['sky' => $sky], '2026-09-02');
            $this->assertSame($sky, $new['restage']['sky']);
            $this->assertArrayNotHasKey('cloud_type', $new);
        }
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

    public static function stagingReviews(): array
    {
        return [
            'first arrangement accepted' => [['pass'], 'ready', 0],
            'one replacement accepted' => [['reject', 'pass'], 'ready', 1],
            'both arrangements unacceptable' => [['reject', 'reject'], 'failed', 1],
            'review inconclusive' => [['uncertain'], 'failed', 0],
            'accepted variation after an ambiguous submission' => [['reject', 'pass'], 'ready', 1, true],
            'classifier connection failed' => [['unavailable'], 'failed', 0],
        ];
    }

    #[DataProvider('stagingReviews')]
    public function test_staging_checks_the_finished_draft_before_consuming_a_use(array $verdicts, string $status, int $replacements, bool $lostResponse = false): void
    {
        config(['studio_providers.scene_classifier.provider' => 'gemini', 'studio_providers.scene_classifier.gemini_api_key' => 'fixture']);
        $count = 0;
        Http::fake(function (Request $r) use (&$count, $lostResponse) {
            $url = $r->url();
            if ($r->method() === 'POST') {
                $this->assertSame(1, $r['variation_count']);
                $this->assertSame(['style' => 'luxury', 'room_type' => 'kids_room'], $r['config']['add_furniture']);
                if ($url === 'https://api.virtualstagingai.app/v2/renders') return Http::response(['id' => 'same-render']);
                $this->assertSame('https://api.virtualstagingai.app/v2/renders/same-render/variations', $url);
                $count++;
                return Http::response(['variations' => []], $lostResponse ? 504 : 201);
            }
            if (str_starts_with($url, 'https://api.virtualstagingai.app/v2/renders/same-render')) {
                $items = [];
                foreach ($count ? ['first', 'next'] : ['first'] as $id) {
                    $items[] = ['type' => 'staging', 'id' => $id, 'status' => 'done', 'result' => ['url' => 'https://media.example.com/'.$id.'.jpg']];
                }
                return Http::response(['variations' => ['items' => $items]]);
            }
            $this->assertContains($url, ['https://media.example.com/first.jpg', 'https://media.example.com/next.jpg']);
            return Http::response($this->jpeg);
        });
        $reviewer = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        foreach ($verdicts as $verdict) {
            $expectation = $reviewer->shouldReceive('inspectImages')->once()->ordered()->withArgs(function ($images, $prompt) {
                $this->assertCount(5, $images);
                $this->assertStringContainsString('kids_room', $prompt);
                return true;
            });
            if ($verdict === 'unavailable') $expectation->andThrow(new \RuntimeException('Fixture transport timeout'));
            else $expectation->andReturn(['verdict' => $verdict, 'finding' => 'Fixture finding.',
                'seating' => $verdict === 'reject' ? 'missing_surface_or_broken' : 'usable', 'floor_and_room' => 'preserved']);
            if ($verdict === 'reject') {
                $reviewer->shouldReceive('inspectImages')->once()->ordered()->withArgs(fn ($images, $prompt, $schema, $confirm) => $confirm)
                    ->andReturn(['verdict' => 'reject', 'finding' => 'The chair frame encloses an empty void.',
                        'seating' => 'missing_surface_or_broken', 'floor_and_room' => 'preserved']);
            }
        }
        $edit = $this->row('virtual-staging', ['room_type' => 'kids_room', 'style' => 'luxury'], ['recipe_version' => \App\Services\LightboxAi\StagingQualityReview::RECIPE]);
        $held = \Illuminate\Support\Facades\Cache::store('database')->lock('lightbox:render:'.$edit->id, 30);
        $this->assertTrue($held->get());
        try {
            $this->advance($edit);
            Http::assertNothingSent();
        } finally {
            $held->release();
        }
        $this->advance($edit);
        if ($replacements) {
            $this->assertSame('reserved', $edit->fresh()->quota_state);
            $this->assertNull($edit->fresh()->preview_path);
        }
        for ($i = 0; $i < 4; $i++) $this->advance($edit);
        $edit->refresh();
        $this->assertSame($status, $edit->status);
        $this->assertSame($status === 'ready' ? 'consumed' : 'released', $edit->quota_state);
        $this->assertSame($status === 'ready', $edit->preview_path !== null);
        $this->assertSame($replacements, $count);
        $this->assertSame(1 + $replacements, Http::recorded(fn ($r) => $r->method() === 'POST')->count());
        $this->assertSame('first', $edit->provider_state['generation']['variation_id']);
        if ($replacements) $this->assertSame('next', $edit->provider_state['staging_replacement']['variation_id']);
    }

    public function test_interrupted_quality_check_releases_preview_without_another_review_or_generation(): void
    {
        $edit = $this->row('virtual-staging', ['room_type' => 'kids_room', 'style' => 'luxury'], [
            'recipe_version' => \App\Services\LightboxAi\StagingQualityReview::RECIPE,
            'provider_state' => ['staging_review' => ['result_sha256' => hash('sha256', $this->jpeg), 'started_at' => time()]],
        ]);
        EditFiles::put(EditFiles::path($edit->id, 'native'), $this->jpeg);
        $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class)->shouldNotReceive('inspectImages');
        $this->advance($edit);
        $this->assertSame('released', $edit->fresh()->quota_state);
        $this->assertNull($edit->fresh()->preview_path);
        Http::assertNothingSent();
    }

    public function test_a_single_geometry_objection_requires_independent_confirmation(): void
    {
        $reviewer = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $reviewer->shouldReceive('inspectImages')->once()->ordered()->withArgs(fn ($images, $prompt, $schema) => count($images) === 6)
            ->andReturn(['verdict' => 'reject', 'finding' => 'Possible changed floor.', 'seating' => 'usable', 'floor_and_room' => 'material_or_geometry_changed']);
        $reviewer->shouldReceive('inspectImages')->once()->ordered()->withArgs(fn ($images, $prompt, $schema, $confirm) => $confirm === true)
            ->andReturn(['verdict' => 'pass', 'finding' => 'A rug is on the original flooring.', 'seating' => 'usable', 'floor_and_room' => 'preserved']);
        $this->assertSame('pass', app(\App\Services\LightboxAi\StagingQualityReview::class)->inspect($this->jpeg, $this->jpeg, ['room_type' => 'living', 'style' => 'modern']));
    }

    public function test_staging_reviews_the_featured_furniture_style_only_on_the_new_recipe(): void
    {
        $class = \App\Services\LightboxAi\StagingQualityReview::class;
        $vision = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $pass = ['verdict' => 'pass', 'finding' => 'Room and furniture are consistent.', 'seating' => 'usable', 'floor_and_room' => 'preserved'];
        $review = app($class);
        foreach ($class::STYLE_NOTES as $style => $cue) {
            $vision->shouldReceive('inspectImages')->once()->withArgs(fn ($images, $prompt) => str_contains($prompt, $cue)
                && str_contains($prompt, 'two distinct televisions') && str_contains($prompt, 'claimed unsupported corner'))->andReturn($pass);
            $this->assertSame('pass', $review->inspect($this->jpeg, $this->jpeg, ['style' => $style, 'room_type' => 'living']));
        }
        $vision->shouldReceive('inspectImages')->once()->withArgs(fn ($images, $prompt) => ! str_contains($prompt, 'Typical furniture cues')
            && ! str_contains($prompt, 'two distinct televisions'))->andReturn($pass);
        $this->assertSame('pass', $review->inspect($this->jpeg, $this->jpeg, ['style' => 'coastal'], false));
        $this->assertTrue($class::appliesTo('lightbox-staging-v3'));
        $this->assertFalse($class::appliesTo('lightbox-v2'));
    }

    public function test_two_reviews_that_identify_duplicate_screens_reject_the_staging(): void
    {
        $vision = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $vision->shouldReceive('inspectImages')->twice()->withArgs(fn ($images, $prompt, $schema) =>
            count($images) === 6 && in_array('wall_screens', $schema['required'], true))
            ->andReturn(['seating' => 'usable', 'floor_and_room' => 'preserved', 'wall_screens' => 'added_duplicate',
                'verdict' => 'pass', 'finding' => 'A second television faces the same sofa.']);
        $review = app(\App\Services\LightboxAi\StagingQualityReview::class);
        $this->assertSame('reject', $review->inspect($this->jpeg, $this->jpeg, ['style' => 'modern', 'room_type' => 'living']));
    }

    public function test_staging_confirms_a_reported_missing_chair_leg_before_replacing_the_new_draft(): void
    {
        $vision = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $suspected = ['seating' => 'missing_surface_or_broken', 'floor_and_room' => 'preserved', 'detail_box' => [500, 600, 915, 950],
            'verdict' => 'reject', 'finding' => 'Front leg appears to be missing.'];
        $vision->shouldReceive('inspectImages')->once()->ordered()->andReturn($suspected);
        $vision->shouldReceive('inspectImages')->once()->ordered()->withArgs(fn ($images, $prompt, $schema, $confirm) =>
            $confirm && count($images) === 8 && str_contains($prompt, 'first ORIGINAL and then STAGED'))
            ->andReturn(['seating' => 'usable', 'floor_and_room' => 'preserved', 'verdict' => 'pass',
                'finding' => 'The front leg is visible beneath the rattan frame.']);
        $review = app(\App\Services\LightboxAi\StagingQualityReview::class);
        $options = ['style' => 'coastal', 'room_type' => 'living'];
        $this->assertSame('pass', $review->inspect($this->jpeg, $this->jpeg, $options));
        $vision->shouldReceive('inspectImages')->once()->ordered()->andReturn($suspected);
        $this->assertSame('reject', $review->inspect($this->jpeg, $this->jpeg, $options, false));
    }

    public function test_reported_missing_seat_and_changed_fixed_floor_together_trigger_replacement(): void
    {
        $vision = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $vision->shouldReceive('inspectImages')->once()->andReturn(['seating' => 'missing_surface_or_broken',
            'floor_and_room' => 'material_or_geometry_changed', 'finding' => 'The open metal chair has no seat and wood replaces carpet under the desk.',
            'detail_box' => [578, 768, 770, 948], 'verdict' => 'reject']);
        $this->assertSame('reject', app(\App\Services\LightboxAi\StagingQualityReview::class)
            ->inspect($this->jpeg, $this->jpeg, ['style' => 'luxury', 'room_type' => 'kids_room']));
    }

    public function test_a_confirmed_clean_living_room_needs_no_written_defect_explanation(): void
    {
        $vision = $this->mock(\App\Services\Studio\WorkspaceSceneClassifier::class);
        $vision->shouldReceive('inspectImages')->once()->ordered()->andReturn(['seating' => 'usable', 'floor_and_room' => 'material_or_geometry_changed',
            'finding' => 'The floor vent might be missing.', 'detail_box' => [745, 145, 775, 205], 'verdict' => 'reject']);
        $vision->shouldReceive('inspectImages')->once()->ordered()->andReturn(['seating' => 'usable', 'floor_and_room' => 'preserved',
            'finding' => '', 'detail_box' => [], 'wall_screens' => 'no_added_duplicate', 'verdict' => 'pass']);
        $this->assertSame('pass', app(\App\Services\LightboxAi\StagingQualityReview::class)
            ->inspect($this->jpeg, $this->jpeg, ['style' => 'scandinavian', 'room_type' => 'living']));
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
