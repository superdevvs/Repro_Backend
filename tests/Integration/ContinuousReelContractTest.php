<?php

namespace Tests\Integration;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\StudioVideo\ClipPlanner;
use App\Services\StudioVideo\ContinuousReel;
use App\Services\StudioVideo\TimelineValidator;
use App\Services\StudioVideo\VideoPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Accepts the frontend's continuous.test.tsx timeline export. No media or provider calls. */
class ContinuousReelContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_editor_and_server_agree_on_every_continuous_order(): void
    {
        $file = getenv('STUDIO_TEST_CONTINUOUS_ORDERS');
        if (! $file) {
            $this->markTestSkipped('Set STUDIO_TEST_CONTINUOUS_ORDERS to the frontend contract export.');
        }
        Http::preventStrayRequests();
        Queue::fake();
        config(['filesystems.disks.studio_reels.root' => Storage::fake('studio_reels')->path('')]);
        $user = User::factory()->create(['role' => 'client', 'account_status' => 'active']);
        $shoot = Shoot::factory()->create([
            'client_id' => $user->id, 'status' => 'completed', 'workflow_status' => 'delivered',
            'admin_verified_at' => now(), 'completed_at' => now(), 'total_quote' => 0, 'payment_status' => 'paid',
        ]);
        $plan = ShootFile::unguarded(fn () => ShootFile::create([
            'id' => 99,
            'shoot_id' => $shoot->id, 'filename' => 'plan.png', 'stored_filename' => 'plan.png',
            'path' => 'demo/plan.png', 'file_type' => 'image/png', 'mime_type' => 'image/png', 'file_size' => 1000,
            'media_type' => 'floorplan', 'uploaded_by' => $user->id, 'workflow_stage' => ShootFile::STAGE_VERIFIED,
            'scan_status' => 'clean', 'is_hidden' => false,
        ]));
        // A verified shoot fixture schedules an unrelated archive. Isolate the
        // ordering phase so any job dispatched by the compiler fails this check.
        Queue::fake();
        $orders = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(201, $orders);
        $this->assertCount(19, ContinuousReel::PLAN_TEMPLATES);
        $ids = $pool = $loops = [];
        foreach ($orders as $input) {
            $id = $input['continuousReel']['templateId'];
            $ids[] = $id;
            $loop = $input['continuousReel']['loop'] ?? false;
            if ($loop) {
                $loops[] = $id;
                $this->assertCount(8, $input['continuousReel']['beats']);
                $this->assertSame($input['variants'][0]['clips'][0]['mediaId'], $input['variants'][0]['clips'][7]['mediaId']);
            } elseif (($id >= 1089 && $id <= 1098) || $id >= 1126) {
                $this->assertCount(6, $input['continuousReel']['beats'], "Six scenes for {$id}");
            }
            $expectedPlan = in_array($id, ContinuousReel::PLAN_TEMPLATES, true);
            $this->assertSame($expectedPlan, isset($input['continuousReel']['floorplanMediaId']), "Plan required for {$id}");
            if ($expectedPlan) {
                $this->assertSame('file:99', $input['continuousReel']['floorplanMediaId']);
            }
            $photos = array_values(array_unique(array_column($input['variants'][0]['clips'], 'mediaId')));
            $media = array_map(fn ($ref, $i) => ['id' => $ref, 'fileId' => $i + 100, 'shootId' => $shoot->id], $photos, array_keys($photos));
            $timeline = app(TimelineValidator::class)->validate($input, $photos);
            $this->assertSame($timeline, app(TimelineValidator::class)->validate(json_decode(json_encode($timeline), true), $photos));
            ContinuousReel::assertSources($timeline, $media, $user);
            $workspace = new StudioWorkspace(['config' => ['timeline' => $timeline], 'media' => $media]);
            $specs = app(ClipPlanner::class)->plan($workspace);
            $this->assertCount(1, $specs);
            $pricing = app(VideoPricing::class)->quote($workspace);
            $this->assertSame(1, $pricing['aiClips'], "One paid master for {$id}");
            $this->assertSame(1, $pricing['versions']);
            $this->assertSame(0, $pricing['extendedPhotos']);
            $spec = reset($specs);
            if ($id === 1005) {
                $pool[] = $spec['prompt'];
                $this->assertStringContainsString('one friendly living pet crocodile', $spec['prompt']);
            }
            $this->assertSame(ContinuousReel::MODEL, $spec['model']);
            $this->assertSame($photos, $spec['references']);
            $this->assertSame($expectedPlan ? $plan->id : null, $spec['floorplan']);
            $this->assertSame([$input['variants'][0]['clips'][0]['id']], $spec['clipIds']);
            $this->assertLessThanOrEqual(32000, mb_strlen($spec['prompt']));
            $this->assertStringContainsString($input['continuousReel']['direction'], $spec['prompt']);
            $this->assertSame($loop, isset($spec['returnPrompt']));
            if ($loop) {
                $this->assertStringContainsString('–25s @Image', $spec['prompt']);
                $this->assertStringNotContainsString('–30s @Image', $spec['prompt']);
                $this->assertStringContainsString('@Image2', $spec['returnPrompt']);
            }
            foreach ($input['variants'][0]['clips'] as $index => $clip) {
                $this->assertStringContainsString($clip['effect']['prompt'], $spec[$loop && $index === 7 ? 'returnPrompt' : 'prompt']);
            }
        }
        $this->assertEqualsCanonicalizing([...range(1001, 1200), 1005], $ids);
        $this->assertCount(2, array_unique($pool));
        $this->assertEqualsCanonicalizing(ContinuousReel::LOOP_TEMPLATES, $loops);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
