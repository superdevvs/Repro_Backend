<?php

namespace Tests\Feature;

use App\Jobs\BuildWalkthroughOrder;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\Shoots\WalkthroughPhotoClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class ShootWalkthroughOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    private Shoot $shoot;

    private MockInterface $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Queue::fake();
        Event::fake();
        $this->client = User::factory()->create(['role' => 'client']);
        $this->shoot = Shoot::factory()->create([
            'client_id' => $this->client->id,
            'status' => Shoot::STATUS_DELIVERED,
            'payment_status' => 'paid',
            'total_quote' => 200,
            'hero_image' => 'selected-cover',
        ]);
        Sanctum::actingAs($this->client);
        $this->classifier = $this->mock(WalkthroughPhotoClassifier::class);
        $this->classifier->allows('isConfigured')->andReturnTrue();
        $this->classifier->allows('cacheVersion')->andReturn('test-v1');
    }

    public function test_proposal_keeps_live_order_until_save_and_only_swaps_its_slots(): void
    {
        $kitchen = $this->photo('01-kitchen', ['is_cover' => true]);
        $video = $this->photo('unit-video', ['media_type' => 'video']);
        $front = $this->photo('02-front', ['media_type' => 'drone']);
        $otherUnit = $this->photo('03-other-unit');
        $original = [$kitchen->id, $video->id, $front->id, $otherUnit->id];
        $this->shoot->forceFill(['media_order_version' => 8, 'delivery_media_order' => $original])->save();
        foreach ($original as $index => $id) {
            DB::table('shoot_files')->where('id', $id)->update(['sort_order' => ($index + 1) * 10]);
        }
        $this->classifier->expects('classify')->with([$kitchen->id => 'render:01-kitchen', $front->id => 'render:02-front'])
            ->andReturn([$kitchen->id => $this->label('kitchen'), $front->id => $this->label('front_exterior')]);
        $proposal = $this->postJson($this->endpoint(), ['file_ids' => [$front->id, $kitchen->id]])->assertAccepted()
            ->assertJsonPath('status', 'queued')->json('id');
        $this->postJson($this->endpoint(), ['file_ids' => [$kitchen->id, $front->id]])->assertAccepted()->assertJsonPath('id', $proposal);
        Queue::assertPushed(BuildWalkthroughOrder::class, 1);
        $this->process($proposal);
        $this->getJson($this->endpoint($proposal))->assertOk()->assertJsonPath('status', 'ready')
            ->assertJsonPath('file_ids', [$front->id, $kitchen->id])->assertJsonMissingPath('input_ids');
        $this->assertSame(8, $this->shoot->fresh()->media_order_version);
        $this->assertSame($original, $this->shoot->fresh()->delivery_media_order);

        $this->postJson($this->endpoint($proposal.'/apply'), ['file_ids' => [$front->id, $otherUnit->id]])->assertUnprocessable();
        $this->postJson($this->endpoint($proposal.'/apply'), ['file_ids' => [$front->id, $kitchen->id]])->assertOk()
            ->assertJsonPath('media_order_version', 9)->assertJsonPath('count', 2);
        $this->assertSame([$front->id, $video->id, $kitchen->id, $otherUnit->id], $this->shoot->fresh()->delivery_media_order);
        $this->assertTrue($kitchen->fresh()->is_cover);
        $this->assertSame('selected-cover', $this->shoot->fresh()->hero_image);
        $this->assertSame([$front->id, $video->id, $kitchen->id, $otherUnit->id], $this->shoot->files()->inDeliveryOrder()->pluck('id')->all());
        $this->assertSame(20, $video->fresh()->sort_order);
        $this->assertSame(40, $otherUnit->fresh()->sort_order);
        $this->patchJson('/api/shoots/'.$this->shoot->id.'/files/reorder', ['file_ids' => $original])->assertOk()
            ->assertJsonPath('media_order_version', 10);
        $this->assertSame($original, $this->shoot->fresh()->delivery_media_order);
    }

    public function test_auto_preserves_curated_room_angles_when_capture_clocks_disagree(): void
    {
        $first = $this->photo('living-one', ['sort_order' => 30, 'metadata' => ['captured_at' => '2026:12:03 07:00:00']]);
        $second = $this->photo('living-two', ['sort_order' => 20, 'metadata' => ['captured_at' => '2026:12:03 09:00:00']]);
        $front = $this->photo('front', ['sort_order' => 40]);
        $this->shoot->forceFill(['media_order_version' => 3])->save();
        $this->classifier->expects('classify')
            ->with([$second->id => 'render:living-two', $first->id => 'render:living-one', $front->id => 'render:front'])
            ->andReturn([$first->id => $this->label('living'), $second->id => $this->label('living'), $front->id => $this->label('front_exterior')]);
        $proposal = $this->postJson($this->endpoint(), ['file_ids' => [$first->id, $second->id, $front->id]])
            ->assertAccepted()->json('id');
        $this->process($proposal);
        $this->getJson($this->endpoint($proposal))->assertOk()
            ->assertJsonPath('file_ids', [$front->id, $second->id, $first->id]);
    }

    public function test_visibility_and_cross_shoot_input_are_rejected_before_queueing(): void
    {
        $visible = $this->photo('visible');
        $hidden = $this->photo('hidden', ['is_client_hidden' => true]);
        $blocked = $this->photo('blocked', ['scan_status' => ShootFile::SCAN_STATUS_INFECTED]);
        $extra = $this->photo('extra', ['is_extra' => true]);
        $floorplan = $this->photo('plan', ['media_type' => 'floorplan']);
        $other = $this->photo('different-shoot', ['shoot_id' => Shoot::factory()->create()->id]);
        foreach ([$hidden, $blocked, $extra, $floorplan, $other] as $disallowed) {
            $this->postJson($this->endpoint(), ['file_ids' => [$visible->id, $disallowed->id]])->assertUnprocessable();
        }
        Queue::assertNotPushed(BuildWalkthroughOrder::class);
    }

    public function test_a_proposal_can_only_be_read_or_applied_by_its_requester(): void
    {
        $first = $this->photo('one');
        $second = $this->photo('two');
        $proposal = $this->postJson($this->endpoint(), ['file_ids' => [$first->id, $second->id]])->assertAccepted()->json('id');

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson($this->endpoint($proposal))->assertNotFound();
        $this->postJson($this->endpoint($proposal.'/apply'), ['file_ids' => [$first->id, $second->id]])->assertNotFound();
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->postJson($this->endpoint(), ['file_ids' => [$first->id, $second->id]])->assertForbidden();
    }

    public function test_an_uploaded_or_replaced_photo_invalidates_the_proposal_without_version_side_effects(): void
    {
        $this->classifier->allows('classify')->andReturnUsing(fn ($bytes) => array_map(fn () => $this->label('living'), $bytes));
        $first = $this->photo('one');
        $second = $this->photo('two');
        $ids = [$first->id, $second->id];
        $proposal = $this->postJson($this->endpoint(), ['file_ids' => $ids])->assertAccepted()->json('id');
        $this->process($proposal);
        $this->getJson($this->endpoint($proposal))->assertJsonPath('status', 'ready');
        $first->update(['content_version' => 2]);
        $this->postJson($this->endpoint($proposal.'/apply'), ['file_ids' => array_reverse($ids)])->assertConflict();
        $this->assertSame(0, $this->shoot->fresh()->media_order_version);

        $newProposal = $this->postJson($this->endpoint(), ['file_ids' => $ids])->assertAccepted()->json('id');
        $this->photo('new-upload');
        $this->process($newProposal);
        $this->getJson($this->endpoint($newProposal))->assertJsonPath('status', 'stale');
        $this->assertSame(0, $this->shoot->fresh()->media_order_version);
    }

    public function test_a_concurrent_manual_save_wins_and_old_preview_cannot_overwrite_it(): void
    {
        $first = $this->photo('one');
        $second = $this->photo('two');
        $ids = [$first->id, $second->id];
        $this->classifier->allows('classify')->andReturnUsing(fn ($bytes) => array_map(fn () => $this->label('living'), $bytes));
        $proposal = $this->postJson($this->endpoint(), ['file_ids' => $ids])->assertAccepted()->json('id');
        $this->process($proposal);
        $this->patchJson('/api/shoots/'.$this->shoot->id.'/files/reorder', ['file_ids' => array_reverse($ids)])->assertOk();
        $this->getJson($this->endpoint($proposal))->assertJsonPath('status', 'stale');
        $this->postJson($this->endpoint($proposal.'/apply'), ['file_ids' => $ids])->assertConflict();
        $this->assertSame(1, $this->shoot->fresh()->media_order_version);
        $this->assertSame(array_reverse($ids), $this->shoot->files()->inDeliveryOrder()->pluck('id')->all());
    }

    public function test_an_unpaid_client_uses_only_existing_watermarked_renditions(): void
    {
        $this->shoot->update(['payment_status' => 'unpaid', 'bypass_paywall' => false]);
        $this->classifier->expects('classify')->withArgs(fn (array $bytes) => array_values($bytes) === ['watermarked:one', 'watermarked:two'])
            ->andReturnUsing(fn ($bytes) => array_map(fn () => $this->label('living'), $bytes));
        $first = $this->photo('one');
        $second = $this->photo('two');
        $unavailable = $this->photo('three', ['watermarked_thumbnail_path' => null]);
        $proposal = $this->postJson($this->endpoint(), ['file_ids' => [$first->id, $second->id, $unavailable->id]])
            ->assertAccepted()->json('id');
        $this->process($proposal);
        $this->getJson($this->endpoint($proposal))->assertJsonPath('status', 'ready')->assertJsonCount(3, 'file_ids');
    }

    public function test_unchanged_thumbnail_batches_are_reused_after_a_photo_is_replaced(): void
    {
        $photos = [];
        for ($i = 1; $i <= WalkthroughPhotoClassifier::MAX_BATCH_SIZE + 1; $i++) {
            $name = sprintf('%02d', $i);
            $photos[] = $this->photo($name, ['metadata' => ['captured_at' => '2026:12:03 12:00:00']]);
        }
        $images = [];
        foreach ($photos as $photo) {
            $images[$photo->id] = 'render:'.pathinfo($photo->filename, PATHINFO_FILENAME);
        }
        $chunks = array_chunk($images, WalkthroughPhotoClassifier::MAX_BATCH_SIZE, true);
        $this->classifier->expects('classify')->twice()->with($chunks[0])
            ->andReturnUsing(fn ($batch) => array_map(fn () => $this->label('living'), $batch));
        $this->classifier->expects('classify')->once()->with($chunks[1])
            ->andReturnUsing(fn ($batch) => array_map(fn () => $this->label('living'), $batch));

        $ids = array_keys($images);
        $proposal = $this->postJson($this->endpoint(), ['file_ids' => $ids])->assertAccepted()->json('id');
        $this->process($proposal);
        $this->postJson($this->endpoint(), ['file_ids' => $ids])->assertOk()->assertJsonPath('id', $proposal);
        $photos[0]->update(['content_version' => 2]);
        $replacement = $this->postJson($this->endpoint(), ['file_ids' => $ids])->assertAccepted()->json('id');
        $this->process($replacement);
        $this->getJson($this->endpoint($replacement))->assertJsonPath('status', 'ready');
    }

    private function endpoint(string $suffix = ''): string
    {
        return '/api/shoots/'.$this->shoot->id.'/files/walkthrough-order'.($suffix === '' ? '' : '/'.$suffix);
    }

    private function process(string $proposal): void
    {
        app()->call([new BuildWalkthroughOrder($proposal), 'handle']);
    }

    private function photo(string $name, array $overrides = []): ShootFile
    {
        $prefix = 'shoots/'.$this->shoot->id;
        $thumb = "{$prefix}/thumbnails/{$name}.jpg";
        $watermarked = "{$prefix}/watermarked/{$name}.jpg";
        Storage::disk('local')->put($thumb, 'render:'.$name);
        Storage::disk('local')->put($watermarked, 'watermarked:'.$name);

        return ShootFile::create(array_replace([
            'shoot_id' => $this->shoot->id, 'uploaded_by' => $this->client->id,
            'filename' => $name.'.jpg', 'stored_filename' => $name.'.jpg', 'file_size' => 20,
            'path' => "{$prefix}/completed/{$name}.jpg", 'thumbnail_path' => $thumb,
            'watermarked_thumbnail_path' => $watermarked, 'file_type' => 'image/jpeg',
            'media_type' => 'edited', 'workflow_stage' => ShootFile::STAGE_VERIFIED,
            'scan_status' => ShootFile::SCAN_STATUS_CLEAN, 'content_version' => 1,
        ], $overrides));
    }

    private function label(string $scene): array
    {
        return ['scene' => $scene, 'confidence' => 'high'];
    }
}
