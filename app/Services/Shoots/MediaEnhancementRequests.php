<?php

namespace App\Services\Shoots;

use App\Jobs\ProcessMediaEnhancement;
use App\Models\MediaEnhancement;
use App\Models\ShootFile;
use App\Models\User;
use App\Services\AutoenhanceService;
use App\Services\LightboxAi\GenerationBilling;
use App\Services\MediaEnhance\TopazVideo;
use App\Support\LockedWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MediaEnhancementRequests
{
    private const LIMITS = ['photo' => 10, 'video' => 1];

    public function __construct(private MediaEnhancementAccess $access, private MediaEnhancementStack $stacks) {}

    public function enabled(string $kind): bool
    {
        return $kind === 'video' ? TopazVideo::enabled() : app(AutoenhanceService::class)->isConfigured();
    }

    public function jobs(User $user, ShootFile $file): Builder
    {
        return MediaEnhancement::where('user_id', $user->id)->where('shoot_id', $file->shoot_id)
            ->where('shoot_file_id', $file->id);
    }

    private function members(User $user, ShootFile $file, array $hint): Collection
    {
        $members = $this->stacks->members($user, $file->shoot, $file, $hint);
        abort_unless($members, 409, 'The raw stack changed or contains an unavailable exposure. Reopen it before enhancing.');
        return $members;
    }

    public function current(User $user, ShootFile $file, array $hint = []): ?MediaEnhancement
    {
        $members = $this->access->kind($file) === 'photo' ? $this->members($user, $file, $hint) : null;
        return $this->findCurrent($user, $file, $members);
    }

    private function findCurrent(User $user, ShootFile $file, ?Collection $members): ?MediaEnhancement
    {
        $source = $members?->first() ?? $file;
        $query = $this->jobs($user, $source)->where('source_version', $source->content_version);
        if ($members) {
            $signature = $this->stacks->snapshot($members)['signature'];
            $query->where(function ($q) use ($signature, $members) {
                $q->where('provider_state->photo_stack->signature', $signature);
                if ($members->count() === 1) $q->orWhereNull('provider_state->photo_stack');
            });
        }
        return $query->latest('id')->first();
    }

    public function requested(User $user, ShootFile $file, int $id, bool $lock = false): MediaEnhancement
    {
        $query = MediaEnhancement::where('user_id', $user->id)->where('shoot_id', $file->shoot_id);
        $job = ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
        $ids = $job->provider_state['photo_stack']['ids'] ?? [$job->shoot_file_id];
        abort_unless(in_array((int) $file->id, $ids, true), 404);
        if ($job->kind === 'photo') {
            abort_unless($this->stacks->forJob($job, $user, $file->shoot, $file), 409, 'The raw sources or your access changed.');
        } else {
            abort_if($job->source_version !== $file->content_version && $user->role === 'client', 409, 'This file has changed.');
        }
        return $job;
    }

    public function remaining(User $user, string $kind): int
    {
        $used = MediaEnhancement::where('user_id', $user->id)->where('kind', $kind)->where('uses_free_allowance', true)
            ->where('status', '!=', 'failed')->count();

        return max(0, self::LIMITS[$kind] - $used);
    }

    public function start(User $user, ShootFile $file, string $kind, array $hint = []): MediaEnhancement
    {
        abort_unless($this->enabled($kind), 409, 'Enhancement is unavailable for this media type.');
        return LockedWrite::run(fn () => DB::transaction(function () use ($user, $file, $kind, $hint) {
            // Serialize quota checks for every shoot in the account. On SQLite a
            // competing WAL writer retries the entire transaction through LockedWrite.
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $fresh = $file->fresh();
            abort_unless($fresh && (int) $fresh->shoot_id === (int) $file->shoot_id && $fresh->shoot
                && $this->access->canUse($user, $fresh->shoot, $fresh) && $this->access->kind($fresh) === $kind, 403);
            $members = $kind === 'photo' ? $this->members($user, $fresh, $hint) : null;
            $file = $members?->first() ?? $fresh;
            $previous = $this->findCurrent($user, $file, $members);
            if ($previous && $previous->status !== 'failed') return $previous;
            abort_if($previous && data_get($previous->provider_state, 'needs_reconciliation'), 409,
                'The provider submission needs review. Contact support before retrying.');

            $pro = $this->access->hasPro($user);
            if (! $pro && $this->remaining($user, $kind) < 1) {
                throw GenerationBilling::exhausted($user, true, $kind, 'Your free enhancements for this media type are used.', 422);
            }
            $provider = $kind === 'video' ? TopazVideo::selectedProvider() : null;
            $providerState = $members ? ['photo_stack' => $this->stacks->snapshot($members)] : ['provider' => $provider];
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
            ProcessMediaEnhancement::dispatch($job->id, $members && $members->count() > 1)->beforeCommit();

            return $job;
        }), 'media.enhancement.start');
    }

    public function apply(User $user, ShootFile $file, int $jobId): MediaEnhancement
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($user, $file, $jobId) {
            $file = $file->fresh();
            abort_unless($file && $file->shoot
                && $this->access->canApply($user, $file->shoot, $file), 403);
            $job = $this->requested($user, $file, $jobId, true);
            if (in_array($job->status, ['applying', 'applied'], true)) return $job;
            abort_unless($job->status === 'ready', 409, 'Wait for the enhancement preview.');
            if ($job->kind === 'video') abort_unless($job->source_version === $file->content_version, 409, 'This file has changed. Review its current version.');
            $destination = $this->access->canPublish($user, $file->shoot, $file) ? 'version' : 'private';
            $job->update(['status' => 'applying', 'destination' => $destination, 'error' => null]);
            ProcessMediaEnhancement::dispatch($job->id, count($job->provider_state['photo_stack']['ids'] ?? []) > 1)->beforeCommit();

            return $job;
        }), 'media.enhancement.apply');
    }

    public function state(User $user, ShootFile $file, ?MediaEnhancement $job): array
    {
        $kind = $this->access->kind($file);
        $pro = $this->access->hasPro($user);

        $available = in_array($job?->status, ['ready', 'applying', 'applied'], true) || $this->enabled($kind);
        $details = $job?->only(['id', 'shoot_file_id', 'status', 'error', 'version_id']);
        if ($job) {
            $details['can_retry'] = ! data_get($job->provider_state, 'needs_reconciliation');
            if ($kind === 'photo' && in_array($job->status, ['pending', 'processing'], true)) {
                $details['phase'] = match (true) {
                    isset($job->provider_state['preview']['started_at']) => 'enhancing',
                    ($job->provider_state['photo_phase'] ?? null) === 'merging' => 'merging',
                    $job->status === 'processing' => 'enhancing',
                    default => 'queued',
                };
            }
        }
        return ['kind' => $kind, 'enabled' => $available, 'pro' => $pro, 'billing' => GenerationBilling::offer($user, ! $pro),
            ...($kind === 'video' ? ['max_duration_seconds' => TopazVideo::maxDurationSeconds($pro)] : []),
            'limit' => $pro ? null : self::LIMITS[$kind], 'remaining' => $pro ? null : $this->remaining($user, $kind),
            'can_apply' => true,
            'destination' => $job?->destination ?? ($this->access->canPublish($user, $file->shoot, $file) ? 'version' : 'private'),
            'job' => $details];
    }
}
