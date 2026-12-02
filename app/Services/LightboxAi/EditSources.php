<?php

namespace App\Services\LightboxAi;

use App\Exceptions\EnhancementInputException;
use App\Models\LightboxAiEdit;
use App\Models\ShootFile;
use App\Services\MediaEnhance\PhotoEnhancement;
use App\Services\Studio\HdrExposureFusion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Intervention\Image\ImageManager;

class EditSources
{
    public function __construct(private PhotoEnhancement $photos, private HdrExposureFusion $fusion) {}

    /** Members have already passed access and content-version checks by EditAccess. */
    public function neutral(LightboxAiEdit $edit, Collection $members): string
    {
        return $this->prepare($edit->shoot_id, $edit->source_signature, $members);
    }

    public static function selectionPath(int $shootId, string $sourceSignature): string
    {
        return 'lightbox-selection-'.hash('sha256', $shootId.'|'.$sourceSignature).'.jpg';
    }

    public function prepare(int $shootId, string $sourceSignature, Collection $members): string
    {
        if ($members->isEmpty()) throw new EnhancementInputException('The source photo is missing.');
        $signature = ['oriented-full-hdr-v1', $shootId, $sourceSignature,
            $members->map(fn (ShootFile $file) => [$file->id, $file->content_version])->values()->all()];
        $path = 'lightbox-source-'.hash('sha256', json_encode($signature, JSON_THROW_ON_ERROR)).'.jpg';
        $disk = EditFiles::disk();
        if ($disk->exists($path)) {
            touch($disk->path($path));
            return $path;
        }

        return Cache::store('database')->lock('render:'.$path, 1850)->block(2, function () use ($members, $path, $disk) {
            if (! $disk->exists($path)) {
                $exposures = $members->values()->lazy()->map(fn (ShootFile $file) => $this->photos->readFullExposure($file));
                if ($members->count() === 1) {
                    $bytes = (string) ImageManager::gd()->read($exposures->first())->orient()->toJpeg(96);
                } else {
                    $bytes = $this->fusion->merge($exposures, maxEdge: null);
                }
                EditFiles::put($path, $bytes);
            }
            return $path;
        });
    }
}
