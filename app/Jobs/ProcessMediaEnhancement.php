<?php

namespace App\Jobs;

use App\Exceptions\FalTerminalException;
use App\Exceptions\EnhancementInputException;
use App\Models\{MediaEnhancement, Shoot, ShootFile, ShootFileVersion, User};
use App\Services\MediaEnhance\{PhotoEnhancement, TopazVideo};
use App\Services\Shoots\{MediaEnhancementAccess, MediaEnhancementStack, MediaVersionPublisher};
use App\Support\LockedWrite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Cache, Log};

class ProcessMediaEnhancement implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 350;
    public int $maxExceptions = 3;
    public int $timeout = 600;
    public array $backoff = [8, 20, 45];

    public function __construct(public int $enhancementId, bool $stackedPhoto = false)
    {
        if ($stackedPhoto) {
            $this->timeout = 1800;
            $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
        } else {
            $this->onQueue('default');
        }
    }

    public function handle(PhotoEnhancement $photos, TopazVideo $videos, MediaEnhancementAccess $access, MediaEnhancementStack $stacks, MediaVersionPublisher $publisher): void
    {
        $lock = Cache::store('database')->lock('media-enhancement:'.$this->enhancementId, $this->timeout + 10);
        if (! $lock->get()) { $this->release(10); return; }
        try {
            $row = MediaEnhancement::find($this->enhancementId);
            if (! $row || ! in_array($row->status, ['pending', 'processing', 'applying'], true)) return;
            $apply = $row->status === 'applying';
            $user = User::find($row->user_id);
            $shoot = Shoot::find($row->shoot_id);
            $file = ShootFile::find($row->shoot_file_id);
            $requestKey = 'enhance:'.$row->id;
            // A committed version can outlive a worker crash before it records its receipt.
            if ($apply && $row->destination === 'version' && ($version = ShootFileVersion::where('request_key', $requestKey)->first())) {
                $this->update($row, ['version_id' => $version->id, 'status' => 'applied', 'error' => null]);
                return;
            }
            $members = $this->sources($row, $user, $shoot, $file, $access, $stacks, $apply);
            $freshSources = fn () => $this->sources($row, $user->fresh(), $shoot->fresh(), $file->fresh(), $access, $stacks, $apply);

            $phase = $apply ? 'final' : 'preview';
            $video = $row->kind === 'video';
            $state = $row->provider_state ?? [];
            // Older video jobs were submitted exclusively to fal.
            $videoProvider = $state['provider'] ?? 'fal';
            $receipt = $state[$phase] ?? null;
            // If preview used the original, download the full export for the same provider ID.
            if (! $receipt && $apply && ! empty($state['preview']['original'])) {
                $receipt = $state['preview'];
                $receipt['started_at'] = now()->timestamp;
                $state[$phase] = $receipt;
                $this->update($row, ['provider_state' => $state]);
            }
            if (! $receipt) {
                if (! $video && ! $apply && $members->count() > 1 && ($state['photo_phase'] ?? null) !== 'merging') {
                    $state['photo_phase'] = 'merging';
                    $this->update($row, ['status' => 'processing', 'provider_state' => $state]);
                }
                // Persist intent before the network call. An ambiguous timeout must never resubmit it.
                $beforeSubmission = function () use (&$state, $phase, $row, $apply, $video, $freshSources) {
                    // HDR fusion can take minutes, during which an exposure can be regrouped, hidden or replaced.
                    if (! $video) $freshSources();
                    unset($state['photo_phase']);
                    $state[$phase] = ['started_at' => now()->timestamp];
                    $this->update($row, ['status' => $apply ? 'applying' : 'processing', 'provider_state' => $state]);
                };
                // The reservation records the requesting account's entitlement, including on jobs enqueued before duration tiers.
                $submitted = $video ? $videos->submit($file, $beforeSubmission, $videoProvider, $state['workspace'] ?? '', ! $row->uses_free_allowance)
                    : $photos->submit($file, $members, ! $apply, $beforeSubmission);
                $receipt = $state[$phase] += $submitted;
                $this->update($row, ['provider_state' => $state]);
            }
            if (empty($receipt['id'])) {
                $this->ambiguous($row);
                return;
            }
            $path = $apply ? $row->final_path : $row->preview_path;
            if (! $path && $video && $apply) $path = $row->preview_path; // Already a verified full-size MP4.
            if (! $path) {
                $status = $video ? $videos->status($receipt['id'], $videoProvider, $receipt['workspace'] ?? '') : $photos->status($receipt['id']);
                if ($status === 'unresolved') {
                    $this->ambiguous($row);
                    return;
                }
                if ($status === 'failed') {
                    $this->reject($row, 'The provider could not enhance this file.');
                    return;
                }
                if ($status !== 'completed') {
                    if (now()->timestamp - $receipt['started_at'] > ($video ? 7200 : 1800)) {
                        $this->ambiguous($row);
                    } else {
                        $this->release($video ? 30 : 6);
                    }
                    return;
                }
                if (! $video && $apply) $freshSources(); // The full-size Autoenhance download can spend a credit.
                $path = $this->storeResult($row, $file, $receipt['id'], $apply, $photos, $videos);
                try {
                    $members = $freshSources();
                } catch (EnhancementInputException $e) {
                    MediaEnhancement::resultDisk($path)->delete($path);
                    throw $e;
                }
            }
            if (! $apply) {
                $this->update($row, ['status' => 'ready', 'preview_path' => $path, 'error' => null]);
                return;
            }
            $this->update($row, ['final_path' => $path]);
            $version = null;
            if ($row->destination === 'version') {
                $name = pathinfo($file->filename, PATHINFO_FILENAME).($video ? '.mp4' : '.jpg');
                $version = $publisher->stage($file, MediaEnhancement::resultDisk($path)->path($path), $name, $row->source_version, $user,
                    $requestKey, ['origin' => 'ai', 'ai_editing_metadata' => ['service' => 'enhance', 'provider' => $video ? 'topaz' : 'autoenhance']]
                    + ($video ? [] : ['raw_enhancement_id' => $row->id, 'source_versions' => $members->pluck('content_version', 'id')->all()]));
            }
            $this->update($row, ['status' => 'applied', 'version_id' => $version?->id, 'error' => null]);
        } catch (EnhancementInputException $e) {
            if (isset($row)) $this->reject($row, $e->getMessage());
        } catch (FalTerminalException $e) {
            if (isset($row)) $this->reject($row, 'The provider could not complete this video.');
        } catch (\Throwable $e) {
            if (! isset($row) || $row->kind !== 'photo') throw $e;
            $this->retryPhotoException($row, $e);
        } finally {
            $lock->release();
        }
    }

    private function sources(MediaEnhancement $row, ?User $user, ?Shoot $shoot, ?ShootFile $file, MediaEnhancementAccess $access,
        MediaEnhancementStack $stacks, bool $apply): Collection
    {
        if (! $user || ! $shoot || ! $file || (int) $file->content_version !== (int) $row->source_version) {
            throw new EnhancementInputException('The source or your access has changed. Reopen the current file.');
        }
        if ($apply && (! $access->canApply($user, $shoot, $file) || ! match ($row->destination) {
            'private' => true, 'version' => $access->canPublish($user, $shoot, $file), default => false,
        })) {
            throw new EnhancementInputException('You can no longer save this enhancement.');
        }
        if ($row->kind === 'video') {
            if (! $apply && ! $access->canUse($user, $shoot, $file)) {
                throw new EnhancementInputException('The source or your access has changed. Reopen the current file.');
            }
            return collect([$file]);
        }
        return $stacks->forJob($row, $user, $shoot, $file)
            ?? throw new EnhancementInputException('The raw photo stack or your access has changed. Reopen the current file.');
    }

    private function storeResult(MediaEnhancement $row, ShootFile $file, string $id, bool $apply, PhotoEnhancement $photos, TopazVideo $videos): string
    {
        $path = $row->newResultPath();
        $disk = MediaEnhancement::resultDisk($path);
        if ($row->kind === 'photo') {
            $disk->put($path, $photos->jpeg($id, ! $apply));
        } else {
            $temp = $videos->download($id, $file, $row->provider_state['provider'] ?? 'fal', $row->provider_state['preview']['workspace'] ?? '');
            try {
                $stream = fopen($temp, 'rb');
                try { $disk->put($path, $stream); } finally { fclose($stream); }
            } finally { @unlink($temp); }
        }
        return $path;
    }

    private function update(MediaEnhancement $row, array $fields): void
    {
        LockedWrite::run(fn () => $row->update($fields), 'media-enhance.worker');
    }

    private function retryPhotoException(MediaEnhancement $row, \Throwable $error): void
    {
        // The queue worker's default file cache may have a different owner. Count actual errors
        // on the durable job row so normal provider polling does not spend the exception budget.
        $row->refresh();
        if (! in_array($row->status, ['pending', 'processing', 'applying'], true)) return;
        $phase = $row->status === 'applying' ? 'final' : 'preview';
        $state = $row->provider_state ?? [];
        $failures = 1 + ($state[$phase.'_failures'] ?? 0);
        if ((isset($state[$phase]) && empty($state[$phase]['id'])) || $failures >= $this->maxExceptions) {
            $this->failed($error);
            return;
        }
        $state[$phase.'_failures'] = $failures;
        $this->update($row, ['provider_state' => $state]);
        $this->release($this->backoff[$failures - 1]);
    }

    private function reject(MediaEnhancement $row, string $message): void
    {
        $this->update($row, ['status' => 'failed', 'error' => $message]);
    }

    private function ambiguous(MediaEnhancement $row): void
    {
        $this->update($row, ['status' => 'failed', 'provider_state' => array_merge($row->provider_state ?? [], ['needs_reconciliation' => true]),
            'error' => 'The provider has not confirmed this request. Contact support before submitting it again.']);
    }

    public function failed(\Throwable $e): void
    {
        $row = MediaEnhancement::find($this->enhancementId);
        if ($row && in_array($row->status, ['pending', 'processing', 'applying'], true)) {
            $phase = $row->status === 'applying' ? 'final' : 'preview';
            $receipt = $row->provider_state[$phase] ?? null;
            if ($receipt !== null && (empty($receipt['id']) || ($row->kind === 'video' && $phase === 'preview'))) {
                $this->ambiguous($row);
            } elseif ($row->status === 'applying' && ! empty($receipt['id'])) {
                $state = $row->provider_state;
                unset($state['final_failures']);
                $this->update($row, ['status' => 'ready', 'provider_state' => $state,
                    'error' => 'The export could not be saved. Choose Use enhancement to resume this export.']);
            } else {
                $this->reject($row, 'Enhancement could not finish. Reopen the file to retry.');
            }
        }
        Log::error('Media enhancement failed', ['enhancement_id' => $this->enhancementId, 'exception_type' => get_class($e)]);
    }
}

