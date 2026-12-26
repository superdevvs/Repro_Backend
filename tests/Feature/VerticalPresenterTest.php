<?php

namespace Tests\Feature;

use App\Services\StudioVideo\ClipPlanner;
use App\Services\StudioVideo\TimelineValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

class VerticalPresenterTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027, 1, 2));
        $this->setUpStudioVideos();
        Storage::fake('social_studio');
        config(['services.openai.api_key' => 'test-key']);
    }

    private function portrait(int $owner, int $tone = 90): string
    {
        $id = (string) Str::uuid();
        $bytes = $this->jpeg(300, 400, $tone);
        Storage::disk('social_studio')->put("{$owner}/{$id}", $bytes);
        DB::table('social_assets')->insert(['client_id' => $owner, 'id' => $id, 'size' => strlen($bytes), 'mime' => 'image/jpeg',
            'checksum' => hash('sha256', $bytes), 'name' => 'Portrait', 'created_at' => now()]);

        return $id;
    }

    private function timeline(array $presenter): array
    {
        return ['version' => 2, 'format' => 'portrait', 'framing' => 'fill', 'branding' => 'unbranded', 'resolution' => '1080p',
            'variants' => [['name' => 'Reel takes', 'clips' => [
                ['id' => 'host', 'mediaId' => 'm1', 'duration' => 5, 'effect' => ['prompt' => 'Wave at the door.', 'presenter' => $presenter]],
                ['id' => 'property', 'mediaId' => 'm2', 'duration' => 5, 'effect' => ['prompt' => 'Move toward the kitchen.']],
            ]]]];
    }

    public function test_private_reference_is_composited_before_motion_and_the_property_shot_is_unchanged(): void
    {
        $actor = $this->actor();
        $w = $this->workspace($actor);
        $ref = $this->portrait($actor->id);
        $timeline = $this->timeline(['mode' => 'portrait', 'assetId' => $ref, 'consent' => true, 'delivery' => 'Playful']);
        $this->patchJson("/api/studio/workspaces/{$w->id}", ['version' => 1, 'config' => ['ratio' => '9:16', 'timeline' => $timeline]])->assertOk();
        $this->postJson("/api/studio/workspaces/{$w->id}/generate", ['version' => $w->refresh()->version])->assertAccepted();
        $this->runJob($w->id);
        $this->assertSame('completed', $w->refresh()->status, (string) $w->error);
        $this->assertCount(3, $this->submits);
        $this->assertCount(2, $this->submits[0]['image_urls']);
        $this->assertStringContainsString('image two', $this->submits[0]['prompt']);
        $this->assertStringContainsString('Playful', $this->submits[0]['prompt']);
        $this->assertNotSame($this->uploads[0], $this->uploads[1]);
        $this->assertStringNotContainsString('no people', $this->submits[1]['prompt']);
        $this->assertStringNotContainsString('people, faces', $this->submits[1]['negative_prompt']);
        $this->assertStringContainsString('no people', $this->submits[2]['prompt']);
        $this->runJob($w->id);
        $this->assertCount(3, $this->submits);
    }

    public function test_presenter_identity_appearance_and_frame_control_clip_reuse(): void
    {
        $actor = $this->actor();
        $w = $this->workspace($actor);
        $refs = [$this->portrait($actor->id), $this->portrait($actor->id, 130)];
        $sets = [];
        foreach ([['mode' => 'male'], ['mode' => 'female'], ['mode' => 'female', 'wardrobe' => 'Linen'],
            ['mode' => 'character', 'character' => 69], ...array_map(fn ($id) => ['mode' => 'portrait', 'consent' => true, 'assetId' => $id], $refs)] as $cast) {
            $timeline = app(TimelineValidator::class)->validate($this->timeline($cast), ['m1', 'm2'], [], $actor->id);
            $w->config = ['timeline' => $timeline];
            $sets[] = app(ClipPlanner::class)->clipFingerprints($w);
        }
        $this->assertCount(count($sets), array_unique(array_column($sets, 'host')));
        $this->assertCount(1, array_unique(array_column($sets, 'property')));
    }

    public function test_invalid_and_foreign_references_cannot_be_saved_or_submitted(): void
    {
        $other = $this->actor();
        $foreign = $this->portrait($other->id);
        $u = $this->actor();
        $w = $this->workspace($u);
        $id = $this->portrait($u->id);
        foreach ([['mode' => 'portrait', 'assetId' => $id], ['mode' => 'portrait', 'assetId' => $foreign, 'consent' => true],
            ['mode' => 'portrait', 'assetId' => 'some-file', 'consent' => true], ['mode' => 'male', 'hair' => 'unsupported'],
            ['mode' => 'character', 'character' => 9876], ['mode' => 'female', 'assetId' => $id]] as $cast) {
            $this->patchJson("/api/studio/workspaces/{$w->id}", ['version' => 1, 'config' => ['timeline' => $this->timeline($cast)]])->assertUnprocessable();
        }
        $this->assertEmpty($this->submits);
        $this->assertSame(1, $w->refresh()->version);
    }
}
