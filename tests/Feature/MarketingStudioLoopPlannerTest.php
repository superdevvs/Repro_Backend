<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioVideo;
use App\Models\User;
use App\Services\ReproAi\LlmClient;
use App\Services\StudioVideo\ContinuousReel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MarketingStudioLoopPlannerTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/marketing-studio/robbie/plan';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        Sanctum::actingAs(User::factory()->create(['role' => 'client', 'account_status' => 'active']));
        config([
            'marketing-studio.model' => 'gpt-4o',
            'marketing-studio.confirmed_rate_version' => config('ai_usage.pricing_version'),
            'services.openai.api_key' => 'offline-only',
        ]);
    }

    private function proposal(): array
    {
        return [
            'project_id' => (string) Str::uuid(), 'request_id' => (string) Str::uuid(), 'version' => 0,
            'format' => 'reel', 'brief' => 'Make a Milo loop with my deck as the opening shot.',
            'context' => [
                'assets' => ['Kitchen', 'Deck', 'Yard'], 'seconds' => 30, 'continuousReel' => true, 'loopTemplateId' => 1003,
            ],
        ];
    }

    public function test_the_loop_schema_preserves_eight_distinct_editorial_beats_and_pins_timing_and_photo_return(): void
    {
        $shots = [];
        foreach ([1, 0, 0, 1, 2, 2, 2, 0] as $i => $asset) {
            // Valid schema values, but deliberately wrong timings and a different last reference.
            $shots[] = ['assetIndex' => $asset, 'duration' => 5, 'title' => 'Turn '.$i, 'caption' => 'Caption '.$i,
                'motion' => 'Custom camera move '.$i, 'audio' => 'Ambient '.$i, 'transition' => 'cut'];
        }
        $plan = ['title' => 'Milo', 'summary' => 'Back to the deck.', 'accent' => '#EECC11', 'shots' => $shots];
        $this->mock(LlmClient::class)->shouldReceive('chatCompletion')->once()->withArgs(
            function ($messages, $tools, $stream, $options) {
                $schema = $options['response_format']['json_schema']['schema']['properties']['shots'];
                $this->assertSame(8, $schema['minItems']);
                $this->assertSame(8, $schema['maxItems']);
                $this->assertSame([4, 3.5, 5], $schema['items']['properties']['duration']['enum']);
                $this->assertSame(['cut'], $schema['items']['properties']['transition']['enum']);
                $this->assertStringContainsString('same assetIndex', $messages[0]['content']);
                $this->assertStringContainsString('continuous circuit', $messages[0]['content']);
                $this->assertStringContainsString('Never retrace', $messages[0]['content']);
                $this->assertStringNotContainsString('six editable five-second beats', $messages[0]['content']);

                return $options['private_media'] && ! $stream && ! $tools;
            }
        )->andReturn([
            'id' => 'chatcmpl-loop', 'model' => 'gpt-4o-2024-08-06', 'service_tier' => 'default',
            'usage' => ['prompt_tokens' => 200, 'prompt_tokens_details' => ['cached_tokens' => 0],
                'completion_tokens' => 50, 'total_tokens' => 250],
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($plan)]]],
        ]);
        $request = $this->proposal();
        $saved = $this->postJson(self::API, $request)->assertOk()->assertJsonCount(8, 'plan.shots')->json('plan.shots');
        $this->assertSame([4, 3.5, 3.5, 3.5, 3.5, 3.5, 3.5, 5], array_column($saved, 'duration'));
        $this->assertSame([1, 0, 0, 1, 2, 2, 2, 1], array_column($saved, 'assetIndex'));
        foreach (['caption', 'motion', 'audio'] as $field) {
            $this->assertSame(array_column($shots, $field), array_column($saved, $field));
        }
        $this->assertSame($saved, $this->postJson(self::API, $request)->assertOk()->json('plan.shots'));
        Queue::assertNotPushed(ProcessStudioVideo::class);
        Http::assertNothingSent();
    }

    public function test_only_the_four_reviewed_loops_are_selectable(): void
    {
        $this->mock(LlmClient::class)->shouldNotReceive('chatCompletion');
        $this->assertSame([1003, 1004, 1005, 1009], ContinuousReel::LOOP_TEMPLATES);
        foreach ([1015, 1016, 1026, 1035, 1050, 1176] as $id) {
            $data = $this->proposal();
            $data['context']['loopTemplateId'] = $id;
            $this->postJson(self::API, $data)->assertUnprocessable();
        }
        Queue::assertNotPushed(ProcessStudioVideo::class);
    }

    public function test_unapproved_or_inapplicable_loop_controls_never_reach_the_model(): void
    {
        $this->mock(LlmClient::class)->shouldNotReceive('chatCompletion');
        foreach ([
            'format' => 'book',
            'context.loopTemplateId' => 1001,
            'context.seconds' => 20,
            'context.continuousReel' => false,
            'context.assets' => [],
        ] as $key => $value) {
            $data = $this->proposal();
            data_set($data, $key, $value);
            $this->postJson(self::API, $data)->assertUnprocessable();
        }
        Queue::assertNotPushed(ProcessStudioVideo::class);
    }
}
