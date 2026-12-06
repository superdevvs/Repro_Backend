<?php

namespace App\Services\Shoots;

use App\Jobs\GenerateShootThreeDPlan;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\ShootThreeDPlan;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GeneratedThreeDPlans
{
    private const RECOVERY_MINUTES = 15;

    public function __construct(private ThreeDPlanSources $sources, private ThreeDPlanModel $model) {}

    public function enabledFor(Shoot $shoot): bool
    {
        return $this->sources->enabledFor((int) $shoot->id);
    }

    public function current(Shoot $shoot): ?ShootThreeDPlan
    {
        if (! $this->enabledFor($shoot)) {
            return null;
        }

        $plan = ShootThreeDPlan::query()->where('shoot_id', $shoot->id)->first();
        $selection = $plan ? $this->sources->select($shoot) : null;
        if (! $plan || ! $selection || ! hash_equals($plan->fingerprint, $selection['fingerprint'])) {
            return null;
        }

        if ($plan->status === ShootThreeDPlan::READY && ! $this->artifactExists($plan)) {
            $plan->fill(['status' => ShootThreeDPlan::FAILED, 'error_code' => 'artifact_unavailable']);
        }

        return $plan;
    }

    public function read(ShootThreeDPlan $plan): ?array
    {
        if ($plan->status !== ShootThreeDPlan::READY || ! $plan->artifact_sha256 || ! $this->sources->enabledFor((int) $plan->shoot_id)) {
            return null;
        }

        try {
            $path = $this->path($plan);
            $disk = Storage::disk('shoot_3d_plans');
            if (! $disk->exists($path) || $disk->size($path) > (int) config('shoot_3d_plans.max_artifact_bytes')) {
                return null;
            }
            $artifact = $disk->get($path);
            $model = is_string($artifact) && hash_equals($plan->artifact_sha256, hash('sha256', $artifact))
                ? $this->model->decode($artifact) : null;
            $shoot = $model ? Shoot::find($plan->shoot_id) : null;
            $current = $shoot ? $this->current($shoot) : null;

            return $current?->status === ShootThreeDPlan::READY && $current->generation_id === $plan->generation_id ? $model : null;
        } catch (Throwable $exception) {
            Log::warning('3D Plan read failed.', ['shoot_id' => $plan->shoot_id, 'exception' => $exception::class]);

            return null;
        }
    }

    public function canRetry(ShootThreeDPlan $plan): bool
    {
        return $plan->status === ShootThreeDPlan::FAILED
            || ($plan->status === ShootThreeDPlan::READY && ! $this->artifactExists($plan));
    }

    public function refreshAfterCommit(int $shootId): void
    {
        if (! $this->sources->enabledFor($shootId)) {
            return;
        }

        DB::afterCommit(function () use ($shootId) {
            try {
                $this->refresh($shootId);
            } catch (Throwable $exception) {
                Log::error('3D Plan source reconciliation failed.', ['shoot_id' => $shootId, 'exception' => $exception::class]);
            }
        });
    }

    /** Record the selected source revision before enqueueing one job for its generation. */
    public function refresh(int $shootId, bool $retry = false): ?ShootThreeDPlan
    {
        if (! $this->sources->enabledFor($shootId)) {
            return null;
        }

        $decision = LockedWrite::run(fn () => DB::transaction(function () use ($shootId, $retry) {
            $shoot = Shoot::query()->lockForUpdate()->find($shootId);
            if (! $shoot) {
                return [null, null, false];
            }

            $existing = ShootThreeDPlan::query()->where('shoot_id', $shootId)->lockForUpdate()->first();
            $selection = $this->sources->select($shoot);
            if (! $selection) {
                $existing?->delete();

                return [null, $existing, false];
            }

            if ($existing && hash_equals($existing->fingerprint, $selection['fingerprint'])
                && (! $retry || ! $this->canRetry($existing))) {
                return [$existing, null, false];
            }

            $retired = $existing ? clone $existing : null;
            $plan = $existing ?? new ShootThreeDPlan(['shoot_id' => $shootId]);
            $plan->fill($this->generation($selection));
            $plan->save();

            return [$plan, $retired, $plan->status === ShootThreeDPlan::QUEUED];
        }), 'shoot-3d-plans.refresh');

        [$plan, $retired, $queue] = $decision;
        if ($retired?->artifact_sha256) {
            DB::afterCommit(fn () => $this->discard($retired));
        }
        if ($queue) {
            $this->dispatch($plan);
        }

        return $plan;
    }

    public function generate(int $shootId, string $generationId, ThreeDPlanConverter $converter): void
    {
        $claim = LockedWrite::run(fn () => DB::transaction(fn () => $this->claim($shootId, $generationId)), 'shoot-3d-plans.claim');
        if (! $claim) {
            return;
        }

        [$plan, $source, $svg] = $claim;
        try {
            $result = $svg === null ? $converter->convert($source) : $converter->convert($source, $svg);
            $hash = $this->store($plan, $result);
            $published = false;
            try {
                $published = $this->publish($plan, $result['status'], $result['error'], $hash);
            } finally {
                if ($hash && ! $published) {
                    $this->discard($plan);
                }
            }
        } catch (Throwable $exception) {
            $this->discard($plan);
            $error = match ($exception->getMessage()) {
                'three_d_plan_source_unavailable' => 'source_unavailable',
                'three_d_plan_sandbox_unavailable' => 'sandbox_unavailable',
                default => 'generation_failed',
            };
            LockedWrite::run(fn () => ShootThreeDPlan::query()->whereKey($plan->id)
                ->where('generation_id', $generationId)->where('status', ShootThreeDPlan::PROCESSING)
                ->update(['status' => ShootThreeDPlan::QUEUED, 'error_code' => $error]), 'shoot-3d-plans.retry');

            // Keep provider and source details out of queue failure records.
            throw new RuntimeException($error);
        }
    }

    public function markFailed(int $shootId, string $generationId): void
    {
        LockedWrite::run(fn () => ShootThreeDPlan::query()->where('shoot_id', $shootId)
            ->where('generation_id', $generationId)->whereIn('status', [ShootThreeDPlan::QUEUED, ShootThreeDPlan::PROCESSING])
            ->update(['status' => ShootThreeDPlan::FAILED, 'error_code' => DB::raw("COALESCE(error_code, 'generation_failed')")]),
            'shoot-3d-plans.failed');
    }

    /** Recover lost dispatches or workers without initiating a global backfill. */
    public function recover(): int
    {
        if (! config('shoot_3d_plans.enabled')) {
            return 0;
        }

        $count = 0;
        $before = now()->subMinutes(self::RECOVERY_MINUTES);
        $shootIds = config('shoot_3d_plans.shoot_ids', []);
        $pending = ShootThreeDPlan::query()->whereIn('status', [ShootThreeDPlan::QUEUED, ShootThreeDPlan::PROCESSING])
            ->when($shootIds !== [], fn ($query) => $query->whereIn('shoot_id', $shootIds))
            ->where('updated_at', '<', $before)->orderBy('updated_at')->limit(60)->get();
        foreach ($pending as $plan) {
            if (! $this->sources->enabledFor((int) $plan->shoot_id)) {
                continue;
            }
            $current = $this->refresh((int) $plan->shoot_id);
            if (! $current || $current->generation_id !== $plan->generation_id || $current->status !== $plan->status) {
                continue;
            }

            $change = ['updated_at' => now()];
            if ($plan->status === ShootThreeDPlan::PROCESSING) {
                $change += ['generation_id' => (string) Str::uuid(), 'status' => ShootThreeDPlan::QUEUED, 'error_code' => null];
            }
            $updated = LockedWrite::run(fn () => ShootThreeDPlan::query()->whereKey($plan->id)
                ->where('generation_id', $plan->generation_id)->where('status', $plan->status)
                ->where('updated_at', '<', $before)->update($change), 'shoot-3d-plans.recover');
            if ($updated) {
                if ($plan->status === ShootThreeDPlan::PROCESSING) {
                    $this->discard($plan);
                }
                $plan->fill($change);
                $this->dispatch($plan);
                $count++;
            }
        }

        return $count;
    }

    public function removeShootArtifacts(int $shootId): void
    {
        try {
            Storage::disk('shoot_3d_plans')->deleteDirectory((string) $shootId);
        } catch (Throwable $exception) {
            Log::warning('3D Plan shoot artifacts could not be removed.', ['shoot_id' => $shootId, 'exception' => $exception::class]);
        }
    }

    private function claim(int $shootId, string $generationId): ?array
    {
        $plan = ShootThreeDPlan::query()->where('shoot_id', $shootId)->where('generation_id', $generationId)
            ->where('status', ShootThreeDPlan::QUEUED)->lockForUpdate()->first();
        $shoot = $plan ? Shoot::find($shootId) : null;
        $selection = $shoot ? $this->sources->select($shoot) : null;
        if (! $selection || $selection['error'] || ! hash_equals($plan->fingerprint, $selection['fingerprint'])) {
            return null;
        }

        $plan->fill(['status' => ShootThreeDPlan::PROCESSING, 'error_code' => null])->save();

        return [$plan, $selection['files'][0], $selection['svg']];
    }

    private function publish(ShootThreeDPlan $plan, string $status, ?string $error, ?string $hash): bool
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($plan, $status, $error, $hash) {
            $current = ShootThreeDPlan::query()->whereKey($plan->id)->where('generation_id', $plan->generation_id)
                ->where('status', ShootThreeDPlan::PROCESSING)->lockForUpdate()->first();
            $shoot = $current ? Shoot::find($plan->shoot_id) : null;
            $selection = $shoot ? $this->sources->select($shoot) : null;
            if (! $selection || ! hash_equals($current->fingerprint, $selection['fingerprint'])) {
                return false;
            }

            $current->fill(['status' => $status, 'error_code' => $error, 'artifact_sha256' => $hash])->save();

            return true;
        }), 'shoot-3d-plans.publish');
    }

    private function store(ShootThreeDPlan $plan, array $result): ?string
    {
        if ($result['status'] !== ShootThreeDPlan::READY) {
            return null;
        }

        $artifact = $result['artifact'];
        if ($this->model->decode($artifact) === null || ! Storage::disk('shoot_3d_plans')->put($this->path($plan), $artifact)) {
            throw new RuntimeException('three_d_plan_artifact_unavailable');
        }

        return hash('sha256', $artifact);
    }

    private function path(ShootThreeDPlan $plan): string
    {
        if (! Str::isUuid($plan->generation_id)) {
            throw new RuntimeException('three_d_plan_generation_invalid');
        }

        return "{$plan->shoot_id}/{$plan->generation_id}.json";
    }

    private function artifactExists(ShootThreeDPlan $plan): bool
    {
        try {
            return $plan->artifact_sha256 && Storage::disk('shoot_3d_plans')->exists($this->path($plan));
        } catch (Throwable $exception) {
            Log::warning('3D Plan artifact check failed.', ['shoot_id' => $plan->shoot_id, 'exception' => $exception::class]);

            return false;
        }
    }

    private function discard(ShootThreeDPlan $plan): void
    {
        try {
            Storage::disk('shoot_3d_plans')->delete($this->path($plan));
        } catch (Throwable $exception) {
            Log::warning('Superseded 3D Plan artifact could not be removed.', ['shoot_id' => $plan->shoot_id, 'exception' => $exception::class]);
        }
    }

    private function generation(array $selection): array
    {
        return [
            'source_file_ids' => array_map(fn (ShootFile $file) => (int) $file->id, $selection['files']),
            'generation_id' => (string) Str::uuid(),
            'fingerprint' => $selection['fingerprint'],
            'status' => $selection['error'] === null ? ShootThreeDPlan::QUEUED : ShootThreeDPlan::UNSUPPORTED,
            'error_code' => $selection['error'],
            'artifact_sha256' => null,
        ];
    }

    private function dispatch(ShootThreeDPlan $plan): void
    {
        try {
            GenerateShootThreeDPlan::dispatch((int) $plan->shoot_id, $plan->generation_id)->afterCommit();
        } catch (Throwable $exception) {
            Log::error('3D Plan queued record could not be dispatched.', ['shoot_id' => $plan->shoot_id, 'exception' => $exception::class]);
        }
    }
}
