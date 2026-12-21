<?php

namespace App\Services\Shoots;

use App\Exceptions\PublicApiResponseException;
use App\Models\{Shoot, ShootFile, ShootService, User};
use App\Services\RolePermissionService;
use App\Services\Studio\WorkspaceShootReview;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * File-level review inside the ordinary delivery workflow. Never grants editors
 * general finalization, access to other services, or an exception to payment.
 */
class ShootMediaRelease
{
    public const MODE = 'selected_media';

    public function __construct(
        private readonly DeliveryPlanService $planner,
        private readonly ShootClientReleaseAccessService $release,
        private readonly ShootAuthorizationSupport $access,
        private readonly ShootEditingAssignmentService $assignments,
    ) {}

    public function authorize(Shoot $shoot, User $actor): void
    {
        abort_unless($actor->isAccountEligibleForAuthentication() && ! $shoot->isImportDraft()
            && $this->access->canViewShootDetails($shoot, $actor)
            && ($this->planner->canFinalize($actor) || ($actor->role === 'editor'
                && app(RolePermissionService::class)->userCan($actor, 'media', 'upload')
                && $this->assignments->editorHasAssignment($shoot, $actor))), 403);
    }

    /** A dispatch or revision task alone does not grant client release rights. */
    private function assigned(Shoot $shoot, User $actor, ?ShootService $item, ShootFile $file): bool
    {
        if ($actor->role !== 'editor') return true;
        if (! $item || ! $file->shoot_service_id || ! $this->assignments->isEditable($file)) return false;
        $kind = $this->planner->contentKind($file);
        if (! in_array($kind, ['photo', 'video'], true)) return false;
        if ($kind === 'video' && $item->video_editor_id) return (int) $item->video_editor_id === (int) $actor->id;
        if ($kind === 'video' && $item->service?->uploadIntakeType() === \App\Models\Service::INTAKE_PHOTO_VIDEO) return false;
        if ($item->editor_id) return (int) $item->editor_id === (int) $actor->id;
        return ! $item->video_editor_id && (int) $shoot->editor_id === (int) $actor->id
            && $this->assignments->canEditorAccessFile($shoot, $file, $actor);
    }

    /** The full delivery plan never leaves the server for an editor. */
    public function review(Shoot $shoot, User $actor): array
    {
        return $this->snapshot($shoot, $actor)[0];
    }

    private function snapshot(Shoot $shoot, User $actor): array
    {
        $this->authorize($shoot, $actor);
        $this->planner->forgetReleasedFiles($shoot);
        $plan = $this->planner->plan($shoot, $actor);
        $items = $shoot->serviceItems()->with(['service', 'unit'])->get()->keyBy('id');
        $shoot->setRelation('serviceItems', $items->values());
        $components = collect($plan['components'])->keyBy('id');
        $review = app(WorkspaceShootReview::class);
        $hold = $review->isPending($shoot) || $review->isProcessing($shoot);
        $suspended = collect([$shoot->status, $shoot->workflow_status])->contains(fn ($status) =>
            in_array(strtolower((string) $status), ['on_hold', 'hold_on', 'cancelled', 'canceled', 'declined', 'requested', 'import_draft'], true));
        $locked = $this->release->isPublicReleaseLocked($shoot);
        $paymentLocks = [];
        $rows = [];
        $fileLookup = $components->map(fn ($component) => array_fill_keys($component['file_ids'], true));
        $files = $shoot->files()->whereIn('workflow_stage', ['completed', 'verified'])->orderBy('id')->get();
        foreach ($files as $file) {
            $item = $file->shoot_service_id ? $items->get($file->shoot_service_id) : ($items->count() === 1 ? $items->first() : null);
            if (! $this->assigned($shoot, $actor, $item, $file)) continue;
            $file->setRelation('shoot', $shoot)->setRelation('serviceItem', $item);
            $item?->setRelation('shoot', $shoot);
            $component = $components->get($item?->id.':'.$this->planner->contentKind($file));
            $visible = clone $file;
            $visible->is_hidden = false;
            $visible->is_client_hidden = false;
            $blocked = match (true) {
                ! $this->planner->usableOutput($visible) => 'Excluded type, flag or safety check',
                $suspended => 'Shoot on hold or unavailable',
                $hold => 'Finish the full-shoot AI review first',
                $item?->cancelled_at !== null || $item?->workflow_status === 'cancelled' || $item?->delivery_status === 'cancelled' => 'Service cancelled',
                default => null,
            };
            $state = 'blocked';
            $reason = $blocked;
            if (! $blocked) {
                if ($file->isClientHidden()) {
                    $state = 'restore';
                    $reason = data_get($file->metadata, 'client_hidden_restore_is_hidden')
                        ? 'Client gallery choice stays hidden' : 'Remove staff hold and recheck approval';
                } elseif ($file->is_hidden) {
                    $reason = 'Hidden by gallery selection';
                } elseif ($this->release->isApprovedFile($shoot, $file)) {
                    $state = 'released';
                } elseif ($component && in_array('media', $component['methods'], true)
                    && isset($fileLookup[$component['id']][$file->id])) {
                    $state = 'ready';
                } else {
                    $reason = $component['reason'] ?? ($item ? 'Needs service review' : 'Assign a booked service first');
                }
            }
            $paymentLocks[$item?->id ?? 0] ??= $locked && ($shoot->require_full_payment_before_downloads || ! $item?->is_unlocked_for_delivery);
            $rows[] = [
                'id' => $file->id, 'version' => (int) ($file->content_version ?: 1), 'filename' => $file->filename,
                'component_id' => $component['id'] ?? null, 'service' => $item?->service?->name,
                'unit_id' => $item?->shoot_unit_id, 'unit' => $item?->unit?->label,
                'state' => $state, 'reason' => $reason, 'payment_locked' => $paymentLocks[$item?->id ?? 0],
            ];
        }
        $revision = hash('sha256', json_encode([$actor->id, $shoot->client_id, $plan['revision'], $rows], JSON_THROW_ON_ERROR));
        return [['revision' => $revision, 'files' => $rows], $plan];
    }

