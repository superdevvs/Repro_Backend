<?php

namespace Tests\Feature;

use App\Models\StudioWorkspace;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The Listing Studio video editor saves its draft as a validated timeline on a Studio workspace. */
class StudioVideoEditorWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        Storage::fake('local');
        config(['studio_uploads.disk' => 'public', 'studio_videos.enabled' => true]);
    }

    public function test_editor_preset_is_hidden_and_rejected_while_the_flag_is_off(): void
    {
        config(['studio_videos.enabled' => false]);
        $user = $this->actor();
        $this->getJson('/api/studio/workspaces/capabilities')->assertOk()
            ->assertJsonPath('data.presets.video-editor.ready', false);
        $this->postJson('/api/studio/workspaces', $this->payload($user))->assertNotFound();
        $this->assertSame(0, StudioWorkspace::count());
    }

    public function test_timeline_is_validated_saved_and_replaced_whole_on_update(): void
    {
        $user = $this->actor();
        $this->getJson('/api/studio/workspaces/capabilities')->assertOk()
            ->assertJsonPath('data.presets.video-editor.ready', true);

        $created = $this->postJson('/api/studio/workspaces', $this->payload($user))->assertCreated()
            ->assertJsonPath('data.presetId', 'video-editor')
            ->assertJsonPath('data.config.timeline.version', 2)
            ->assertJsonCount(3, 'data.config.timeline.variants.0.clips');
        $id = $created->json('data.id');

        // Removing a clip must not leave the old third clip behind (no deep merge of lists).
        $timeline = $this->timeline();
        array_pop($timeline['variants'][0]['clips']);
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 1, 'config' => ['timeline' => $timeline]])->assertOk()
            ->assertJsonCount(2, 'data.config.timeline.variants.0.clips')
            ->assertJsonPath('data.config.timeline.variants.0.clips.1.mediaId', 'm2');

        $bad = $this->timeline();
        $bad['variants'][0]['clips'][0]['mediaId'] = 'not-in-project';
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 2, 'config' => ['timeline' => $bad]])->assertUnprocessable();
    }

    public function test_video_audio_uploads_can_only_be_selected_in_their_own_project(): void
    {
        Storage::fake('studio_audio');
        $user = $this->actor();
        $id = $this->postJson('/api/studio/workspaces', $this->payload($user))->assertCreated()->json('data.id');
        $other = $this->postJson('/api/studio/workspaces', $this->payload($user))->assertCreated()->json('data.id');
        $audio = (string) Str::uuid();
        $outside = (string) Str::uuid();
        $disk = Storage::disk('studio_audio');
        foreach ([$id => $audio, $other => $outside] as $workspace => $upload) {
            $disk->put("$workspace/$upload.m4a", 'audio fixture');
            $disk->put("$workspace/$upload.json", json_encode(['id' => $upload, 'workspaceId' => $workspace], JSON_THROW_ON_ERROR));
        }

        $timeline = $this->timeline();
        $timeline['variants'][0]['audio'] = ['uploadId' => $outside, 'volume' => 0.7, 'beatSync' => false, 'loop' => false];
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 1, 'config' => ['timeline' => $timeline]])
            ->assertUnprocessable()->assertJsonValidationErrors('variants.0.audio.uploadId');

        $timeline['variants'][0]['audio']['uploadId'] = $audio;
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 1, 'config' => ['timeline' => $timeline]])
            ->assertOk()->assertJsonPath('data.config.timeline.variants.0.audio.uploadId', $audio)
            ->assertJsonPath('data.config.timeline.variants.0.audio.volume', 0.7)
            ->assertJsonPath('data.config.timeline.variants.0.audio.loop', false);
        $this->deleteJson("/api/studio/workspaces/{$id}/audio/{$audio}", ['version' => 2])->assertConflict();
        $disk->assertExists("$id/$audio.m4a");

        $timeline['variants'][0]['audio'] = null;
        $this->patchJson("/api/studio/workspaces/{$id}", ['version' => 2, 'config' => ['timeline' => $timeline]])->assertOk();
        $this->deleteJson("/api/studio/workspaces/{$id}/audio/{$audio}", ['version' => 3])->assertOk();
        $disk->assertMissing("$id/$audio.m4a");
    }

    public function test_generation_is_refused_honestly_until_rendering_ships(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 2));
        $user = $this->actor();
        $id = $this->postJson('/api/studio/workspaces', $this->payload($user))->assertCreated()->json('data.id');
        $this->postJson("/api/studio/workspaces/{$id}/generate", ['version' => 1])->assertUnprocessable()
            ->assertJsonFragment(['message' => 'Creating the video from the editor is not switched on yet. Your draft is saved.']);
        Queue::assertNothingPushed();
    }

    public function test_other_presets_never_carry_a_timeline(): void
    {
        $user = $this->actor();
        $payload = $this->payload($user);
        $payload['presetId'] = 'property-reel';
        $this->postJson('/api/studio/workspaces', $payload)->assertCreated()->assertJsonMissingPath('data.config.timeline');
    }

    private function actor(): User
    {
        $user = User::factory()->create(['role' => 'admin', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function payload(User $user): array
    {
        $media = [];
        foreach ([1, 2, 3] as $i) {
            $ref = "studio/uploads/100/{$user->id}/photo-{$i}.jpg";
            $image = imagecreatetruecolor(160, 90);
            ob_start();
            imagejpeg($image);
            Storage::disk('public')->put($ref, ob_get_clean());
            $media[] = ['id' => 'm'.$i, 'mediaRef' => $ref];
        }

        return ['name' => 'Listing video', 'presetId' => 'video-editor', 'media' => $media, 'config' => ['ratio' => '16:9', 'duration' => 10, 'timeline' => $this->timeline()]];
    }

    private function timeline(): array
    {
        return [
            'format' => 'landscape', 'branding' => 'unbranded', 'resolution' => '1080p',
            'variants' => [[
                'name' => 'Video 1',
                'clips' => [
                    ['id' => 'c1', 'mediaId' => 'm1', 'duration' => 3],
                    ['id' => 'c2', 'mediaId' => 'm2', 'duration' => 3.5],
                    ['id' => 'c3', 'mediaId' => 'm3', 'duration' => 3.5],
                ],
                'transitions' => [['afterClipId' => 'c1', 'type' => 'dissolve', 'duration' => 0.6]],
                'text' => [['id' => 't1', 'content' => '12 Oak Lane', 'start' => 0, 'duration' => 2.5, 'style' => 'listing-intro', 'position' => 'center']],
                'audio' => null,
            ]],
        ];
    }
}
