<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use App\Models\LightboxAiEdit;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\Cache;

class EditArtifacts
{
    public function __construct(private EditAccess $access, private EditAutoenhance $autoenhance) {}

    /** For explicit gallery save or an authorized child render. Never use a watermarked proof. */
    public function clean(LightboxAiEdit $edit): string
    {
        return Cache::store('database')->lock('lightbox:export:'.$edit->id, 300)->block(4, function () use ($edit) {
            $edit->refresh();
            $this->access->assertCurrent($edit);
            if (! in_array($edit->status, ['ready', 'publishing', 'published'], true) || $edit->private_bytes_deleted_at) {
                throw new EnhancementInputException('This edit is no longer available.');
            }
            $disk = EditFiles::disk();
            if ($edit->result_path && $disk->exists($edit->result_path)) return $edit->result_path;
            if ($edit->tool !== 'sky-replacement') throw new EnhancementInputException('The clean edit is unavailable.');
            $regions = $edit->options['regions'] ?? [];
            $selected = $regions || ! empty($edit->options['auto_mask']);
            $path = EditFiles::path($edit->id, $selected ? 'clean.png' : 'clean.jpg');
            if (! $disk->exists($path)) {
                $mask = EditAreaMasks::forEdit($edit);
                $native = EditFiles::path($edit->id, 'clean-autoenhance.jpg');
                if ($selected && $disk->exists($native)) {
                    $bytes = $disk->get($native);
                } else {
                    $bytes = $this->autoenhance->download($edit->provider_state['autoenhance'] ?? [], false);
                    if ($selected) EditFiles::put($native, $bytes);
                }
                if ($selected) {
                    $source = $edit->provider_state['source_preview_path'] ?? null;
                    if (! $source || ! $disk->exists($source)) throw new EnhancementInputException('The source for this selection is unavailable.');
                    $bytes = app(EditComposite::class)->sky($disk->get($source), $bytes, $regions, $mask, false);
                }
                $this->access->assertCurrent($edit);
                EditFiles::put($path, $bytes);
            }
            [$width, $height] = getimagesize($disk->path($path));
            $saved = LockedWrite::run(fn () => LightboxAiEdit::whereKey($edit->id)->whereIn('status', ['ready', 'publishing', 'published'])
                ->whereNull('private_bytes_deleted_at')->update(['result_path' => $path, 'result_mime' => $selected ? 'image/png' : 'image/jpeg', 'width' => $width, 'height' => $height]), 'lightbox-ai.clean');
            if ($saved !== 1) throw new EnhancementInputException('The private edit expired.');
            return $path;
        });
    }
}
