<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\{Shoot, ShootFile, ShootUnit, User};
use App\Services\Shoots\{ShootAuthorizationSupport, ShootMediaReadService, ShootMlsVideoSelection, ShootUnitTourScope};
use App\Support\LockedWrite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, URL};
use Illuminate\Validation\ValidationException;

class ShootMlsVideoController extends Controller
{
    public function __construct(
        private readonly ShootAuthorizationSupport $access,
        private readonly ShootMlsVideoSelection $videos,
        private readonly ShootUnitTourScope $scope,
    ) {}

    public function show(Request $request, Shoot $shoot): JsonResponse
    {
        $unit = $this->authorizedUnit($request, $shoot, $request->user());

        return $this->state($shoot, $unit, $request->user());
    }

    public function update(Request $request, Shoot $shoot): JsonResponse
    {
        $actor = $request->user();
        $this->authorizedUnit($request, $shoot, $actor);
        $data = $request->validate([
            'mode' => 'required|in:automatic,file,skip',
            'file_id' => 'required_if:mode,file|integer|min:1',
            'content_version' => 'required_if:mode,file|integer|min:1',
            'confirmed' => 'exclude_unless:mode,file|required|accepted',
        ]);

        [$fresh, $unit, $actor] = LockedWrite::run(fn () => DB::transaction(function () use ($request, $shoot, $actor, $data) {
            $fresh = Shoot::query()->lockForUpdate()->findOrFail($shoot->id);
            $actor = $actor->fresh();
            $unit = $this->authorizedUnit($request, $fresh, $actor);
            if ($unit) {
                $unit = $fresh->units()->lockForUpdate()->findOrFail($unit->id);
            }
            $target = $unit ?? $fresh;
            $selection = $data['mode'] === 'automatic' ? null : ['mode' => $data['mode']];

            if ($data['mode'] === 'file') {
                $file = $fresh->files()->lockForUpdate()->find($data['file_id']);
                if (! $file || ! $this->canSelectFile($fresh, $unit, $file, $actor)) {
                    throw ValidationException::withMessages(['file_id' => 'Choose an available video from this shoot.']);
                }
                if ($this->videos->fileVersion($file) !== (int) $data['content_version']) {
                    throw ValidationException::withMessages(['content_version' => 'This video has changed. Refresh and review the current version before saving.']);
                }
                $selection += ['file_id' => $file->id, 'content_version' => $this->videos->fileVersion($file)];
            }

            $target->mls_video_selection = $selection;
            if ($target->isDirty('mls_video_selection')) {
                $target->save();
                if ($unit) {
                    $fresh->touch();
                }
            }

            return [$fresh, $unit, $actor];
        }), 'shoot.mls-video');

        return $this->state($fresh, $unit, $actor);
    }

    public function preview(Request $request, Shoot $shoot, ShootFile $file, User $viewer, ShootMediaReadService $media)
    {
        $unit = $this->authorizedUnit($request, $shoot, $viewer);
        abort_unless($this->canSelectFile($shoot, $unit, $file, $viewer)
            && $request->integer('contentVersion') === $this->videos->fileVersion($file), 404);

        return $media->previewFileResponse($file);
    }

    private function authorizedUnit(Request $request, Shoot $shoot, ?User $actor): ?ShootUnit
    {
        abort_if($shoot->isImportDraft(), 404);
        abort_unless($actor && ! $this->access->isClientUser($actor) && $this->access->canViewShootDetails($shoot, $actor), 403);
        $unit = $request->has('unitId') ? $this->scope->requestedUnit($shoot, $request->query('unitId')) : null;
        abort_unless($this->access->canManageShootOperations($actor)
            || $this->access->canEditVideoTourLinks($shoot, $actor, $unit), 403);
        abort_if(! $unit && $shoot->units()->exists(), 422, 'Choose a unit to manage its MLS video.');

        return $unit;
    }

    private function canSelectFile(Shoot $shoot, ?ShootUnit $unit, ShootFile $file, User $actor): bool
    {
        return $this->videos->isScoped($shoot, $unit, $file) && $this->videos->isEligible($file)
            && $this->access->canViewShootMediaFile($shoot, $file, $actor);
    }

    private function state(Shoot $shoot, ?ShootUnit $unit, User $actor): JsonResponse
    {
        $files = $this->videos->candidates($shoot, $unit)
            ->filter(fn (ShootFile $file) => $this->access->canViewShootMediaFile($shoot, $file, $actor));
        $data = $this->videos->status($shoot, $unit, $files);
        $data['selection'] = $this->videos->selection($unit ?? $shoot);
        $data['candidates'] = $files->map(fn (ShootFile $file) => [
            'id' => $file->id,
            'name' => $file->filename,
            'content_version' => $this->videos->fileVersion($file),
            'preview_url' => URL::temporarySignedRoute('api.mls-video.preview', now()->addMinutes(15), [
                'shoot' => $shoot->id, 'file' => $file->id, 'viewer' => $actor->id,
                'contentVersion' => $this->videos->fileVersion($file),
            ] + ($unit ? ['unitId' => $unit->id] : [])),
        ])->values();

        return response()->json(Arr::except($data, 'mode'))->header('Cache-Control', 'private, no-store');
    }
}
