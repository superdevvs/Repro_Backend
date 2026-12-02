<?php

namespace App\Jobs;

use App\Models\{LightboxAiEdit, Shoot, ShootFile, User};
use App\Services\LightboxAi\{EditAccess, EditScenes};
use App\Services\Media\MediaStorage;
use App\Services\Shoots\MediaEnhancementStack;
use App\Services\Studio\WorkspaceSceneClassifier;
use App\Support\LockedWrite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\{DB, Storage};

class DetectLightboxScene implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;
    public int $timeout = 95;

    public function __construct(public int $actorId, public int $shootId, public int $fileId, public string $signature, public ?int $parentId)
    {
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
    }

    public function handle(EditAccess $access, EditScenes $scenes, MediaStorage $media, WorkspaceSceneClassifier $classifier): void
    {
        $key = $scenes->key($this->signature, $this->parentId);
        if (DB::table('lightbox_ai_scenes')->where('cache_key', $key)->value('status') !== 'pending') return;
        try {
            $actor = User::findOrFail($this->actorId);
            $members = $access->members($actor, Shoot::findOrFail($this->shootId), ShootFile::findOrFail($this->fileId));
            abort_unless(app(MediaEnhancementStack::class)->snapshot($members)['signature'] === $this->signature, 409);
            if ($this->parentId) {
                $parent = LightboxAiEdit::findOrFail($this->parentId);
                abort_unless((int) $parent->actor_id === (int) $actor->id && (int) $parent->shoot_id === $this->shootId
                    && (int) $parent->shoot_file_id === $this->fileId && $parent->usable() && $parent->preview_path, 403);
                $access->assertCurrent($parent);
                $disk = Storage::disk('studio_media_enhancements');
                $bytes = $disk->get($parent->preview_path);
            } else {
                $file = $members->values()->get(intdiv($members->count(), 2));
                $bytes = null;
                foreach (array_filter([$file->grid_path, $file->web_path, $file->thumbnail_path]) as $path) {
                    if ($media->exists($path) && ($bytes = $media->get($path))) break;
                }
                // Historic delivered JPEGs can predate the rendition columns.
                if (! $bytes && in_array($file->mime_type ?: $file->file_type, ['image/jpeg', 'image/png', 'image/webp'], true)
                    && $file->file_size > 0 && $file->file_size <= 12 * 1024 * 1024) {
                    $bytes = app(\App\Services\MediaEnhance\EnhancementSource::class)->read($file, true, fn ($path) => file_get_contents($path));
                }
            }
            if (! $bytes) throw new \RuntimeException('Photo preview unavailable');
            $result = $classifier->evidence($bytes);
            $this->finish($key, 'ready', $result);
        } catch (\Throwable $exception) {
            $this->finish($key, 'unavailable', null);
            \Illuminate\Support\Facades\Log::notice('Lightbox photo detection unavailable', ['shoot_id' => $this->shootId, 'file_id' => $this->fileId, 'exception_type' => get_class($exception)]);
        }
    }

    private function finish(string $key, string $status, ?array $result): void
    {
        LockedWrite::run(fn () => DB::table('lightbox_ai_scenes')->where('cache_key', $key)->where('status', 'pending')->update([
            'status' => $status, 'result' => $result ? json_encode($result, JSON_THROW_ON_ERROR) : null, 'updated_at' => now(),
        ]), 'lightbox.scene.finish');
    }
}
