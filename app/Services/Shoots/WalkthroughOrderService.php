<?php

namespace App\Services\Shoots;

use App\Jobs\BuildWalkthroughOrder;
use App\Models\Shoot;
use App\Models\ShootFile;
use App\Models\User;
use App\Support\LockedWrite;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class WalkthroughOrderService
{
    public const MAX_PHOTOS = 240;

    private const STALE = 'These photos or their saved order changed. Run Auto again.';

    private const FAILED = 'Auto could not arrange these photos. Try again or use Manual sort.';

    public function __construct(
        private ShootAuthorizationSupport $access,
        private ShootDownloadAssetClassifier $assets,
        private DeliveryPlanService $deliveryPlan,
        private ShootClientReleaseAccessService $releaseAccess,
        private DeliveryMediaOrderService $deliveryOrder,
        private ShootMediaMutationSupportService $mutationSupport,
        private WalkthroughPhotoClassifier $classifier,
        private WalkthroughPhotoEvidence $evidence,
        private WalkthroughPhotoSorter $sorter,
    ) {}

    /** @param list<int> $fileIds */
    public function start(Shoot $shoot, User $actor, array $fileIds): array
    {
        $this->authorize($shoot, $actor);
        abort_unless($this->classifier->isConfigured(), 503, 'Auto photo sorting is temporarily unavailable.');

        [$version, $signature] = DB::transaction(function () use ($shoot, $actor, $fileIds) {
            $fresh = Shoot::findOrFail($shoot->id);
            $this->authorize($fresh, $actor);
            $photos = $this->photos($fresh, $actor, $fileIds);

            return [$this->deliveryOrder->currentVersion($fresh), $this->signature($fresh, $actor, $photos, $this->positions($fresh))];
        });

        $cache = $this->cache();
        $requestKey = 'walkthrough-order-request:'.hash('sha256', "{$shoot->id}:{$actor->id}:{$version}:{$signature}");
        try {
            return $cache->lock($requestKey.':lock', 15)->block(3, function () use ($cache, $requestKey, $shoot, $actor, $version, $signature, $fileIds) {
                $existing = $cache->get($requestKey);
                if (is_string($existing)) {
                    $proposal = $cache->get($this->proposalKey($existing));
                    if (is_array($proposal) && in_array($proposal['status'], ['queued', 'processing', 'ready'], true)) {
                        return $this->publicState($proposal);
                    }
                }

                $id = Str::uuid()->toString();
                $proposal = [
                    'id' => $id,
                    'status' => 'queued',
                    'actor_id' => $actor->id,
                    'shoot_id' => $shoot->id,
                    'input_ids' => $fileIds,
                    'version' => $version,
                    'signature' => $signature,
                ];
                $this->store($proposal);
                try {
                    LockedWrite::run(fn () => Bus::dispatch(new BuildWalkthroughOrder($id)), 'walkthrough-order.dispatch');
                    LockedWrite::run(fn () => $cache->put($requestKey, $id, now()->addMinutes(30)), 'walkthrough-order.dedupe');
                } catch (Throwable $exception) {
                    $this->fail($id, $exception);
                    throw $exception;
                }

                return $this->publicState($proposal);
            });
        } catch (LockTimeoutException) {
            abort(409, 'Auto is already starting for these photos. Try again in a moment.');
        }
    }

    public function status(Shoot $shoot, User $actor, string $id): array
    {
        $proposal = $this->authorizedProposal($shoot, $actor, $id);
        if (in_array($proposal['status'], ['queued', 'processing', 'ready'], true)
            && $this->deliveryOrder->currentVersion($shoot) !== $proposal['version']) {
            return $this->publicState([...$proposal, 'status' => 'stale', 'message' => self::STALE]);
        }

        if ($proposal['status'] === 'ready') {
            try {
                $this->validateCurrent($proposal);
            } catch (HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [403, 404, 409], true)) {
                    throw $exception;
                }

                return $this->publicState([...$proposal, 'status' => 'stale', 'message' => self::STALE]);
            }
        }

        return $this->publicState($proposal);
    }

    /** @param list<int> $fileIds */
    public function apply(Shoot $shoot, User $actor, string $id, array $fileIds): array
    {
        $proposal = $this->authorizedProposal($shoot, $actor, $id);
        abort_unless($proposal['status'] === 'ready', 409, self::STALE);
        $inputIds = $proposal['input_ids'];
        $submitted = $fileIds;
        sort($inputIds, SORT_NUMERIC);
        sort($submitted, SORT_NUMERIC);
        abort_unless($inputIds === $submitted, 422, 'Save all and only the photos from this Auto preview.');

        $version = LockedWrite::run(fn () => DB::transaction(function () use ($shoot, $actor, $proposal, $fileIds) {
            // Acquire the SQLite writer (and MySQL shoot row) before checking the
            // proposal. A conflict rolls back the increment along with every write.
            $version = $this->deliveryOrder->bumpVersion(clone $shoot);
            abort_unless($version === $proposal['version'] + 1, 409, self::STALE);

            $fresh = Shoot::findOrFail($shoot->id);
            $this->authorize($fresh, $actor);
            $photos = $this->photos($fresh, $actor, $fileIds, 409);
            $positions = $this->positions($fresh, true);
            abort_unless($this->signature($fresh, $actor, $photos, $positions) === $proposal['signature'], 409, self::STALE);

            $this->savePositions($fresh, $positions, $fileIds);
            $this->deliveryOrder->refreshSnapshotIfPresent($fresh);

            return $version;
        }), 'walkthrough-order.apply');
        $this->mutationSupport->clearShootFilesCache($shoot, $actor);

        return ['message' => 'File order saved', 'count' => count($fileIds), 'media_order_version' => $version];
    }

    public function process(string $id): void
    {
        $cache = $this->cache();
        $cache->lock($this->proposalKey($id).':processing', 500)->get(function () use ($cache, $id) {
            $proposal = $cache->get($this->proposalKey($id));
            if (! is_array($proposal) || $proposal['status'] !== 'queued') {
                return;
            }

            try {
                $this->store([...$proposal, 'status' => 'processing']);
                [$shoot, $actor, $photos, $positions] = $this->validateCurrent($proposal);
                $photoById = $photos->keyBy('id');
                // Both upload runs and curated room angles already share a useful
                // baseline. Preserve it when individual camera clocks disagree.
                $baseline = $positions->filter(fn ($slot) => isset($photoById[$slot->id]))
                    ->map(fn ($slot) => $photoById[$slot->id])->values();
                $labels = $this->evidence->analyze($shoot, $actor, $baseline, $cache,
                    fn (array $inputs) => $this->assertBatchCurrent($proposal, $shoot, $actor, $inputs));
                if (count($labels) < 2) {
                    $this->store([...$proposal, 'status' => 'failed', 'message' => 'Auto needs at least two available photo previews.']);

                    return;
                }

                $this->validateCurrent($proposal);
                $ids = $baseline->modelKeys();
                $sources = $baseline->pluck('source_file_id', 'id')->filter()->all();
                $ordered = $this->sorter->sort($ids, $labels, $sources);
                $this->store([...$proposal, 'status' => 'ready', 'file_ids' => $ordered]);
            } catch (HttpExceptionInterface $exception) {
                $status = in_array($exception->getStatusCode(), [403, 404, 409], true) ? 'stale' : 'failed';
                $this->store([...$proposal, 'status' => $status, 'message' => $status === 'stale' ? self::STALE : self::FAILED]);
            } catch (Throwable $exception) {
                $this->fail($id, $exception);
            }
        });
    }

    public function fail(string $id, Throwable $exception): void
    {
        $proposal = $this->cache()->get($this->proposalKey($id));
        if (is_array($proposal) && in_array($proposal['status'], ['queued', 'processing'], true)) {
            Log::error('Auto photo sorting failed', ['shoot_id' => $proposal['shoot_id'], 'exception_type' => get_class($exception)]);
            $this->store([...$proposal, 'status' => 'failed', 'message' => self::FAILED]);
        }
    }

    private function authorize(Shoot $shoot, User $actor): void
    {
        abort_unless($actor->isAccountEligibleForAuthentication(), 403);
        $this->access->ensureShootAccess($shoot, $actor);
        abort_if($shoot->isImportDraft() || ($this->access->isClientUser($actor) && (int) $shoot->client_id !== (int) $actor->id), 403);
        abort_unless($this->access->hasRole($actor, ['admin', 'superadmin', 'editing_manager', 'photographer', 'editor'])
            || $this->access->canManageCustomerMediaCuration($shoot, $actor), 403);
    }

    private function authorizedProposal(Shoot $shoot, User $actor, string $id): array
    {
        $this->authorize($shoot, $actor);
        $proposal = $this->cache()->get($this->proposalKey($id));
        abort_unless(is_array($proposal) && (int) $proposal['actor_id'] === (int) $actor->id
            && (int) $proposal['shoot_id'] === (int) $shoot->id, 404, 'Auto preview expired or could not be found.');

        return $proposal;
    }

    /** @return array{Shoot, User, Collection<int, ShootFile>, Collection<int, ShootFile>} */
    private function validateCurrent(array $proposal): array
    {
        return DB::transaction(function () use ($proposal) {
            $shoot = Shoot::find($proposal['shoot_id']);
            $actor = User::find($proposal['actor_id']);
            abort_unless($shoot && $actor, 409, self::STALE);
            $this->authorize($shoot, $actor);
            abort_unless($this->deliveryOrder->currentVersion($shoot) === $proposal['version'], 409, self::STALE);
            $photos = $this->photos($shoot, $actor, $proposal['input_ids'], 409);
            $positions = $this->positions($shoot);
            abort_unless($this->signature($shoot, $actor, $photos, $positions) === $proposal['signature'], 409, self::STALE);

            return [$shoot, $actor, $photos, $positions];
        });
    }

    /** Verify permissions and rendition identity again immediately before sending a batch. */
    private function assertBatchCurrent(array $proposal, Shoot $shoot, User $actor, array $inputs): void
    {
        DB::transaction(function () use ($proposal, $shoot, $actor, $inputs) {
            $currentShoot = Shoot::findOrFail($shoot->id);
            $currentActor = User::findOrFail($actor->id);
            $this->authorize($currentShoot, $currentActor);
            abort_unless($this->deliveryOrder->currentVersion($currentShoot) === $proposal['version'], 409, self::STALE);
            $current = $this->photos($currentShoot, $currentActor, array_keys($inputs), 409);
            $currentInputs = $current->mapWithKeys(fn ($file) => [$file->id => [
                $file->content_version, $file->getRawOriginal('processed_at'),
                $this->evidence->paths($currentShoot, $file, $currentActor),
            ]])->all();
            ksort($inputs, SORT_NUMERIC);
            abort_unless($inputs === $currentInputs, 409, self::STALE);
        });
    }

    /** @return Collection<int, ShootFile> */
    private function photos(Shoot $shoot, User $actor, array $fileIds, int $invalidStatus = 422): Collection
    {
        $photos = $shoot->files()->with('serviceItem.service.category')->whereIn('id', $fileIds)->orderBy('id')->get();
        $curator = $this->access->canManageCustomerMediaCuration($shoot, $actor);
        $contractor = $this->access->hasRole($actor, ['photographer', 'editor']);
        $customer = $this->access->isCustomerMediaCurator($actor);
        $clientComponents = $this->access->isClientUser($actor) && $this->deliveryPlan->usesComponents($shoot);

        abort_unless($photos->count() === count($fileIds), $invalidStatus, $invalidStatus === 409 ? self::STALE : 'Choose edited photos from this shoot.');
        foreach ($photos as $photo) {
            $canCurate = ($contractor || ! $customer) && $this->access->canInteractWithShootMediaFile($shoot, $photo, $actor);
            $canCurate = $canCurate || ($curator && $this->access->isCustomerCuratableFile($photo));
            abort_unless($canCurate && (! $clientComponents || $this->releaseAccess->isApprovedFile($shoot, $photo)), $invalidStatus,
                $invalidStatus === 409 ? self::STALE : 'Choose photos you can curate on this shoot.');
            abort_unless($this->eligible($photo), $invalidStatus, $invalidStatus === 409 ? self::STALE : 'Auto sorts visible edited photos only.');
        }

        return $photos;
    }

    private function eligible(ShootFile $photo): bool
    {
        return in_array(strtolower((string) $photo->media_type), ['edited', 'drone', 'image', ''], true)
            && in_array($photo->workflow_stage, [ShootFile::STAGE_COMPLETED, ShootFile::STAGE_VERIFIED], true)
            && ! $photo->is_hidden && ! $photo->isClientHidden() && ! $photo->isExtra()
            && ! $photo->isBlockedFromDelivery() && ! $photo->isIguideOfflinePackage()
            && ! data_get($photo->metadata, 'reference_only') && ! $this->access->isRawCameraFile($photo)
            && $this->assets->type($photo) === 'photos';
    }

    private function positions(Shoot $shoot, bool $lock = false): Collection
    {
        return $shoot->files()->inDeliveryOrder()->when($lock, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'sort_order', 'album_id', 'shoot_service_id']);
    }

    private function signature(Shoot $shoot, User $actor, Collection $photos, Collection $positions): string
    {
        return hash('sha256', json_encode([
            $this->evidence->version(),
            $positions->map(fn ($photo) => [$photo->id, $photo->sort_order, $photo->album_id, $photo->shoot_service_id])->all(),
            $photos->map(fn ($photo) => [
                $photo->id, $photo->content_version, $photo->getRawOriginal('processed_at'),
                $photo->filename, $photo->workflow_stage, $photo->media_type, $photo->source_file_id,
                $this->evidence->paths($shoot, $photo, $actor),
            ])->all(),
        ], JSON_THROW_ON_ERROR));
    }

    /** Permute the eligible slots, keeping all other media in their previous canonical sequence. */
    private function savePositions(Shoot $shoot, Collection $positions, array $fileIds): void
    {
        $selected = array_fill_keys($fileIds, true);
        $byId = $positions->keyBy('id');
        $offset = 0;
        $target = [];
        foreach ($positions as $photo) {
            $id = isset($selected[$photo->id]) ? $fileIds[$offset++] : $photo->id;
            $target[$id] = $photo->sort_order;
        }

        // Keep the existing slot numbers whenever they yield the requested
        // order. Resolve historical duplicate/unplaced slots only if needed.
        $realized = array_keys($target);
        $slotKey = fn ($id) => [($target[$id] ?? 0) > 0 ? 0 : 1, $target[$id] === null ? 0 : 1, $target[$id] ?? 0, $id];
        usort($realized, fn ($a, $b) => $slotKey($a) <=> $slotKey($b));
        $unplaced = array_filter(array_intersect_key($target, $selected), fn ($position) => ($position ?? 0) <= 0);
        if ($unplaced !== [] || $realized !== array_keys($target)) {
            $target = array_combine(array_keys($target), range(1, count($target)));
        }
        $changes = array_filter($target, fn ($position, $id) => $byId[$id]->sort_order !== $position, ARRAY_FILTER_USE_BOTH);
        foreach (array_chunk($changes, 200, true) as $batch) {
            $ids = array_keys($batch);
            $cases = str_repeat(' WHEN ? THEN ?', count($batch));
            $where = implode(',', array_fill(0, count($batch), '?'));
            $bindings = [];
            foreach ($batch as $id => $position) {
                $bindings[] = $id;
                $bindings[] = $position;
            }
            DB::update("UPDATE shoot_files SET sort_order = CASE id{$cases} END WHERE shoot_id = ? AND id IN ({$where})",
                [...$bindings, $shoot->id, ...$ids]);
        }
    }

    private function cache(): Repository
    {
        // PHP-FPM and the Studio worker use different Unix accounts.
        return Cache::store('database');
    }

    private function proposalKey(string $id): string
    {
        return 'walkthrough-order-proposal:'.$id;
    }

    private function store(array $proposal): void
    {
        $key = $this->proposalKey($proposal['id']);
        LockedWrite::run(fn () => $this->cache()->put($key, $proposal, now()->addMinutes(30)), 'walkthrough-order.store');
    }

    private function publicState(array $proposal): array
    {
        $fields = $proposal['status'] === 'ready' ? ['id', 'status', 'file_ids'] : ['id', 'status', 'message'];

        return array_intersect_key($proposal, array_flip($fields));
    }
}
