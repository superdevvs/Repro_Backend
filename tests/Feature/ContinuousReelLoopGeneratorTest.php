<?php

namespace Tests\Feature;

use App\Jobs\ProcessStudioVideo;
use App\Models\StudioWorkspace;
use App\Models\User;
use App\Services\Studio\WorkspaceProviderState;
use App\Services\StudioVideo\ContinuousReel;
use App\Services\StudioVideo\VideoPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Concerns\StudioVideoFixtures;
use Tests\TestCase;

class ContinuousReelLoopGeneratorTest extends TestCase
{
    use RefreshDatabase, StudioVideoFixtures;

    private const ORDER = ['version' => 1, 'requestId' => 'approved-loop'];

    private bool $pending = false;

    private bool $lostResponse = false;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->setUpStudioVideos();
        Storage::fake('studio_receipts');
        config([
            'services.openai.api_key' => 'moderate-only',
            'studio_videos.continuous_reels' => true,
            'studio_videos.render.script' => null,
            'filesystems.disks.studio_reels.root' => $this->root.'/dedicated-reels',
        ]);
    }

    protected function fakeFal(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_ends_with($url, '/v1/moderations')) {
                return Http::response(['results' => [['flagged' => false]]]);
            }
            if (str_ends_with($url, '/storage/upload/initiate')) {
                $n = count($this->uploads);

                return Http::response(['upload_url' => 'https://upload.fal.test/put', 'file_url' => "https://v3.fal.media/{$n}.jpg"]);
            }
            if ($url === 'https://upload.fal.test/put') {
                $this->uploads[] = $request->body();

                return Http::response('');
            }
            if ($request->method() === 'POST' && str_starts_with($url, 'https://queue.fal.run/')) {
                $this->submits[] = $request->data();
                if ($this->lostResponse && count($this->submits) === 2) {
                    return Http::response('', 503);
                }

                return Http::response(['request_id' => 'req-'.count($this->submits)]);
            }
            if (str_ends_with($url, '/status')) {
                return Http::response(['status' => $this->pending ? 'IN_PROGRESS' : 'COMPLETED']);
            }
            if (str_contains($url, '/requests/')) {
                $name = str_contains($url, '/req-1/') ? 'body' : 'ending';

                return Http::response(['video' => ['url' => "https://v3.fal.media/{$name}.mp4"]]);
            }
            if (str_starts_with($url, 'https://v3.fal.media/')) {
                return Http::response(basename($url));
            }
            $this->fail('Unexpected request in the offline queue test.');
        });
    }

    protected function fakeRenderer(): void
    {
        Process::fake(function (PendingProcess $process) {
            $cmd = $process->command;
            $last = end($cmd);
            $dir = dirname($last);
            if ($cmd[0] === config('studio.ffprobe_path')) {
                $seconds = match (basename($last)) {
                    'source.mp4' => 25, 'ending.mp4' => 5, 'master.mp4' => 30,
                };
                $streams = [['codec_type' => 'video', 'codec_name' => 'h264', 'width' => 720,
                    'height' => 1280, 'duration' => (string) $seconds, 'nb_frames' => (string) ($seconds * 24)]];
                if ($seconds !== 5) {
                    $streams[] = ['codec_type' => 'audio', 'duration' => (string) $seconds];
                }

                return Process::result(json_encode(['streams' => $streams]));
            }
            $this->assertSame(config('studio.ffmpeg_path'), $cmd[0]);
            $sample = "lavfi.signalstats.YAVG=110\nlavfi.signalstats.YDIF=5\nlavfi.scene_score=0.02\n";
            if (str_ends_with($last, '/last.jpg')) {
                $this->assertSame('body.mp4', File::get($dir.'/source.mp4'));
                File::put($dir.'/first.jpg', $this->jpeg(720, 1280, 50));
                File::put($last, $this->jpeg(720, 1280, 190));

                return Process::result(str_repeat($sample, 600));
            }
            if (str_ends_with($last, '/return.jpg')) {
                $this->assertSame('ending.mp4', File::get($dir.'/ending.mp4'));
                File::put($dir.'/join.jpg', $this->jpeg(720, 1280, 190));
                File::put($last, $this->jpeg(720, 1280, 50));
            }
            if (str_ends_with($last, '/master.mp4')) {
                File::put($last, 'assembled');
            }

            return Process::result(str_repeat($sample, 720));
        });
    }

    private function start(): StudioWorkspace
    {
        $user = User::factory()->create(['role' => 'superadmin', 'metadata' => ['team_id' => 100]]);
        Sanctum::actingAs($user);
        $media = $clips = $beats = [];
        foreach ([1, 2, 3] as $n) {
            $ref = "studio/uploads/100/{$user->id}/photo-{$n}.jpg";
            Storage::disk('public')->put($ref, $this->jpeg(600, 400));
            $media[] = ['id' => 'm'.$n, 'mediaRef' => $ref];
        }
        foreach ([4, 2.8, 3, 3.7, 4.25, 4.25, 3, 5] as $i => $sec) {
            $beats[] = ['seconds' => $sec, 'caption' => 'Caption '.$i];
            $clips[] = ['id' => 'shot'.$i, 'mediaId' => 'm'.[1, 2, 2, 2, 1, 3, 3, 1][$i], 'duration' => $sec,
                'effect' => ['prompt' => $i === 7 ? 'Curve back to the original deck angle.' : 'Follow Milo on path '.$i.'.',
                    'presenter' => ['mode' => 'character', 'character' => 3]]];
        }
        $timeline = [
            'version' => 2, 'format' => 'portrait', 'branding' => 'unbranded', 'resolution' => '720p', 'framing' => 'fill',
            'continuousReel' => ['title' => 'Milo', 'templateId' => 1003, 'beats' => $beats, 'loop' => true],
            'variants' => [['name' => 'Reel takes', 'clips' => $clips, 'text' => [], 'audio' => null, 'transitions' => []]],
        ];
        $id = $this->postJson('/api/studio/workspaces', [
            'name' => 'Milo', 'presetId' => 'video-editor', 'media' => $media,
            'config' => ['ratio' => '9:16', 'duration' => 30, 'timeline' => $timeline],
        ])->assertCreated()->assertJsonPath('data.config.timeline.continuousReel.loop', true)->json('data.id');
        $workspace = StudioWorkspace::findOrFail($id);
        $this->assertSame(1, app(VideoPricing::class)->quote($workspace)['aiClips']);
        $this->postJson("/api/studio/workspaces/{$id}/generate", self::ORDER)->assertAccepted();

        return $workspace->refresh();
    }

    private function step(StudioWorkspace $workspace): void
    {
        app()->call([new ProcessStudioVideo($workspace->id, $workspace->operation['id']), 'handle']);
        $workspace->refresh();
    }

    public function test_each_stage_has_its_own_receipt_and_only_one_finished_master(): void
    {
        $workspace = $this->start();
        $fingerprint = $workspace->operation['continuous']['fingerprint'];
        $this->step($workspace);
        $this->assertSame(25, $this->submits[0]['duration']);
        $this->assertCount(3, $this->submits[0]['reference_image_urls']);
        $this->assertStringContainsString('Follow Milo on path 6.', $this->submits[0]['prompt']);
        $this->assertStringNotContainsString('Curve back to the original deck angle.', $this->submits[0]['prompt']);
        $this->pending = true;
        $this->step($workspace);
        $this->assertCount(1, $this->submits);
        $this->assertCount(3, $this->uploads);
        $this->pending = false;
        $this->step($workspace);
        $this->assertCount(2, $this->submits, $workspace->error ?? '');
        $this->assertSame('5', $this->submits[1]['duration']);
        $this->assertStringContainsString('Curve back to the original deck angle.', $this->submits[1]['prompt']);
        $this->assertSame('https://v3.fal.media/3.jpg', $this->submits[1]['start_image_url']);
        $this->assertSame('https://v3.fal.media/4.jpg', $this->submits[1]['end_image_url']);
        $this->assertSame([$this->jpeg(720, 1280, 190), $this->jpeg(720, 1280, 50)], array_slice($this->uploads, 3));
        $saved = $workspace->operation['providerState'];
        $this->assertSame(['id' => 'req-1', 'model' => ContinuousReel::MODEL], $saved['muse-'.$fingerprint]);
        $this->assertSame(['id' => 'req-2', 'model' => ContinuousReel::RETURN_MODEL], $saved['muse-return-'.$fingerprint]);
        $this->assertCount(2, Storage::disk('studio_receipts')->allFiles());
        $this->assertEmpty($workspace->outputs);
        $this->pending = true;
        $this->step($workspace);
        $this->assertEmpty($workspace->outputs);
        $this->pending = false;
        $this->step($workspace);
        $this->assertSame('completed', $workspace->status, $workspace->error ?? '');
        $this->assertCount(2, $this->submits);
        $this->assertCount(5, $this->uploads);
        $this->assertCount(1, $workspace->outputs);
        $this->assertSame(30, $workspace->outputs[0]['durationSeconds']);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://queue.fal.run/meta/muse-video-2/reference-to-video');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://queue.fal.run/fal-ai/kling-video/o1/standard/image-to-video');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://queue.fal.run/fal-ai/kling-video/requests/req-2/status');
    }

    public function test_unconfirmed_return_blocks_new_orders_and_late_receipt_resumes_both_jobs_without_resubmitting(): void
    {
        $workspace = $this->start();
        $this->lostResponse = true;
        $this->runJob($workspace->id);
        $this->assertSame('failed', $workspace->refresh()->status);
        $this->assertStringContainsString('not confirmed', $workspace->error);
        $uri = "/api/studio/workspaces/{$workspace->id}";
        $timeline = $workspace->config['timeline'];
        $timeline['continuousReel']['beats'][7]['caption'] = 'A new sign-off';
        $this->patchJson($uri, ['version' => $workspace->version, 'config' => ['timeline' => $timeline]])->assertOk();
        $workspace->refresh();
        $path = $uri.'/generate';
        $this->postJson($path, self::ORDER)->assertConflict();
        foreach ([0, 7] as $stage) {
            $changed = $timeline;
            $changed['variants'][0]['clips'][$stage]['effect']['prompt'] = 'A different turn around the room.';
            $this->patchJson($uri, ['config' => ['timeline' => $changed]])->assertConflict();
        }
        $this->postJson($path, ['requestId' => 'other', 'version' => $workspace->version])->assertConflict();
        $key = 'muse-return-'.$workspace->operation['continuous']['fingerprint'];
        $state = new WorkspaceProviderState($workspace, $workspace->operation['id']);
        $state->saveReceipt($key, $workspace->operation['providerState'][$key]['receiptId'],
            ['id' => 'req-1', 'model' => ContinuousReel::MODEL]);
        $this->postJson($path, self::ORDER)->assertConflict();
        $state->saveReceipt($key, $workspace->operation['providerState'][$key]['receiptId'],
            ['id' => 'req-2', 'model' => ContinuousReel::RETURN_MODEL]);
        $this->postJson($path, self::ORDER)->assertAccepted();
        $this->runJob($workspace->id);
        $this->assertSame('completed', $workspace->refresh()->status, $workspace->error ?? '');
        $this->assertCount(2, $this->submits);
        $this->assertCount(5, $this->uploads);
    }

    #[TestWith(['revoked'])]
    #[TestWith(['paused'])]
    #[TestWith(['wrong-model'])]
    public function test_a_second_submission_requires_a_valid_receipt_and_fresh_authorization(string $issue): void
    {
        $workspace = $this->start();
        $this->step($workspace);
        if ($issue === 'revoked') {
            User::findOrFail($workspace->created_by)->forceFill(['locked_at' => now()])->save();
        } elseif ($issue === 'paused') {
            config(['studio_videos.continuous_reels' => false]);
        } else {
            $state = new WorkspaceProviderState($workspace, $workspace->operation['id']);
            $state->put('muse-'.$workspace->operation['continuous']['fingerprint'], ['model' => 'wrong/model', 'id' => 'req-1']);
        }
        $this->step($workspace);
        $this->assertSame('failed', $workspace->status);
        $this->assertCount(1, $this->submits);
        $this->assertCount(3, $this->uploads);
        $this->assertEmpty($workspace->outputs);
    }
}
