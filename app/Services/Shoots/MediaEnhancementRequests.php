<?php

namespace App\Services\Shoots;

use App\Jobs\ProcessMediaEnhancement;
use App\Models\MediaEnhancement;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\AutoenhanceService;
use App\Services\MediaEnhance\TopazVideo;
use App\Support\LockedWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class MediaEnhancementRequests
{
    private const LIMITS = ['photo' => 10, 'video' => 1];

    public function __construct(private MediaEnhancementAccess $access) {}

    public function enabled(string $kind): bool
    {
        return $kind === 'video' ? TopazVideo::enabled() : app(AutoenhanceService::class)->isConfigured();
    }

    public function jobs(User $user, ShootFile $file): Builder
    {
        return MediaEnhancement::where('user_id', $user->id)->where('shoot_id', $file->shoot_id)
            ->where('shoot_file_id', $file->id);
    }

    public function current(User $user, ShootFile $file): ?MediaEnhancement
    {
        return $this->jobs($user, $file)->where('source_version', $file->content_version)->latest('id')->first();
    }

    public function remaining(User $user, string $kind): int
    {
        $used = MediaEnhancement::where('user_id', $user->id)->where('kind', $kind)->where('uses_free_allowance', true)
            ->where('status', '!=', 'failed')->count();

        return max(0, self::LIMITS[$kind] - $used);
    }

    public function start(User $user, ShootFile $file, string $kind): MediaEnhancement
    {
        abort_unless($this->enabled($kind), 409, 'Enhancement is unavailable for this media type.');
        return LockedWrite::run(fn () => DB::transaction(function () use ($user, $file, $kind) {
            // Serialize quota checks for every shoot in the account. On SQLite a
            // competing WAL writer retries the entire transaction through LockedWrite.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $fresh = $file->fresh();
            abort_unless($fresh && (int) $fresh->shoot_id === (int) $file->shoot_id && $fresh->shoot
                && $this->access->canUse($user, $fresh->shoot, $fresh) && $this->access->kind($fresh) === $kind, 403);
            $file = $fresh;
            $previous = $this->current($user, $file);
            if ($previous && $previous->status !== 'failed') return $previous;
            abort_if($previous && data_get($previous->provider_state, 'needs_reconciliation'), 409,
                'The provider submission needs review. Contact support before retrying.');

            $pro = $this->access->hasPro($user);
            abort_if(! $pro && $this->remaining($user, $kind) < 1, 422, 'Your free enhancements for this media type are used.');
            $provider = $kind === 'video' ? TopazVideo::selectedProvider() : null;
            $providerState = $provider ? ['provider' => $provider] : null;
            if ($provider === 'higgsfield') {
                $providerState['workspace'] = config('services.topaz.higgsfield_workspace');
                // This runs inside the same retried SQLite transaction as the reservation.
                $inFlight = MediaEnhancement::where('kind', 'video')->whereIn('status', ['pending', 'processing'])
                    ->where('provider_state->provider', 'higgsfield')->count();
                abort_if($inFlight >= config('services.topaz.higgsfield_concurrency'), 429, 'Video enhancement is busy. Try again shortly.');
            }
            $job = MediaEnhancement::create([
                'user_id' => $user->id, 'shoot_id' => $file->shoot_id, 'shoot_file_id' => $file->id,
                'source_version' => $file->content_version, 'kind' => $kind, 'status' => 'pending', 'uses_free_allowance' => ! $pro,
                'provider_state' => $providerState,
            ]);
            ProcessMediaEnhancement::dispatch($job->id)->beforeCommit();

            return $job;
        }), 'media.enhancement.start');
    }

    public function apply(User $user, ShootFile $file, int $jobId): MediaEnhancement
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($user, $file, $jobId) {
            $job = $this->jobs($user, $file)->lockForUpdate()->findOrFail($jobId);
            if (in_array($job->status, ['applying', 'applied'], true)) return $job;
            abort_unless($job->status === 'ready', 409, 'Wait for the enhancement preview.');
            $file = $file->fresh();
            abort_unless($file && (int) $file->shoot_id === $job->shoot_id && $file->shoot
                && $this->access->canApply($user, $file->shoot, $file), 403);
            abort_unless($job->source_version === $file->content_version, 409, 'This file has changed. Review its current version.');
            $destination = $this->access->canPublish($user, $file->shoot, $file) ? 'version' : 'private';
            $job->update(['status' => 'applying', 'destination' => $destination, 'error' => null]);
            ProcessMediaEnhancement::dispatch($job->id)->beforeCommit();

            return $job;
        }), 'media.enhancement.apply');
    }

    public function state(User $user, ShootFile $file, ?MediaEnhancement $job): array
    {
        $kind = $this->access->kind($file);
        $pro = $this->access->hasPro($user);

        $available = ($kind === 'video' && in_array($job?->status, ['ready', 'applying', 'applied'], true)) || $this->enabled($kind);
        return ['kind' => $kind, 'enabled' => $available, 'pro' => $pro,
            ...($kind === 'video' ? ['max_duration_seconds' => TopazVideo::maxDurationSeconds($pro)] : []),
            'limit' => $pro ? null : self::LIMITS[$kind], 'remaining' => $pro ? null : $this->remaining($user, $kind),
            'can_apply' => true,
            'destination' => $job?->destination ?? ($this->access->canPublish($user, $file->shoot, $file) ? 'version' : 'private'),
            'job' => $job ? $job->only(['id', 'status', 'error', 'version_id'])
                + ['can_retry' => ! data_get($job->provider_state, 'needs_reconciliation')] : null];
    }
}
