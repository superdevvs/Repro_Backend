<?php

namespace App\Services\LightboxAi;

use App\Events\ShootGalleryChanged;
use App\Jobs\StageLightboxVersion;
use App\Models\{LightboxAiEdit, ShootFile, ShootFileVersion, User};
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\Media\MediaStorage;
use App\Services\Shoots\MediaVersionPublisher;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\{DB, Storage};

class EditPublisher
{
    public function publish(LightboxAiEdit $edit, User $actor, bool $confirmSize, int $expectedVersion): LightboxAiEdit
    {
        return $this->request($edit, $actor, $expectedVersion, false, $confirmSize);
    }

    public function undo(LightboxAiEdit $edit, User $actor, int $expectedVersion): LightboxAiEdit
    {
        return $this->request($edit, $actor, $expectedVersion, true, true);
    }

    private function request(LightboxAiEdit $edit, User $actor, int $expected, bool $undo, bool $confirmed): LightboxAiEdit
    {
        abort_if(MarketingStudioAccess::rep($actor), 403, 'A rep can save a private edit without changing the gallery.');

        return LockedWrite::run(fn () => DB::transaction(function () use ($edit, $actor, $expected, $undo, $confirmed) {
            $edit = LightboxAiEdit::lockForUpdate()->findOrFail($edit->id);
            abort_unless((int) $edit->actor_id === (int) $actor->id, 404);
            $file = ShootFile::findOrFail($edit->shoot_file_id);
            app(EditAccess::class)->authorizeJob($actor, $file->shoot()->firstOrFail(), $file, $edit);
            if ($undo ? $edit->undone_at : $edit->published_at) return $edit;
            if ($edit->source_kind === 'ordered') {
                abort_if($undo, 409);
                $orders = app(OrderedEdits::class);
                $shoot = $file->shoot()->firstOrFail();
                $orders->orders($actor, $shoot, $file, true);
                $order = $orders->orderFor($edit, $actor, $shoot, $file);
                abort_if($edit->status !== 'publishing' && ! $orders->available($order, $file), 409, 'This order already has a selected result.');
            }
            if ($edit->status === 'publishing') {
                abort_unless(($edit->phase === 'undoing') === $undo, 409, 'A gallery update is in progress.');
                return $edit;
            }
            abort_unless($expected === (int) ($file->content_version ?: 1), 409, 'This photo changed. Reopen it to review the current version.');
            if ($undo) {
                $prior = ShootFileVersion::findOrFail($edit->version_id);
                abort_unless($edit->status === 'published' && (int) $prior->published_file_id === (int) $file->id
                    && $prior->status === 'published' && (int) $prior->version === $expected, 409, 'Only the current gallery edit can be undone.');
            } else {
                abort_unless($edit->status === 'ready' && ! $edit->expires_at?->isPast(), 409, 'This edited photo is unavailable.');
                app(EditAccess::class)->assertCurrent($edit);
                if (! $confirmed && $actor->role === 'client') {
                    [$w, $h] = $this->dimensions($file);
                    abort_if(! $w || ! $h || ! $edit->width || ! $edit->height || $edit->width < $w || $edit->height < $h,
                        422, 'Confirm the output dimensions before updating the gallery.');
                }
            }
            $edit->update(['status' => 'publishing', 'phase' => $undo ? 'undoing' : 'saving', 'error' => null]);
            StageLightboxVersion::dispatch($edit->id, $expected, $undo, $edit->width, $edit->height)->beforeCommit();
            return $edit;
        }), 'lightbox.publish.request');
    }

    public function dimensions(ShootFile $file): array
    {
        $metadata = $file->metadata ?? [];
        if (($metadata['width'] ?? 0) && ($metadata['height'] ?? 0)) return [(int) $metadata['width'], (int) $metadata['height']];
        $path = app(MediaStorage::class)->absolutePath((string) ($file->path ?: $file->storage_path));
        $size = $path && is_file($path) ? @getimagesize($path) : false;
        return $size ? [$size[0], $size[1]] : [null, null];
    }

