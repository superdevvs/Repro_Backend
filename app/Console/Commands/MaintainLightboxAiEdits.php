<?php

namespace App\Console\Commands;

use App\Jobs\ProcessLightboxAiEdit;
use App\Models\LightboxAiEdit;
use App\Support\LockedWrite;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class MaintainLightboxAiEdits extends Command
{
    protected $signature = 'lightbox-ai:maintain';
    protected $description = 'Recover interrupted private previews and retire expired AI edit files';

    public function handle(): int
    {
        if (! Schema::hasTable('lightbox_ai_edits')) return self::SUCCESS;
        if (Schema::hasTable('lightbox_ai_scenes')) {
            $stale = DB::table('lightbox_ai_scenes')->where('updated_at', '<', now()->subDays(30));
            $keys = (clone $stale)->orderBy('updated_at')->limit(500)->pluck('cache_key');
            if ($keys->isNotEmpty()) LockedWrite::run(fn () => $stale->whereIn('cache_key', $keys)->delete(), 'lightbox-ai-clean-scenes');
        }
        $active = LightboxAiEdit::whereIn('status', LightboxAiEdit::ACTIVE)->where('quota_state', 'reserved');
        LockedWrite::run(fn () => (clone $active)->where('created_at', '<=', now()->subDay())->update([
            'status' => 'failed', 'phase' => 'failed', 'quota_state' => 'released',
            'error' => 'The edit could not be confirmed within 24 hours. Your use was returned.',
        ]), 'lightbox-ai-expire-reservations');

        // Restarts poll persisted receipts, including an unresolved submission. They never clear those receipts.
        (clone $active)->where('updated_at', '<', now()->subMinutes(30))->chunkById(100, function ($edits) use ($active) {
            foreach ($edits as $edit) {
                LockedWrite::run(fn () => DB::transaction(function () use ($edit, $active) {
                    if ((clone $active)->whereKey($edit->id)->where('updated_at', '<', now()->subMinutes(30))
                        ->update(['updated_at' => now()])) {
                        ProcessLightboxAiEdit::dispatch($edit->id)->beforeCommit();
                    }
                }), 'lightbox-ai-recover-preview');
            }
        });

        LightboxAiEdit::where('status', 'ready')->where('expires_at', '<=', now())
            ->chunkById(100, function ($edits) {
                $needed = LightboxAiEdit::whereIn('parent_id', $edits->modelKeys())
                    ->whereIn('status', LightboxAiEdit::ACTIVE)->pluck('parent_id')->all();
                $expired = array_diff($edits->modelKeys(), $needed);
                LockedWrite::run(fn () => LightboxAiEdit::whereKey($expired)->where('status', 'ready')
                    ->where('expires_at', '<=', now())->update(['status' => 'expired', 'phase' => 'expired']),
                    'lightbox-ai-expire-drafts');
            });
        $disk = Storage::disk(LightboxAiEdit::DISK);
        if (Schema::hasTable('lightbox_area_selections')) {
            $older = DB::table('lightbox_area_selections')->where('updated_at', '<', now()->subDays(30));
            $tokens = (clone $older)->where('state', 'ready')->limit(500)->pluck('token');
            foreach ($tokens as $token) {
                $claimed = LockedWrite::run(fn () => (clone $older)->where('token', $token)->where('state', 'ready')
                    ->update(['state' => 'expired', 'receipt' => null, 'account' => null, 'items' => null]), 'lightbox-area.expire');
                if ($claimed) $disk->delete(\App\Services\LightboxAi\EditAreaMasks::path($token));
            }
            LockedWrite::run(fn () => DB::table('lightbox_area_selections')->where('updated_at', '<', now()->subDay())
                ->whereIn('state', ['queued', 'submitting', 'polling'])->update(['state' => 'failed']), 'lightbox-area.abandoned');
        }
        LightboxAiEdit::whereNull('private_bytes_deleted_at')->where(function ($q) {
            $q->where('status', 'expired')->orWhere(fn ($q) => $q->where('status', 'failed')->where('updated_at', '<', now()->subDay()));
        })->chunkById(100, function ($edits) use ($disk) {
            foreach ($edits as $edit) {
                // A child submitted before expiry still owns a reservation for these input bytes.
                if (LightboxAiEdit::where('parent_id', $edit->id)->whereIn('status', LightboxAiEdit::ACTIVE)->exists()) {
                    continue;
                }
                $paths = glob($disk->path('lightbox-edit-'.$edit->id.'-*'));
                if ($paths === false) {
                    continue;
                }
                $files = array_values(array_filter($paths, 'is_file'));
                if ($files && ! $disk->delete(array_map('basename', $files))) {
                    continue;
                }
                LockedWrite::run(fn () => $edit->update(['private_bytes_deleted_at' => now(),
                    'preview_path' => null, 'result_path' => null]), 'lightbox-ai-clean-draft');
            }
        });
        foreach (glob($disk->path('lightbox-{source-*.jpg,selection-*.jpg,area-*.png}'), GLOB_BRACE) ?: [] as $path) {
            if (preg_match('/^lightbox-(?:(?:source|selection)-[0-9a-f]{64}\.jpg|area-[0-9a-f]{64}\.png)$/D', basename($path))
                && is_file($path) && filemtime($path) < now()->subDays(30)->timestamp) {
                if (preg_match('/^lightbox-area-([a-f0-9]{64})\.png$/D', basename($path), $matches)
                    && DB::table('lightbox_area_selections')->where('token', $matches[1])->where('state', '!=', 'expired')->exists()) continue;
                $disk->delete(basename($path));
            }
        }
        return self::SUCCESS;
    }
}
