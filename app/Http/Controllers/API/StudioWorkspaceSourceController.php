<?php

namespace App\Http\Controllers\API;

use App\Models\Shoot;
use App\Models\ShootFile;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\Shoots\ShootAuthorizationSupport;
use App\Services\SocialStudio\SocialMedia;
use App\Services\Studio\WorkspaceMediaService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudioWorkspaceSourceController extends StudioSourceController
{
    protected const STUDIO_ROLES = ['admin', 'superadmin', 'editing_manager', 'editor', 'client', 'salesRep'];

    protected const BROWSE_RECENT_SHOOTS = true;

    protected function scopeShootQuery(Builder $query, Authenticatable $user): Builder
    {
        if (MarketingStudioAccess::rep($user)) {
            return $query->whereIn('shoots.id', app(SocialMedia::class)->eligible($user)->select('shoots.id'));
        }

        return app(ShootAuthorizationSupport::class)->scopeAccessibleShootMedia($query, $user);
    }

    public function searchShoots(Request $request): JsonResponse
    {
        $response = parent::searchShoots($request);
        $data = $response->getData(true);
        $thumbnails = app(\App\Services\Studio\WorkspaceShootThumbnails::class)
            ->forShoots(array_column($data['data'], 'id'), $request->user());
        if (MarketingStudioAccess::rep($request->user())) {
            $data['data'] = array_values(array_filter($data['data'], fn ($shoot) => isset($thumbnails[$shoot['id']])));
            $data['meta'][isset($data['meta']['returned_count']) ? 'returned_count' : 'total'] = count($data['data']);
        }
        foreach ($data['data'] as &$shoot) {
            $shoot['thumbnailUrl'] = $thumbnails[$shoot['id']] ?? null;
        }
        unset($shoot);
        $response->setData($data);

        return $response;
    }

    public function upload(Request $request): JsonResponse
    {
        $response = parent::upload($request);
        $data = $response->getData(true);
        $data['data']['accepted'] = array_map([WorkspaceMediaService::class, 'withUploadPreview'], $data['data']['accepted'] ?? []);
        $response->setData($data);

        return $response;
    }

    public function uploadPreview(Request $request, WorkspaceMediaService $media): \Illuminate\Http\Response
    {
        $this->authorizeStudioAction($request->user(), 'view');
        $data = $request->validate(['mediaRef' => ['required', 'string', 'max:1024']]);
        try {
            $bytes = $media->uploadedPreview($data['mediaRef'], $request->user(), $this->scopeTeamId($request->user()));
        } catch (\RuntimeException $exception) {
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $exception;
            }
            report($exception);
            throw new \App\Exceptions\PublicApiException('This RAW image has no supported browser preview.', 'raw_preview_unavailable', 422, previous: $exception);
        }

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function resolve(Request $request): JsonResponse
    {
        $this->authorizeStudioAction($request->user(), 'view');
        $data = $request->validate(['destination' => ['required', 'string', 'max:40'], 'recordType' => ['required', 'in:shoot'], 'recordId' => ['required', 'string', 'regex:/^[1-9][0-9]*$/']]);
        $authorizedShoot = $this->scopeShootQuery(Shoot::query(), $request->user())->whereKey($data['recordId'])->first();
        abort_if($authorizedShoot === null, 404, 'Shoot not found.');
        if (MarketingStudioAccess::rep($request->user())) {
            abort_unless(app(SocialMedia::class)->repPhotos($request->user(), [$authorizedShoot->id]), 404);
        }
        $shoot = $this->presentShoot($authorizedShoot);

        return response()->json(['success' => true, 'data' => ['destination' => $data['destination'], 'record' => ['recordType' => 'shoot', 'id' => (string) $shoot['id'], 'name' => $shoot['label'], 'address' => $shoot['address'], 'updatedAt' => $shoot['updatedAt']]]]);
    }

    public function filePreview(Request $request, ShootFile $file, WorkspaceMediaService $media): \Illuminate\Http\Response
    {
        $this->authorizeStudioAction($request->user(), 'view');
        $input = $request->validate(['size' => ['sometimes', 'in:thumbnail']]);
        $bytes = $media->filePreview($file->id, $request->user(), $this->scopeTeamId($request->user()), ($input['size'] ?? '') === 'thumbnail');

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function hdr(Request $request, \App\Services\Studio\WorkspaceHdrService $hdr): JsonResponse
    {
        $this->authorizeStudioAction($request->user(), 'view');
        $input = $request->validate(['fileIds' => ['required', 'array', 'min:2', 'max:7'], 'fileIds.*' => ['required', 'integer', 'min:1', 'distinct']]);
        $media = $hdr->describe($input['fileIds'], $request->user(), $this->scopeTeamId($request->user()));
        $status = $request->isMethod('post') ? $hdr->start($media, $request->user(), $this->scopeTeamId($request->user())) : $hdr->status($media);

        return response()->json(['success' => true, 'data' => $status], $status['status'] === 'processing' ? 202 : 200);
    }

    public function hdrPreview(Request $request, \App\Services\Studio\WorkspaceHdrService $hdr): \Illuminate\Http\Response
    {
        $this->authorizeStudioAction($request->user(), 'view');
        $input = $request->validate(['fileIds' => ['required', 'array', 'min:2', 'max:7'], 'fileIds.*' => ['required', 'integer', 'min:1', 'distinct']]);
        $media = $hdr->describe($input['fileIds'], $request->user(), $this->scopeTeamId($request->user()));
        abort_unless($hdr->status($media)['status'] === 'ready', 404, 'The merged HDR image is not ready.');

        return response(\Illuminate\Support\Facades\Storage::disk('studio_hdr')->get($hdr->path($media)), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function shootMedia(Request $request, string $shoot): JsonResponse
    {
        $response = parent::shootMedia($request, $shoot);
        $data = $response->getData(true);
        $authorization = app(ShootAuthorizationSupport::class);
        $allowed = null;
        if (MarketingStudioAccess::rep($request->user())) {
            $allowed = app(SocialMedia::class)->repPhotos($request->user(), [$shoot])[(int) $shoot] ?? [];
            abort_unless($allowed, 404);
            $data['meta']['shoot']['thumbnailUrl'] = url('/api/studio/workspaces/sources/files/'.array_key_first($allowed).'/preview').'?size=thumbnail';
        }
        $files = ShootFile::with(['shoot', 'serviceItem.service', 'serviceItem.shoot', 'serviceItem.photographer', 'serviceItem.unit'])->whereIn('id', array_column($data['data'], 'id'))->get()->keyBy('id');
        $data['data'] = array_values(array_filter($data['data'], function ($item) use ($files, $request, $authorization, $allowed): bool {
            $file = $files->get($item['id']);
            if ($allowed !== null) {
                return $file && isset($allowed[$file->id]);
            }

            return $file && $authorization->canInteractWithShootMediaFile($file->shoot, $file, $request->user())
                && ! app(\App\Services\Shoots\ShootClientReleaseAccessService::class)->isFileReleaseLocked($file->shoot, $file, $request->user());
        }));
        $data['data'] = array_map(function ($item) use ($files): array {
            $file = $files->get($item['id']);
            $item['previewUrl'] = url("/api/studio/workspaces/sources/files/{$file->id}/preview");
            $item['thumbnailUrl'] = $item['previewUrl'].'?size=thumbnail';
            $mode = $file->serviceItem ? app(\App\Services\Shoots\BracketModeResolver::class)->effectiveBracketMode($file->serviceItem) : ($file->shoot->bracket_mode ?: null);

            return array_merge($item, ['shootServiceId' => $file->shoot_service_id, 'bracketGroup' => $file->bracket_group, 'sequence' => $file->sequence,
                'shootUnitId' => $file->serviceItem?->shoot_unit_id, 'unitLabel' => $file->serviceItem?->unit?->label,
                'bracketMode' => $mode, 'stackingEnabled' => $file->serviceItem ? $mode !== null : true, 'isExtra' => $file->isExtra(),
                'captureType' => $file->media_type, 'capturedAt' => data_get($file->metadata, 'captured_at'), 'createdAt' => $file->created_at?->toIso8601String()]);
        }, $data['data']);
        $data['meta']['total'] = count($data['data']);

        return response()->json($data);
    }
}