    public function stage(LightboxAiEdit $edit, int $expected, bool $undo, ?int $approvedWidth = null, ?int $approvedHeight = null): void
    {
        if ($edit->status !== 'publishing' || ($edit->phase === 'undoing') !== $undo) return;
        $file = ShootFile::findOrFail($edit->shoot_file_id);
        $actor = User::findOrFail($edit->actor_id);
        abort_if(MarketingStudioAccess::rep($actor), 403);
        app(EditAccess::class)->authorizeJob($actor, $file->shoot()->firstOrFail(), $file, $edit);
        abort_unless((int) $file->content_version === $expected, 409, 'The gallery version changed during saving.');
        $metadata = ['origin' => 'ai', 'lightbox_edit_id' => $edit->id, 'lightbox_operation' => $undo ? 'undo' : 'publish'];
        if ($edit->source_kind === 'ordered') {
            $order = app(OrderedEdits::class)->orderFor($edit, $actor, $file->shoot()->firstOrFail(), $file);
            $metadata['ordered_service_id'] = $order['id'];
        }
        $temporary = false;
        if ($undo) {
            $previous = ShootFileVersion::where('published_file_id', $file->id)->where('version', $expected - 1)->firstOrFail();
            $snapshot = $previous->snapshot;
            $key = $snapshot['path'] ?? $snapshot['storage_path'] ?? '';
            $storage = app(MediaStorage::class);
            $path = $storage->absolutePath($key);
            if (! $path) { $temporary = true; $path = $storage->downloadToTemp($key); }
            $metadata['restored_version_id'] = $previous->id;
            $metadata['restore_ai_flag'] = (bool) ($snapshot['is_ai_edited'] ?? false);
            $metadata['ai_editing_metadata'] = $snapshot['ai_editing_metadata'] ?? null;
        } else {
            app(EditAccess::class)->assertCurrent($edit);
            $path = Storage::disk('studio_media_enhancements')->path(app(EditArtifacts::class)->clean($edit));
            $size = @getimagesize($path);
            abort_unless($size, 422, 'The export is not a readable image.');
            if ($actor->role === 'client' && (($approvedWidth && $size[0] < $approvedWidth) || ($approvedHeight && $size[1] < $approvedHeight))) {
                LockedWrite::run(fn () => LightboxAiEdit::whereKey($edit->id)->where('status', 'publishing')->where('phase', 'saving')
                    ->update(['status' => 'ready', 'phase' => 'ready', 'width' => $size[0], 'height' => $size[1],
                        'error' => 'The clean export is smaller than the preview. Review the new dimensions before updating your gallery.']), 'lightbox.export.changed-size');
                return;
            }
            $metadata['lightbox_raw'] = app(\App\Services\Shoots\MediaEnhancementAccess::class)->kind($file) === 'photo';
            $metadata['ai_editing_metadata'] = ['workflow' => $edit->tool, 'lineage' => $edit->lineage,
                'lightbox_edit_id' => $edit->id, 'disclosure' => in_array('virtual-staging', $edit->lineage ?? [], true) ? 'Virtually staged' : 'AI edited'];
        }
        if ($edit->source_kind === 'delivered' && $actor->role !== 'client' && $file->workflow_stage === 'verified'
            && app(\App\Services\Shoots\DeliveryPlanService::class)->releasedFile($file)) {
            $metadata['delivery_review'] = ['actor_id' => $actor->id, 'file_id' => $file->id, 'content_version' => $expected, 'shoot_service_id' => $file->shoot_service_id];
        }
        try {
            abort_unless($path && is_file($path), 409, 'The saved photo could not be read.');
            $version = app(MediaVersionPublisher::class)->stage($file, $path, $file->filename, $expected, $actor,
                "lightbox:{$edit->id}:{$metadata['lightbox_operation']}:{$expected}", $metadata);
            $field = $undo ? 'undo_version_id' : 'version_id';
            LockedWrite::run(fn () => LightboxAiEdit::whereKey($edit->id)->update([$field => $version->id]), 'lightbox.version.link');
            $this->sync($version->fresh());
        } finally {
            if ($temporary && $path && is_file($path)) unlink($path);
        }
    }

    /** Revalidate under the version publication lock immediately before replacing any public bytes. */
    public function authorized(ShootFileVersion $version, ShootFile $source): bool
    {
        $edit = LightboxAiEdit::find($version->metadata['lightbox_edit_id'] ?? null);
        $actor = User::find($version->created_by);
        if (! $edit || ! $actor || ! $actor->isAccountEligibleForAuthentication() || MarketingStudioAccess::rep($actor)
            || (int) $edit->actor_id !== (int) $actor->id || (int) $edit->shoot_file_id !== (int) $source->id
            || $edit->status !== 'publishing' || (int) $source->content_version !== (int) $version->expected_version) return false;
        try {
            if ($edit->source_kind === 'review' && ((int) $version->target_file_id !== (int) $source->id
                || isset($version->metadata['delivery_review']) || isset($version->metadata['ordered_service_id']))) return false;
            if ($edit->source_kind === 'ordered' && ($version->target_file_id
                || 'ordered-'.($version->metadata['ordered_service_id'] ?? '') !== $edit->quota_bucket)) return false;
            if ($version->metadata['lightbox_operation'] === 'undo') {
                $prior = ShootFileVersion::find($edit->version_id);
                app(EditAccess::class)->authorizeJob($actor, $source->shoot()->firstOrFail(), $source, $edit);
                return $edit->phase === 'undoing' && $prior && $prior->status === 'published'
                    && (int) $prior->published_file_id === (int) $source->id && (int) $prior->version === (int) $source->content_version;
            }
            app(EditAccess::class)->assertCurrent($edit);
            return $edit->phase === 'saving' && ! $edit->expires_at?->isPast();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return false;
        }
    }

    public function sync(ShootFileVersion $version): void
    {
        $id = $version->metadata['lightbox_edit_id'] ?? null;
        if (! $id) return;
        $undo = ($version->metadata['lightbox_operation'] ?? '') === 'undo';
        $updates = [$undo ? 'undo_version_id' : 'version_id' => $version->id];
        if ($version->status === 'published') {
            $updates += ['status' => 'published', 'phase' => $undo ? 'undone' : 'published',
                $undo ? 'undone_at' : 'published_at' => now(), 'error' => null];
        } elseif (in_array($version->status, ['failed', 'conflict'], true)) {
            $updates += ['status' => $undo ? 'published' : 'ready', 'phase' => $undo ? 'published' : 'ready',
                'error' => $version->error ?: 'The gallery could not be updated.'];
        }
        $transitioned = LockedWrite::run(fn () => LightboxAiEdit::whereKey($id)->where('status', 'publishing')->where('phase', $undo ? 'undoing' : 'saving')->update($updates), 'lightbox.version.sync');
        if ($transitioned && $version->status === 'published' && empty($version->metadata['ordered_service_id'])) {
            event(new ShootGalleryChanged((int) $version->shoot_id));
        }
    }
}
