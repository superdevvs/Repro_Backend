<?php

namespace App\Jobs;

use App\Models\Shoot;
use App\Models\ClientDeliveryNotification;
use App\Models\ShootFile;
use App\Models\ShootService;
use App\Models\User;
use App\Services\ShootActivityLogger;
use App\Services\Shoots\FinalizeProgressTracker;
use App\Services\Shoots\NoMediaDeliveryEligibility;
use App\Services\Shoots\ServiceDeliveryEligibility;
use App\Services\Shoots\ShootActiveWorkLifecycle;
use App\Support\LockedWrite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fast-path finalize.
 *
 * Turns the user-facing delivery transition into a single short DB
 * transaction:
 *   - Bulk-flip STAGE_COMPLETED -> STAGE_VERIFIED for the targeted files.
 *   - Sync service-item rollups.
 *   - Set shoot workflow_status to DELIVERED when the full order is covered.
 *   - Write a single finalize_completed workflow log.
 *
 * All I/O-heavy / third-party work (Dropbox local cache, Bright MLS auto
 * publish, ready email, automation event) is handed off to isolated,
 * retryable jobs so finalize stays sub-second and never blocks on an
 * unhealthy Dropbox/MLS/mail provider.
 *
 * Backwards-compatible with the previous workflow-log vocabulary:
 * emits finalize_started / finalize_completed / finalize_failed and
 * shoot_finalized_delivered activity entries.
 */
class FinalizeShootJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public array $backoff = [15, 60];
    public int $timeout = 120;
    public ?array $deliveryIntent = null;
    /** Internal guarded repairs only; never populated from an HTTP request. */
    public bool $suppressSideEffects = false;
    /** Internal verified provider selections; the HTTP finalizer never sets this. */
    public ?array $providerSelections = null;

    public function __construct(
        public int $shootId,
        public ?int $userId,
        public ?string $finalStatus = null,
        public ?int $shootServiceId = null,
        public bool $allowNoMediaDelivery = false,
        public ?string $deliveryEventKey = null,
        ?array $deliveryIntent = null
    ) {
        $this->deliveryIntent = $deliveryIntent;
        $this->deliveryEventKey ??= (string) Str::uuid();
        $this->onQueue('default');
    }

    public static function forProvider(int $shootId, array $selections): self
    {
        $job = new self($shootId, null, deliveryEventKey: 'provider:'.hash('sha256', json_encode($selections, JSON_THROW_ON_ERROR)));
        $job->providerSelections = $selections;
        return $job;
    }

    public function handle(ShootActivityLogger $activityLogger, ?FinalizeProgressTracker $progress = null): void
    {
        $progress ??= app(FinalizeProgressTracker::class);

        $lock = Cache::lock("shoot:finalize:{$this->shootId}", 120);
        if (!$lock->get()) {
            if ($this->providerSelections !== null) throw new \RuntimeException('Provider finalization is already running; retry the current work.');
            Log::info('Finalize skipped: another finalize is already running', [
                'shoot_id' => $this->shootId,
            ]);
            return;
        }

        try {
            $progress->stageRunning($this->shootId, FinalizeProgressTracker::STAGE_COMMIT);

            $result = $this->commit($progress);
            if (!$result) {
                return; // commit() already wrote a failure log + progress.
            }

            $shoot = $result['shoot'];
            $isFullOrderDelivery = $result['is_full_order_delivery'];
            $processedFileIds = $result['processed_file_ids'];
            $previousStatus = $result['previous_status'];
            if ($result['already_applied'] ?? false) {
                foreach ([FinalizeProgressTracker::STAGE_COMMIT, FinalizeProgressTracker::STAGE_LOCAL_CACHE, FinalizeProgressTracker::STAGE_MLS_PUBLISH, FinalizeProgressTracker::STAGE_DELIVERY_EMAIL] as $stage) {
                    $progress->stageSkipped($this->shootId, $stage, 'This delivery operation was already applied.');
                }
                return;
            }

            // The bulk verification update bypasses ShootFile observers. Publish
            // a new media revision before polling reports success, including
            // partial deliveries whose shoot status may stay unchanged.
            app(\App\Services\Shoots\ShootMediaMutationSupportService::class)->clearShootFilesCache($shoot);

            $progress->stageCompleted(
                $this->shootId,
                FinalizeProgressTracker::STAGE_COMMIT,
                $isFullOrderDelivery
                    ? sprintf('%d file(s) verified, shoot marked delivered', count($processedFileIds))
                    : sprintf('%d file(s) verified, order partially delivered', count($processedFileIds))
            );
            if ($this->suppressSideEffects) {
                foreach ([FinalizeProgressTracker::STAGE_LOCAL_CACHE, FinalizeProgressTracker::STAGE_MLS_PUBLISH, FinalizeProgressTracker::STAGE_DELIVERY_EMAIL] as $stage) {
                    $progress->stageSkipped($this->shootId, $stage, 'Guarded repair: external side effects suppressed.');
                }
                return;
            }

            // ------ Side effects (async, non-blocking) ------
            // Media-dependent side effects (Bright MLS publish + the
            // per-file local-cache jobs) only make sense when media was
            // actually delivered, so they stay gated on processed files. The
            // client delivery email, however, is a mandatory transactional
            // notification and must fire on every full-order delivered
            // transition (see below).
            $this->dispatchLocalCacheJobs($processedFileIds, $progress);
            if ($shoot->isInternalTestShoot()) {
                $progress->stageSkipped($this->shootId, FinalizeProgressTracker::STAGE_MLS_PUBLISH, 'Internal test: external publishing suppressed');
            } elseif (!empty($processedFileIds)) {
                $this->dispatchMlsPublish($isFullOrderDelivery, $progress);
            } else {
                $progress->stageSkipped(
                    $this->shootId,
                    FinalizeProgressTracker::STAGE_MLS_PUBLISH,
                    'No delivered media to publish'
                );
            }

            // The client delivery email is the canonical, mandatory
            // notification for the full-order delivered transition. It must
            // fire on every full-order delivery — including no-media
            // (fast-forward) deliveries that have no processed files — so it
            // is intentionally NOT gated on $processedFileIds.
            if ($shoot->isInternalTestShoot()) {
                $progress->stageSkipped($this->shootId, FinalizeProgressTracker::STAGE_DELIVERY_EMAIL, 'Internal test: customer notifications suppressed');
            } elseif (! $isFullOrderDelivery && empty($result['service_ids'])) {
                $progress->stageSkipped(
                    $this->shootId,
                    FinalizeProgressTracker::STAGE_DELIVERY_EMAIL,
                    'No delivered service to notify'
                );
            }

            // Activity log parity with the previous implementation.
            try {
                $actor = User::find($this->userId);
                if ($this->providerSelections !== null) {
                    \App\Models\ShootActivityLog::create(['shoot_id' => $shoot->id, 'user_id' => null, 'action' => 'shoot_finalized_delivered',
                        'description' => 'Verified provider work delivered automatically.', 'metadata' => ['source' => 'provider_auto_delivery', 'provider_selections' => $this->providerSelections,
                            'full_order_delivery' => $isFullOrderDelivery, 'previous_status' => $previousStatus]]);
                } else $activityLogger->log(
                    $shoot,
                    'shoot_finalized_delivered',
                    [
                        'finalized_by_role' => $actor?->role,
                        'finalized_by_name' => $actor?->name,
                        'processed_files' => count($processedFileIds),
                        'total_files' => count($processedFileIds),
                        'result_status' => $isFullOrderDelivery ? Shoot::STATUS_DELIVERED : 'partially_delivered',
                        'final_status' => $this->finalStatus,
                        'shoot_service_id' => $this->shootServiceId,
                        'full_order_delivery' => $isFullOrderDelivery,
                        'previous_status' => $previousStatus,
                        'allow_no_media_delivery' => $this->allowNoMediaDelivery,
                        'shoot_type' => $shoot->shoot_type,
                        'product_status' => $shoot->product_status,
                    ],
                    $actor
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to log finalize activity', [
                    'shoot_id' => $shoot->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $shoot->workflowLogs()->create([
                'user_id' => $this->userId,
                'action' => 'finalize_completed',
                'details' => 'Finalize committed (fast path); side effects queued',
                'metadata' => [
                    'processed_files' => count($processedFileIds),
                    'completed_at' => now()->toISOString(),
                    'result_status' => $isFullOrderDelivery ? Shoot::STATUS_DELIVERED : 'partially_delivered',
                    'final_status' => $this->finalStatus,
                    'shoot_service_id' => $this->shootServiceId,
                    'full_order_delivery' => $isFullOrderDelivery,
                    'allow_no_media_delivery' => $this->allowNoMediaDelivery,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('Finalize job failed (fast path)', [
                'shoot_id' => $this->shootId,
                'user_id' => $this->userId,
                'error' => $e->getMessage(),
            ]);

            $progress->fail($this->shootId, $e->getMessage(), FinalizeProgressTracker::STAGE_COMMIT);

            try {
                $shoot = Shoot::query()->find($this->shootId);
                $shoot?->workflowLogs()->create([
                    'user_id' => $this->userId,
                    'action' => 'finalize_failed',
                    'details' => 'Finalize fast-path failed',
                    'metadata' => [
                        'final_status' => $this->finalStatus,
                        'shoot_service_id' => $this->shootServiceId,
                        'failed_at' => now()->toISOString(),
                        'error' => $e->getMessage(),
                    ],
                ]);
            } catch (\Throwable $logEx) {
                Log::warning('Failed to persist finalize_failed log', [
                    'shoot_id' => $this->shootId,
                    'error' => $logEx->getMessage(),
                ]);
            }

            throw $e;
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Single short DB transaction that performs the user-visible "finalize"
     * step. Returns a context array on success, or null on a validated
     * failure (e.g. no files, invalid status) after writing the appropriate
     * finalize_failed workflow log.
     *
     * @return array{shoot: Shoot, is_full_order_delivery: bool, processed_file_ids: array<int,int>, previous_status: ?string}|null
     */
    protected function commit(FinalizeProgressTracker $progress): ?array
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($progress) {
            /** @var Shoot|null $shoot */
            $shoot = Shoot::query()->whereKey($this->shootId)->lockForUpdate()->first();
            if (!$shoot) {
                Log::warning('Finalize aborted: shoot not found', [
                    'shoot_id' => $this->shootId,
                ]);
                $progress->fail($this->shootId, 'Finalize aborted: shoot not found', FinalizeProgressTracker::STAGE_COMMIT);
                return null;
            }

            $previousStatus = $shoot->workflow_status;

            $review = app(\App\Services\Studio\WorkspaceShootReview::class);
            if ($review->isPending($shoot) || $review->isProcessing($shoot)) {
                $progress->fail($this->shootId, 'Full-shoot AI edits must finish review and approval before finalization.', FinalizeProgressTracker::STAGE_COMMIT);
                return null;
            }

            // Resolve optional service-item scope.
            if ($this->shootServiceId) {
                $serviceExists = $shoot->serviceItems()->whereKey($this->shootServiceId)->exists();
                if (!$serviceExists) {
                    $shoot->workflowLogs()->create([
                        'user_id' => $this->userId,
                        'action' => 'finalize_failed',
                        'details' => 'Finalize aborted: selected service item does not belong to this shoot',
                        'metadata' => [
                            'shoot_service_id' => $this->shootServiceId,
                            'failed_at' => now()->toISOString(),
                        ],
                    ]);
                    $progress->fail(
                        $this->shootId,
                        'Selected service item does not belong to this shoot',
                        FinalizeProgressTracker::STAGE_COMMIT
                    );
                    return null;
                }
            }

            $reviewedComponents = [];
            $hasServices = $shoot->serviceItems()->exists();
            // A scoped release must never fall back to whole-shoot legacy approval.
            if (! $hasServices && ($this->deliveryIntent['mode'] ?? null) === \App\Services\Shoots\ShootMediaRelease::MODE) {
                $progress->fail($shoot->id, 'Booked services changed. Review the selected files again.', FinalizeProgressTracker::STAGE_COMMIT);
                return null;
            }
            if ($hasServices) {
                $actor = User::find($this->userId);
                if (! $actor && $this->providerSelections === null) { $progress->fail($shoot->id, 'The delivery actor is unavailable.', FinalizeProgressTracker::STAGE_COMMIT); return null; }
                try {
                    $outcome = $this->providerSelections !== null
                        ? app(\App\Services\Shoots\DeliveryPlanService::class)->commitProviderSelection($shoot, $this->providerSelections, $this->deliveryEventKey)
                        : app(\App\Services\Shoots\DeliveryPlanService::class)->commitSelection($shoot, $actor,
                            $this->deliveryIntent ?? ['shoot_service_id' => $this->shootServiceId, 'idempotency_key' => $this->deliveryEventKey]);
                } catch (\Illuminate\Validation\ValidationException | \Illuminate\Http\Exceptions\HttpResponseException | \Symfony\Component\HttpKernel\Exception\HttpException $error) {
                    $message = $error instanceof \Illuminate\Validation\ValidationException ? collect($error->errors())->flatten()->first()
                        : ($error instanceof \Illuminate\Http\Exceptions\HttpResponseException ? ($error->getResponse()->getData(true)['message'] ?? 'Delivery is no longer allowed.') : $error->getMessage());
                    $progress->fail($shoot->id, $message, FinalizeProgressTracker::STAGE_COMMIT);
                    $shoot->workflowLogs()->create(['user_id' => $actor?->id, 'action' => 'finalize_failed', 'details' => $message]);
                    return null;
                }
                if ($outcome['already_applied']) return ['shoot' => $shoot, 'is_full_order_delivery' => $shoot->workflow_status === 'delivered', 'processed_file_ids' => [], 'previous_status' => $previousStatus, 'already_applied' => true];
                $completedIds = $outcome['file_ids'];
                $reviewedComponents = $outcome['components'] ?? [];
                $serviceIds = $shoot->serviceItems()->get()->filter(fn ($item) => in_array($item->id, $outcome['service_ids'], true)
                    && app(\App\Services\Shoots\DeliveryPlanService::class)->itemResolved($shoot, $item))->modelKeys();
                $allowNoMediaDelivery = false;
            } else {
            // Fetch file IDs we will flip. Intentionally do NOT hydrate file
            // contents (no N+1, no byte copy).
            $fileQuery = ShootFile::query()
                ->where('shoot_id', $shoot->id)
                ->where(fn ($query) => $query->where('workflow_stage', ShootFile::STAGE_COMPLETED)
                    ->orWhere(fn ($query) => $query->where('workflow_stage', ShootFile::STAGE_VERIFIED)->where('is_ai_edited', true)));
            if ($this->shootServiceId) {
                $fileQuery->where('shoot_service_id', $this->shootServiceId);
            }
            $completedIds = $fileQuery->pluck('id')->all();

            $rawCount = ShootFile::query()
                ->where('shoot_id', $shoot->id)
                ->where('workflow_stage', ShootFile::STAGE_TODO)
                ->when($this->shootServiceId, fn ($q) => $q->where('shoot_service_id', $this->shootServiceId))
                ->count();
            $hasEditedWithoutRaw = (clone $fileQuery)->where('workflow_stage', ShootFile::STAGE_COMPLETED)->exists() && $rawCount === 0;
            // Revalidate every mutable eligibility input while the shoot row is
            // locked. A queued request must fail if its actor, status, media,
            // video link or qualifying service changed before execution.
            $actor = User::find($this->userId);
            $allowNoMediaDelivery = $this->allowNoMediaDelivery
                && !$this->shootServiceId
                && app(NoMediaDeliveryEligibility::class)->allows($shoot, $actor);

            $eligible = app(ServiceDeliveryEligibility::class)->resolve(
                $shoot,
                (clone $fileQuery)->get(),
                $allowNoMediaDelivery,
                $this->shootServiceId
            );
            $completedIds = $eligible['file_ids'];
            $serviceIds = $eligible['service_ids'];
            $reviewedServiceOutput = $this->shootServiceId
                && in_array($this->shootServiceId, $serviceIds, true)
                && app(ShootActiveWorkLifecycle::class)->hasActiveWork($shoot)
                && in_array(strtolower((string) $actor?->role), ['admin', 'superadmin', 'super_admin', 'editing_manager'], true);

            $allowedStatuses = [Shoot::STATUS_ACTIVE, Shoot::STATUS_EDITING, Shoot::STATUS_READY, Shoot::STATUS_UPLOADED];
            if (!in_array($shoot->workflow_status, $allowedStatuses, true) && !$hasEditedWithoutRaw && !$allowNoMediaDelivery) {
                $shoot->workflowLogs()->create([
                    'user_id' => $this->userId,
                    'action' => 'finalize_failed',
                    'details' => 'Finalize aborted: invalid shoot status for finalization',
                    'metadata' => [
                        'current_status' => $shoot->workflow_status,
                        'final_status' => $this->finalStatus,
                        'failed_at' => now()->toISOString(),
                    ],
                ]);
                $progress->fail(
                    $this->shootId,
                    'Invalid shoot status for finalization: ' . $shoot->workflow_status,
                    FinalizeProgressTracker::STAGE_COMMIT
                );
                return null;
            }

            if (empty($completedIds) && ! $reviewedServiceOutput && (! $allowNoMediaDelivery
                || (empty($serviceIds) && $shoot->serviceItems()->where('is_deliverable', true)->exists()))) {
                $shoot->workflowLogs()->create([
                    'user_id' => $this->userId,
                    'action' => 'finalize_failed',
                    'details' => 'Finalize aborted: no edited files found',
                    'metadata' => [
                        'eligibility' => 'Service appointment and owned output must be complete.',
                        'current_status' => $shoot->workflow_status,
                        'final_status' => $this->finalStatus,
                        'failed_at' => now()->toISOString(),
                    ],
                ]);
                $progress->fail(
                    $this->shootId,
                    'No edited files to finalize',
                    FinalizeProgressTracker::STAGE_COMMIT
                );
                return null;
            }

            }
            $shoot->workflowLogs()->create([
                'user_id' => $this->userId,
                'action' => 'finalize_started',
                'details' => 'Finalize (fast path) started',
                'metadata' => [
                    'started_at' => now()->toISOString(),
                    'total_files' => count($completedIds),
                    'final_status' => $this->finalStatus,
                    'shoot_service_id' => $this->shootServiceId,
                    'allow_no_media_delivery' => $allowNoMediaDelivery,
                    'shoot_type' => $shoot->shoot_type,
                    'product_status' => $shoot->product_status,
                ],
            ]);

            // ---- The hot path: one UPDATE instead of N Http downloads + N saves.
            if (!empty($completedIds)) {
                ShootFile::query()
                    ->whereIn('id', $completedIds)
                    ->where(fn ($query) => $query->where('workflow_stage', '!=', ShootFile::STAGE_VERIFIED)->orWhereNull('verified_at'))
                    ->update([
                        'workflow_stage' => ShootFile::STAGE_VERIFIED,
                        'verified_at' => now(),
                        'verified_by' => $this->userId,
                    ]);
            }
            app(\App\Services\Shoots\DeliveryPlanService::class)->forgetReleasedFiles($shoot);

            // ---- Service-item rollups.
            foreach ($reviewedComponents as $component) {
                if (! in_array($component['kind'], ['photo', 'video'], true) || $component['method'] === 'manual_no_content') continue;
                $item = $shoot->serviceItems()->with('service.category')->find($component['shoot_service_id']);
                if (! $item) continue;
                if (! app(\App\Services\Shoots\ShootEditingAssignmentService::class)->serviceRequiresEditing($item)) continue;
                $kinds = app(\App\Services\Shoots\DeliveryComponentRequirements::class)->kinds($item);
                $column = $component['kind'] === 'video' && in_array('photo', $kinds, true) ? 'video_editing_completed_at' : 'editing_completed_at';
                DB::table('shoot_service')->where('id', $item->id)->whereNull($column)->update([$column => now()]);
            }
            foreach ($serviceIds as $serviceId) {
                if ($reviewedComponents === []) app(\App\Services\Shoots\ShootEditingAssignmentService::class)->markVerifiedLanesComplete($shoot, $serviceId);
            }
            $isFullOrderDelivery = true;
            $deliverableItems = $shoot->serviceItems()->get();
            foreach ($deliverableItems->whereIn('id', $serviceIds) as $item) {
                // Snapshot inferred open work before delivered statuses would make
                // a missing snapshot look like an untracked historical delivery.
                app(\App\Services\Shoots\DeliveryComponentRequirements::class)->ensure($item);
                $item->forceFill([
                    'workflow_status' => ShootService::WORKFLOW_DELIVERED,
                    'delivery_status' => ShootService::DELIVERY_DELIVERED,
                    'delivered_at' => $item->delivered_at ?? now(),
                    'ready_at' => $item->ready_at ?? now(),
                ]);
                if ($this->providerSelections !== null) $item->saveQuietly();
                else $item->save();
            }
            if ($deliverableItems->isNotEmpty()) {
                $rollups = $shoot->fresh()->syncServiceItemRollups();
                $isFullOrderDelivery = ($rollups['delivery_status'] ?? null) === 'delivered';
                $shoot->refresh();
            }
            if (! $isFullOrderDelivery) {
                app(ShootActiveWorkLifecycle::class)->begin($shoot);
                app(ShootActiveWorkLifecycle::class)->reconcile($shoot);
            }

            if ($isFullOrderDelivery) {
                $shoot->updateWorkflowStatus(Shoot::STATUS_DELIVERED, $this->userId, $this->providerSelections !== null);
                app(ShootActiveWorkLifecycle::class)->reconcile($shoot);

                // Staff finalize is the explicit release for legacy-imported bookings
                // that were muted on import. Clear the mute inside the same commit so
                // the queued delivery email sees an unmuted shoot.
                if (! $shoot->isInternalTestShoot() && ! $this->suppressSideEffects) {
                    $shoot->releaseExternalNotifications('finalize_delivered');
                    $shoot->refresh();
                }

                if ($shoot->client_id && ! $shoot->isInternalTestShoot() && ! $this->suppressSideEffects) {
                    ClientDeliveryNotification::query()->firstOrCreate(
                        [
                            'user_id' => $shoot->client_id,
                            'delivery_event_key' => $this->deliveryEventKey,
                        ],
                        [
                            'shoot_id' => $shoot->id,
                            'delivered_at' => now(),
                        ]
                    );
                }
            }

            // Freeze the delivery order while we still hold the shoot row lock.
            // Everything downstream of this transaction — the ZIP archive, the
            // Dropbox local-cache hand-off, the Bright MLS manifest and the
            // client email's download link — runs asynchronously on separate
            // workers, so each would otherwise re-derive the order at its own
            // pick-up time. A reorder landing between two of those jobs would
            // then ship a ZIP in one sequence and an MLS manifest in another.
            // Taking the snapshot here means a concurrent reorder either commits
            // before us and is captured, or blocks on the lock and afterwards
            // refreshes the snapshot itself (see reorderFiles).
            try {
                app(\App\Services\Shoots\DeliveryMediaOrderService::class)->snapshot($shoot);
            } catch (\Throwable $e) {
                // Delivery must never fail over ordering bookkeeping; without a
                // snapshot the consumers fall back to live sort_order ordering.
                Log::warning('Failed to snapshot delivery media order', [
                    'shoot_id' => $shoot->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if (! $this->suppressSideEffects && ! $shoot->isInternalTestShoot() && ($isFullOrderDelivery || $serviceIds !== [])) {
                // Publish pending progress before afterCommit can expose the
                // outbox to a fast worker. Never regress its terminal result.
                $progress->stageRunning($this->shootId, FinalizeProgressTracker::STAGE_DELIVERY_EMAIL, 'Delivery notification queued.');
                app(\App\Services\Messaging\ShootDeliveryNotificationOutbox::class)->record($shoot, $this->deliveryEventKey, $isFullOrderDelivery, $serviceIds);
            }

            return [
                'shoot' => $shoot,
                'is_full_order_delivery' => $isFullOrderDelivery,
                'processed_file_ids' => $completedIds,
                'previous_status' => $previousStatus,
                'service_ids' => $serviceIds,
            ];
        }), 'shoot-finalize');
    }

    /**
     * Dispatch per-file best-effort local-cache jobs. These only do meaningful
     * work for files that have a dropbox_path and no local copy; the job
     * itself is idempotent.
     */
    protected function dispatchLocalCacheJobs(array $fileIds, FinalizeProgressTracker $progress): void
    {
        $progress->stageSkipped($this->shootId, FinalizeProgressTracker::STAGE_LOCAL_CACHE, 'Media is stored locally');
    }

    /**
     * Re-sequence ids to match the shoot's frozen delivery snapshot.
     *
     * Ids missing from the snapshot keep their incoming (live delivery order)
     * position at the end, so a file uploaded after finalize is still cached.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    protected function orderByDeliverySnapshot(array $ids): array
    {
        $shoot = Shoot::query()->find($this->shootId);
        if (!$shoot) {
            return $ids;
        }

        $snapshot = app(\App\Services\Shoots\DeliveryMediaOrderService::class)->snapshotIds($shoot);
        if (empty($snapshot)) {
            return $ids;
        }

        $positions = array_flip($snapshot);
        $known = [];
        $unknown = [];
        foreach ($ids as $id) {
            if (array_key_exists($id, $positions)) {
                $known[$id] = $positions[$id];
                continue;
            }

            $unknown[] = $id;
        }

        asort($known);

        return array_merge(array_keys($known), $unknown);
    }

    protected function dispatchMlsPublish(bool $isFullOrderDelivery, FinalizeProgressTracker $progress): void
    {
        if (!$isFullOrderDelivery) {
            $progress->stageSkipped(
                $this->shootId,
                FinalizeProgressTracker::STAGE_MLS_PUBLISH,
                'MLS publish runs on full delivery only'
            );
            return;
        }

        try {
            PublishShootToBrightMlsJob::dispatch($this->shootId, $this->userId);
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch PublishShootToBrightMlsJob', [
                'shoot_id' => $this->shootId,
                'error' => $e->getMessage(),
            ]);
            $progress->stageFailed($this->shootId, FinalizeProgressTracker::STAGE_MLS_PUBLISH, $e->getMessage());
        }
    }

    protected function dispatchReadyEmail(bool $isFullOrderDelivery, FinalizeProgressTracker $progress): void
    {
        try {
            SendShootReadyEmailJob::dispatch(
                $this->shootId,
                $this->shootServiceId,
                $isFullOrderDelivery,
                $isFullOrderDelivery
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch SendShootReadyEmailJob', [
                'shoot_id' => $this->shootId,
                'error' => $e->getMessage(),
            ]);
            $progress->stageFailed($this->shootId, FinalizeProgressTracker::STAGE_DELIVERY_EMAIL, $e->getMessage());
        }
    }
}
