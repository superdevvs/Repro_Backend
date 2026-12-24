<?php

namespace Tests\Integration;

use App\Models\StudioWorkspace;
use App\Services\StudioVideo\ClipPlanner;
use App\Services\StudioVideo\TimelineValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

/**
 * Cross-repository contract. Run verticals.test.ts with STUDIO_TEST_ORDERS set to an absolute
 * filename, then pass the same JSON to this test with STUDIO_TEST_ORDERS. No network or charges.
 */
class VerticalTemplateContractTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    private function orders(): array
    {
        $file = getenv('STUDIO_TEST_ORDERS');
        if (! $file) {
            $this->markTestSkipped('Pass the verticals.test.ts order export in STUDIO_TEST_ORDERS.');
        }

        return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_every_editor_template_can_be_planned_for_the_provider(): void
    {
        Http::preventStrayRequests();
        $orders = $this->orders();
        $this->assertCount(200, $orders);
        $this->assertCount(200, array_unique(array_column($orders, 'id')));
        $takes = $led = 0;
        $planner = app(ClipPlanner::class);
        foreach ($orders as $order) {
            $mediaIds = array_column($order['timeline']['variants'][0]['clips'], 'mediaId');
            $timeline = app(TimelineValidator::class)->validate($order['timeline'], $mediaIds);
            $w = new StudioWorkspace(['config' => ['timeline' => $timeline], 'media' => array_map(fn ($id) => ['id' => $id], $mediaIds)]);
            $specs = $planner->plan($w);
            $this->assertCount(count($mediaIds), $specs, $order['title']);
            $this->assertSame(array_keys($specs), array_keys($planner->plan($w)));
            $host = isset($order['timeline']['variants'][0]['clips'][0]['effect']['presenter']);
            $led += (int) $host;
            foreach (array_values($specs) as $i => $spec) {
                $takes++;
                $this->assertSame('portrait', $spec['format']);
                $this->assertSame($mediaIds[$i], $spec['start']['mediaId']);
                $this->assertSame($host, isset($spec['start']['frame']['presenter']));
                $body = ClipPlanner::clipPayload($spec, 'https://test.invalid/photo.jpg', null);
                $this->assertSame('5', $body['duration']);
                $this->assertNotEmpty(trim($body['prompt']));
                $this->assertSame(! $host, str_contains($body['prompt'], 'no people'));
                $this->assertSame(! $host, str_contains($body['negative_prompt'], 'people, faces'));
            }
        }
        $this->assertSame(1194, $takes);
        $this->assertSame(53, $led);
        Http::assertNothingSent();
    }

    public function test_all_editor_orders_complete_with_simulated_provider_and_renderer(): void
    {
        $orders = $this->orders();
        $this->assertCount(200, $orders);
        Http::preventStrayRequests();
        $this->setUpStudioVideos();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        config(['services.openai.api_key' => 'test-key']);
        $actor = $this->actor();
        $media = [];
        for ($i = 1; $i <= 10; $i++) {
            $ref = "studio/uploads/100/{$actor->id}/photo-{$i}.jpg";
            Storage::disk('public')->put($ref, $this->jpeg(270, 480, 15 * $i));
            $media[] = ['id' => 'm'.$i, 'mediaRef' => $ref];
        }

        foreach ($orders as $order) {
            $clips = $order['timeline']['variants'][0]['clips'];
            $id = $this->postJson('/api/studio/workspaces', [
                'name' => 'Template '.$order['id'], 'presetId' => 'video-editor',
                'media' => array_slice($media, 0, count($clips)),
                'config' => ['ratio' => '9:16', 'duration' => array_sum(array_column($clips, 'duration')), 'timeline' => $order['timeline']],
            ])->assertCreated()->json('data.id');
            $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1, 'requestId' => 'order-'.$order['id']])
                ->assertAccepted();
            $this->runJob($id);
            $workspace = StudioWorkspace::findOrFail($id);
            $this->assertSame('completed', $workspace->status, $order['title'].' '.(string) $workspace->error);
            $this->getJson("/api/studio/workspaces/{$id}")->assertOk()
                ->assertJsonCount(1, 'data.outputs')
                ->assertJsonPath('data.outputs.0.kind', 'video');
        }

        $this->assertCount(1194, array_filter($this->submits, fn ($payload) => isset($payload['image_url'])));
    }
}
