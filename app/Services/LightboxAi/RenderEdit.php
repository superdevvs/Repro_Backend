<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use App\Models\LightboxAiEdit;
use App\Services\Studio\HolidayVideo;

class RenderEdit
{
    public function __construct(private EditAccess $access, private EditSources $sources, private EditArtifacts $artifacts,
        private EditAutoenhance $autoenhance, private EditGeneration $generation) {}

    /** Process one provider polling step; false releases the studio worker until the next check. */
    public function advance(EditProgress $progress): bool
    {
        $edit = $progress->edit;
        $members = $this->access->assertCurrent($edit);
        $disk = EditFiles::disk();
        $state = $edit->provider_state ?? [];
        $source = $state['source_preview_path'] ?? null;
        if (! $source || ! $disk->exists($source)) {
            $progress->write(['status' => 'processing', 'phase' => $members->count() > 1 && ! $edit->parent_id ? 'merging' : 'preparing']);
            if ($edit->parent_id) {
                $parent = LightboxAiEdit::whereKey($edit->parent_id)->where('actor_id', $edit->actor_id)
                    ->where('shoot_id', $edit->shoot_id)->where('shoot_file_id', $edit->shoot_file_id)
                    ->where('source_kind', $edit->source_kind)->first();
                if (! $parent) throw new EnhancementInputException('The previous edit is unavailable.');
                $source = $this->artifacts->clean($parent);
            } else {
                $source = $this->sources->neutral($edit, $members);
            }
            $this->access->assertCurrent($edit);
            [$width, $height] = getimagesize($disk->path($source));
            $state = array_merge($state, ['source_preview_path' => $source, 'source_width' => $width, 'source_height' => $height]);
            $progress->write(['provider_state' => $state, 'phase' => 'processing']);
        }
        $sky = $edit->tool === 'sky-replacement';
        $declutter = $edit->tool === 'declutter' && $edit->recipe_version === EditRecipes::DECLUTTER;
        $reviewStaging = $edit->tool === 'virtual-staging' && StagingQualityReview::appliesTo($edit->recipe_version);
        $v2 = $edit->recipe_version === 'lightbox-v2' || $reviewStaging;
        $regions = $edit->options['regions'] ?? [];
        $selectedSky = $sky && ($regions || ! empty($edit->options['auto_mask']));
        $lighting = $v2 && $edit->tool === 'golden-hour' && ($edit->options['source_scene'] ?? null) === 'interior';
        $exterior = $v2 && ($edit->tool === 'twilight' || ($edit->tool === 'golden-hour' && ($edit->options['source_scene'] ?? null) === 'exterior'));
        $grass = $v2 && $edit->tool === 'green-grass';
        $mask = $declutter || ($v2 && ($edit->tool === 'declutter' || ($edit->tool === 'virtual-staging' && $regions)));
        $lossless = $lighting || $exterior || $mask || $grass || ($v2 && $edit->tool === 'extend-vertically');
        $clean = EditFiles::path($edit->id, $lossless ? 'clean.png' : 'clean.jpg');
        $preview = EditFiles::path($edit->id, 'preview.jpg');
        $full = $sky ? EditFiles::path($edit->id, 'proof.jpg') : $clean;
        if (! $disk->exists($full)) {
            $this->access->assertCurrent($edit);
            $progress->write(['phase' => 'processing']);
            $selectedMask = EditAreaMasks::forEdit($edit);
            if ($sky) {
                $bytes = $this->autoenhance->prepare($progress, $source, true);
                if ($bytes === null) return false;
                if ($selectedSky) $bytes = app(EditComposite::class)->sky($disk->get($source), $bytes, $regions, $selectedMask, true);
            } else {
                if (! $v2 && in_array($edit->tool, ['green-grass', 'twilight'], true)) {
                    $prepared = EditFiles::path($edit->id, 'prepared.jpg');
                    if (! $disk->exists($prepared)) {
                        $bytes = $this->autoenhance->prepare($progress, $source, false);
                        if ($bytes === null) return false;
                        EditFiles::put($prepared, $bytes);
                    }
                    $source = $prepared;
                }
                $replacement = $reviewStaging && StagingQualityReview::replacement($progress);
                $native = EditFiles::path($edit->id, $replacement ? 'native-replacement' : 'native');
                $lawn = $selectedMask;
                if ($grass && ! $regions && $lawn === null) {
                    $maskPath = EditFiles::path($edit->id, 'lawn-mask.png');
                    if (! $disk->exists($maskPath)) {
                        if (! $progress->get('generation') && ! EditRecipes::referencesReady('green-grass')) {
                            throw new EnhancementInputException('The reference photo for this edit is unavailable.');
                        }
                        $lawn = ! empty($edit->provider_state['shared_lawn_selection'])
                            ? app(EditAreaMasks::class)->automaticLawn($edit)
                            : app(LawnMask::class)->detect($progress, $disk->get($source));
                        if ($lawn === null) return false;
                        EditFiles::put($maskPath, $lawn);
                    } else {
                        $lawn = $disk->get($maskPath);
                    }
                }
                if (! $disk->exists($native)) {
                    $bytes = $this->generation->run($progress, $source);
                    if ($bytes === null) return false;
                    EditFiles::put($native, $bytes);
                } else {
                    $bytes = $disk->get($native);
                }
                if ($lighting || $exterior || $mask || $grass) {
                    $original = $disk->get($source);
                    $composite = app(EditComposite::class);
                    $style = $edit->options['style'] ?? null;
                    $bytes = match (true) {
                        $declutter => $composite->declutter($original, $bytes, $regions),
                        $grass => $composite->grass($original, $bytes, $regions, $lawn, $style),
                        $lighting => $composite->lighting($original, $bytes, $style),
                        $exterior => $composite->exteriorLighting($original, $bytes, $edit->tool === 'twilight', $style),
                        default => $composite->regions($original, $bytes, $regions),
                    };
                }
            }
            $this->access->assertCurrent($edit);
            $output = $lossless ? $bytes : EditFiles::jpeg($bytes);
            if ($reviewStaging && ! app(StagingQualityReview::class)->accept($progress, $disk->get($source), $output)) return false;
            EditFiles::put($full, $output);
        }
        [$reviewWidth, $reviewHeight] = getimagesize($disk->path($full));
        $width = $reviewWidth;
        $height = $reviewHeight;
        if ($sky && ! empty($edit->options['auto_mask'])) {
            // The frozen matte survives expiry of the interactive selection and retries after the proof was written.
            $snapshot = $disk->path(EditFiles::path($edit->id, 'area.png'));
            if (is_file($snapshot) && SkyMask::marked((string) file_get_contents($snapshot, false, null, 0, 128))) {
                [$width, $height] = $edit->parent_id ? SkyMask::orientedDimensions($disk->path($source)) : getimagesize($disk->path($source));
            }
        }
        if (! $disk->exists($preview)) EditFiles::put($preview, EditFiles::jpeg($disk->get($full), 1600));
        $thumbnail = EditFiles::path($edit->id, 'thumbnail.jpg');
        if (! $disk->exists($thumbnail)) EditFiles::put($thumbnail, EditFiles::jpeg($disk->get($preview), EditFiles::THUMBNAIL_EDGE));
        $this->access->assertCurrent($edit);
        $progress->write(['status' => 'ready', 'phase' => 'ready', 'preview_path' => $preview,
            'result_path' => $sky ? null : $clean, 'width' => $width, 'height' => $height,
            'preview_mime' => 'image/jpeg', 'result_mime' => $lossless || $selectedSky ? 'image/png' : 'image/jpeg', 'expires_at' => now()->addDays(30),
            'provider_state' => array_replace($edit->provider_state ?? [], ['review_width' => $reviewWidth, 'review_height' => $reviewHeight]),
            'error' => null, 'quota_state' => 'consumed']);
        // The clip uses the finished private still. Its independent job cannot consume a second preview.
        if ($edit->includesHolidayVideo()) {
            HolidayVideo::enqueue($edit);
        }
        return true;
    }
}
