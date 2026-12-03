<?php

namespace Tests\Unit;

use App\Exceptions\StudioProviderException;
use App\Services\Accounting\AiUsageRecorder;
use App\Services\ReproAi\LlmClient;
use App\Services\Shoots\WalkthroughPhotoClassifier;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Intervention\Image\ImageManager;
use Mockery;
use ReflectionProperty;
use Tests\TestCase;

class WalkthroughPhotoClassifierTest extends TestCase
{
    public function test_openai_transmits_numbered_small_images_and_maps_returned_positions_to_file_ids(): void
    {
        config([
            'studio_providers.scene_classifier.provider' => 'openai',
            'services.openai.api_key' => 'test-only',
            'services.openai.model' => 'gpt-4o',
        ]);

        $client = Mockery::mock(LlmClient::class);
        $client->shouldReceive('chatCompletion')->once()->withArgs(function (array $messages, array $tools, bool $stream, array $options): bool {
            $this->assertSame([], $tools);
            $this->assertFalse($stream);
            $this->assertSame('gpt-4o', $options['model']);
            $this->assertTrue($options['private_media']);
            $this->assertTrue($options['response_format']['json_schema']['strict']);
            $content = $messages[1]['content'];
            $this->assertSame(['type' => 'text', 'text' => 'Photo 1'], $content[0]);
            $this->assertSame(['type' => 'text', 'text' => 'Photo 2'], $content[2]);
            $this->assertSame(['type' => 'text', 'text' => 'Photo 3'], $content[4]);
            $this->assertCount(7, $content);
            foreach ([$content[1], $content[3], $content[5]] as $item) {
                $this->assertStringStartsWith('data:image/jpeg;base64,', $item['image_url']['url']);
                $image = ImageManager::gd()->read(base64_decode(explode(',', $item['image_url']['url'], 2)[1], true));
                $this->assertSame(640, $image->width());
                $this->assertSame(320, $image->height());
            }

            return true;
        })->andReturn(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode([
            'photos' => [
                ['position' => 3, 'scene' => 'living', 'confidence' => 'high', 'same_room_two_before' => true],
                ['position' => 2, 'scene' => 'bedroom', 'confidence' => 'high', 'same_room_two_before' => false],
                ['position' => 1, 'scene' => 'living', 'confidence' => 'high', 'same_room_two_before' => false],
            ],
        ])]]]]);
        $this->app->instance(LlmClient::class, $client);

        $image = (string) ImageManager::gd()->create(800, 400)->toPng();
        $labels = app(WalkthroughPhotoClassifier::class)->classify([291 => $image, 999 => 'unreadable', 417 => $image, 403 => $image]);

        $this->assertCount(3, $labels);
        $this->assertSame(['scene' => 'living', 'confidence' => 'high'], $labels[291]);
        $this->assertSame(['scene' => 'bedroom', 'confidence' => 'high'], $labels[417]);
        $this->assertSame(['scene' => 'living', 'confidence' => 'high', 'room_match' => ['anchor' => 291, 'between' => 417]], $labels[403]);
    }

    public function test_gemini_batches_requests_and_numbers_photos_again_with_each_batch(): void
    {
        config([
            'studio_providers.scene_classifier.provider' => 'gemini',
            'studio_providers.scene_classifier.gemini_api_key' => 'test-only',
            'studio_providers.scene_classifier.gemini_model' => 'gemini-3.5-flash-lite',
        ]);

        $firstBatchSize = WalkthroughPhotoClassifier::MAX_BATCH_SIZE;
        $seen = [];
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request, array $options) use (&$seen) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(45, $options['timeout']);
            $this->assertTrue($request->hasHeader('x-goog-api-key', 'test-only'));
            $this->assertSame('application/json', $request['generationConfig']['responseMimeType']);
            $parts = array_slice($request['contents'][0]['parts'], 0, -1);
            $photos = [];
            foreach (array_chunk($parts, 2) as $index => [$number, $image]) {
                $position = $index + 1;
                $this->assertSame(['text' => 'Photo '.$position], $number);
                $this->assertSame('image/jpeg', $image['inlineData']['mimeType']);
                $photos[] = ['position' => $position, 'scene' => 'unknown', 'confidence' => 'low', 'same_room_two_before' => false];
            }
            $seen[] = count($photos);

            return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
                ['thought' => true, 'text' => 'irrelevant provider reasoning'],
                ['text' => json_encode(['photos' => $photos])],
            ]]]]]);
        }]);

        $ids = range(56, 56 + $firstBatchSize);
        $image = (string) ImageManager::gd()->create(24, 12)->toJpeg();
        $labels = app(WalkthroughPhotoClassifier::class)->classify(array_fill_keys($ids, $image));

        $this->assertSame([$firstBatchSize, 1], $seen);
        $this->assertSame($ids, array_keys($labels));
        $this->assertSame(['scene' => 'unknown', 'confidence' => 'low'], $labels[end($ids)]);
        Http::assertSentCount(2);
    }

    public function test_provider_errors_are_sanitized(): void
    {
        config([
            'studio_providers.scene_classifier.provider' => 'openai',
            'services.openai.api_key' => 'test-only',
        ]);
        $client = Mockery::mock(LlmClient::class);
        $client->shouldReceive('chatCompletion')->once()->andThrow(new \RuntimeException('Untrusted provider body'));
        $this->app->instance(LlmClient::class, $client);

        try {
            app(WalkthroughPhotoClassifier::class)->classify([71 => (string) ImageManager::gd()->create(24, 12)->toJpeg()]);
            $this->fail('Provider failure should stop this proposal.');
        } catch (StudioProviderException $e) {
            $this->assertSame('The image analysis provider could not finish sorting the photos. Please retry.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    public function test_private_openai_transport_disables_redirects_and_redacts_provider_error_bodies(): void
    {
        config(['services.openai.api_key' => 'test-only', 'services.openai.model' => 'gpt-4o']);
        $client = new LlmClient;
        $handler = new MockHandler([new Response(429, [], '{"error":"private provider response"}')]);
        (new ReflectionProperty($client, 'client'))->setValue($client, new Client([
            'base_uri' => 'https://api.openai.com/v1/',
            'handler' => HandlerStack::create($handler),
        ]));
        $usage = $this->mock(AiUsageRecorder::class);
        $usage->shouldReceive('begin')->once()->andReturnNull();
        $usage->shouldReceive('finish')->once();
        Log::shouldReceive('error')->once()->with('OpenAI private media request failed', ['status' => 429, 'model' => 'gpt-4o']);

        try {
            $client->chatCompletion([['role' => 'user', 'content' => 'fixture']], [], false, ['private_media' => true]);
            $this->fail('The request should fail with a redacted error.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The image analysis provider request failed.', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertFalse($handler->getLastOptions()['allow_redirects']);
    }

    public function test_duplicate_provider_positions_fail_the_proposal(): void
    {
        config([
            'studio_providers.scene_classifier.provider' => 'openai',
            'services.openai.api_key' => 'test-only',
        ]);
        $photo = ['position' => 1, 'scene' => 'front_exterior', 'confidence' => 'high', 'same_room_two_before' => false];
        $client = Mockery::mock(LlmClient::class);
        $client->shouldReceive('chatCompletion')->once()->andReturn(['choices' => [[
            'finish_reason' => 'stop',
            'message' => ['content' => json_encode(['photos' => [$photo, $photo]])],
        ]]]);
        $this->app->instance(LlmClient::class, $client);

        $this->expectException(StudioProviderException::class);
        $this->expectExceptionMessage('Photo sorting received an invalid image analysis.');
        $image = (string) ImageManager::gd()->create(16, 8)->toJpeg();
        app(WalkthroughPhotoClassifier::class)->classify([71 => $image, 192 => $image]);
    }

    public function test_configuration_and_cache_are_specific_to_the_configured_provider_and_model(): void
    {
        config([
            'studio_providers.scene_classifier.provider' => 'gemini',
            'studio_providers.scene_classifier.gemini_api_key' => null,
            'services.openai.api_key' => 'test-only',
        ]);
        $classifier = app(WalkthroughPhotoClassifier::class);
        $this->assertFalse($classifier->isConfigured());

        config([
            'studio_providers.scene_classifier.gemini_api_key' => 'test-only',
            'studio_providers.scene_classifier.gemini_model' => 'gemini-3.5-flash-lite',
        ]);
        $this->assertTrue($classifier->isConfigured());
        $version = $classifier->cacheVersion();

        config(['studio_providers.scene_classifier.gemini_model' => 'gemini-3.1-pro-preview']);
        $this->assertNotSame($version, $classifier->cacheVersion());
    }
}
