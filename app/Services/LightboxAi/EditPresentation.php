<?php

namespace App\Services\LightboxAi;

use App\Models\{LightboxAiEdit, ShootFileVersion};
use App\Services\Studio\HolidayVideo;
use Illuminate\Support\Facades\Storage;

class EditPresentation
{
    public static function job(LightboxAiEdit $edit, int $currentVersion): array
    {
        $versionMatches = $edit->status === 'published' && in_array($edit->source_kind, ['delivered', 'review'], true)
            && ! $edit->undone_at && $edit->version_id && ShootFileVersion::whereKey($edit->version_id)
                ->where('published_file_id', $edit->shoot_file_id)->where('version', $currentVersion)->exists();
        $original = $edit->provider_state['source_preview_path'] ?? null;
        $videoStatus = $edit->includesHolidayVideo() && ! $edit->private_bytes_deleted_at && ! $edit->expired()
            && in_array($edit->status, ['ready', 'publishing', 'published'], true) ? HolidayVideo::status($edit) : null;

        return $edit->only(['id', 'shoot_file_id', 'source_version', 'source_signature', 'parent_id', 'tool', 'lineage', 'phase',
            'width', 'height', 'expires_at', 'published_at', 'undone_at', 'error', 'version_id', 'created_at', 'recipe_version'])
            + ['settings' => (object) array_diff_key($edit->options ?? [], ['source_scene' => true]), 'status' => $edit->expired() ? 'expired' : $edit->status,
                'videoStatus' => $videoStatus,
                'source_scene' => $edit->options['source_scene'] ?? null,
                'needs_regions' => $edit->status === 'failed' && ($edit->provider_state['needs_regions'] ?? false) === true,
                'current_version' => $currentVersion, 'can_undo' => $versionMatches,
                'has_preview' => $edit->usable() && filled($edit->preview_path),
                'has_download' => $edit->source_kind !== 'ordered' && $edit->usable() && (filled($edit->result_path) || $edit->tool === 'sky-replacement'),
                'has_original' => $edit->usable() && $original && Storage::disk(LightboxAiEdit::DISK)->exists($original)];
    }
}