    private function selection(array $review, array $input, string $state): array
    {
        if (! hash_equals($review['revision'], $input['revision'])) {
            $this->conflict('Media, assignment or access changed. Review the current files.');
        }
        $rows = collect($review['files'])->keyBy('id')->only($input['file_ids']);
        if ($rows->count() !== count($input['file_ids']) || ! $rows->every(fn ($row) => $row['state'] === $state)) {
            throw ValidationException::withMessages(['file_ids' => 'Select only eligible files in your current assignment.']);
        }
        return $rows->values()->all();
    }

    /** Validate again inside the finalizer's write transaction, before any changes. */
    public function prepare(Shoot $shoot, User $actor, array $input): array
    {
        $this->authorize($shoot, $actor);
        $existing = DB::table('shoot_delivery_receipts')->where('shoot_id', $shoot->id)
            ->where('operation_key', $input['idempotency_key'])->get();
        if ($existing->isNotEmpty()) {
            $same = $existing->every(function ($row) use ($actor, $input) {
                $proof = json_decode($row->evidence, true);
                return (int) $row->actor_id === (int) $actor->id && ($proof['operation_mode'] ?? null) === self::MODE
                    && ($proof['request_plan_revision'] ?? null) === $input['revision']
                    && (string) $row->reason === (string) ($input['reason'] ?? '');
            });
            $prior = $existing->flatMap(fn ($row) => array_column(json_decode($row->evidence, true)['files'] ?? [], 'id'))->sort()->values()->all();
            if (! $same || $prior !== $input['file_ids']) $this->conflict('This release key already belongs to a different selection.');
            return [null, null];
        }
        [$review, $plan] = $this->snapshot($shoot, $actor);
        $rows = $this->selection($review, $input, 'ready');
        $ids = array_values(array_unique(array_column($rows, 'component_id')));
        $released = $this->planner->releasedFileIds($shoot);
        $plan['components'] = collect($plan['components'])->whereInStrict('id', $ids)
            ->map(function ($component) use ($input, $released) {
                $component['partial'] = array_diff($component['file_ids'], $input['file_ids'], $released) !== [];
                $component['file_ids'] = array_values(array_intersect($component['file_ids'], $input['file_ids']));
                $selected = array_fill_keys($component['file_ids'], true);
                $component['versions'] = array_values(array_filter($component['versions'], fn ($entry) => isset($selected[$entry['id']])));
                return $component;
            })->values()->all();
        return [[
            'mode' => self::MODE, 'file_ids' => $input['file_ids'], 'revision' => $input['revision'],
            'component_ids' => $ids, 'component_methods' => array_fill_keys($ids, 'media'),
            'confirmed' => true, 'allow_without_content' => false, 'reason' => $input['reason'] ?? '',
            'plan_revision' => $plan['revision'], 'request_plan_revision' => $input['revision'],
            'idempotency_key' => $input['idempotency_key'],
        ], $plan];
    }

    /** Restoring a staff hold is separate from approving a new version or billing. */
    public function restore(Shoot $shoot, User $actor, array $input): void
    {
        LockedWrite::run(fn () => DB::transaction(function () use ($shoot, $actor, $input) {
            $current = Shoot::whereKey($shoot->id)->lockForUpdate()->firstOrFail();
            $actor = $actor->fresh();
            abort_unless($actor, 403);
            $review = $this->review($current, $actor);
            $rows = $this->selection($review, $input, 'restore');
            app(ShootMediaInteractionService::class)->setClientHidden($current, $input['file_ids'], false, $actor, requireApproval: true);
            $current->workflowLogs()->create(['user_id' => $actor->id, 'action' => 'client_media_restored',
                'details' => $input['reason'] ?: 'Restored client visibility after review.',
                'metadata' => ['versions' => array_column($rows, 'version', 'id'), 'operation_key' => $input['idempotency_key']]]);
            $this->planner->forgetReleasedFiles($current);
        }), 'shoot.media.restore');
    }

    private function conflict(string $message): never
    {
        throw new PublicApiResponseException(response()->json(['message' => $message], 409));
    }
}
