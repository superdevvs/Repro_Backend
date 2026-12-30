<?php

namespace App\Http\Controllers\API;

use App\Exceptions\StudioProviderException;
use App\Jobs\ProcessStudioWorkspace;
use App\Models\AiReelJob;
use App\Models\StudioWorkspace;
use App\Services\MarketingStudio\MarketingStudioAccess;
use App\Services\SocialStudio\SocialMedia;
use App\Services\Studio\VirtualStagingOptions;
use App\Services\Studio\VirtualStagingProcessor;
use App\Services\Studio\WorkspaceCatalog;
use App\Services\Studio\WorkspaceMediaService;
use App\Services\Studio\WorkspaceProcessor;
use App\Services\Studio\WorkspaceSceneTreatments;
use App\Services\Studio\WorkspaceVideoAudio;
use App\Services\Studio\WorkspaceVideoOptions;
use App\Services\StudioVideo\ContinuousReel;
use App\Services\StudioVideo\ContinuousReelMedia;
use App\Services\StudioVideo\VideoGenerationAccess;
use App\Services\StudioVideo\VideoNotifications;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudioWorkspaceController extends StudioController
{
    protected const STUDIO_ROLES = ['admin', 'superadmin', 'editing_manager', 'editor', 'client', 'salesRep'];

    private const PRESETS = WorkspaceCatalog::PRESETS;

    public function __construct(private WorkspaceMediaService $mediaService) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeStudioAction($request->user(), 'view');

        $query = StudioWorkspace::whereNull('listing_studio_trial_id')->whereNull('listing_studio_order_item_id');
        if (in_array($request->user()->role, self::STUDIO_PRIVILEGED_ROLES, true)) {
            $query->where(fn ($query) => $query->where('team_id', $this->scopeTeamId($request->user()))->orWhereNotNull('shoot_id'));
        } else {
            $this->scopeStudioQuery($query, $request->user());
            if (MarketingStudioAccess::rep($request->user())) {
                $query->where('preset_id', 'video-editor');
            }
        }

        $filterRules = [
            'search' => 'nullable|string|max:200', 'mode' => ['nullable', Rule::in(['photo', 'video'])],
            'shootId' => ['nullable', 'integer', 'min:1'],
        ];
        if (! $request->attributes->get('contextual_search_source')) {
            $filterRules += ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']];
        }
        $filters = $request->validate($filterRules);
        if ($mode = $filters['mode'] ?? null) {
            $videoPresets = \App\Services\Studio\WorkspaceCatalog::VIDEO_PRESETS;
            $mode === 'video' ? $query->whereIn('preset_id', $videoPresets) : $query->whereNotIn('preset_id', $videoPresets);
        }
        if ($shootId = $filters['shootId'] ?? null) {
            $shoot = \App\Models\Shoot::findOrFail($shootId);
            abort_unless(MarketingStudioAccess::rep($request->user())
                ? app(SocialMedia::class)->repPhotos($request->user(), [$shootId])
                : app(\App\Services\Shoots\ShootAuthorizationSupport::class)->canAccessShootMedia($shoot, $request->user()), 403);
            // Standalone edits retain their source shoot in the media snapshot.
            // json_each is SQLite's bounded array expansion (also used in production).
            $query->where(fn ($scope) => $scope->where('shoot_id', $shootId)->orWhereRaw(
                "EXISTS (SELECT 1 FROM json_each(studio_workspaces.media) AS selected_media WHERE CAST(json_extract(selected_media.value, '$.shootId') AS INTEGER) = ?)", [$shootId]
            )->orWhereRaw(
                "EXISTS (SELECT 1 FROM json_each(studio_workspaces.access_media) AS retained_media WHERE CAST(json_extract(retained_media.value, '$.shootId') AS INTEGER) = ?)", [$shootId]
            ));
        }
        if ($term = trim((string) $request->query('search', ''))) {
            $query->where(function ($scope) use ($term) {
                $scope->where('name', 'like', '%'.$term.'%')->orWhere('id', $term)
                    ->orWhere('preset_id', 'like', '%'.str_replace(' ', '-', $term).'%');
                if (ctype_digit($term)) {
                    $scope->orWhere('shoot_id', (int) $term);
                }
            });
        }

        // Ownership is not a continuing grant to a shoot. Authorize bounded
        // batches before counting pages; never materialize all media or bind an
        // unbounded list of UUIDs merely to display one Library page.
        $contextual = (bool) $request->attributes->get('contextual_search_source');
        $paged = $contextual || $request->hasAny(['page', 'per_page']);
        $perPage = $contextual ? max(1, min(100, $request->integer('per_page', 8))) : ($paged ? $request->integer('per_page', 30) : 100);
        $currentPage = $paged ? max(1, $request->integer('page', 1)) : 1;
        $offset = ($currentPage - 1) * $perPage;
        $total = 0;
        $pageIds = [];
        $access = app(\App\Services\Studio\WorkspaceReadAccess::class);
        (clone $query)->select(['id', 'shoot_id', 'media', 'access_media', 'created_by', 'preset_id'])->latest('updated_at')->orderByDesc('id')->chunk(100,
            function ($records) use ($request, $access, $offset, $perPage, $paged, &$total, &$pageIds): bool {
                foreach ($access->visibleIds($records, $request->user()) as $id) {
                    if ($total >= $offset && count($pageIds) < $perPage) {
                        $pageIds[] = $id;
                    }
                    $total++;
                    if (! $paged && count($pageIds) === $perPage) {
                        return false;
                    }
                }

                return true;
            });
        $summary = $request->query('view') === 'summary';
        $result = $query->whereIn('id', $pageIds)->latest('updated_at')->orderByDesc('id');
        if ($summary) {
            $result->select(['id', 'shoot_id', 'parent_workspace_id', 'name', 'preset_id', 'media', 'outputs',
                'status', 'progress', 'operation', 'created_by', 'config', 'updated_at']);
        }
        $data = $result->get()->map(fn (StudioWorkspace $workspace) => $summary ? $workspace->presentSummary() : $workspace->present());
        $meta = ['current_page' => $currentPage, 'per_page' => $perPage, 'total' => $total];
        if ($contextual) {
            return response()->json(['data' => $data, 'meta' => $meta]);
        }
        if ($paged) {
            return response()->json(['success' => true, 'data' => $data, 'meta' => $meta + ['last_page' => max(1, (int) ceil($total / $perPage)), 'has_more' => $currentPage * $perPage < $total]]);
        }

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeStudioAction($request->user(), 'create');
        $requestId = $request->header('Idempotency-Key', $request->input('requestId'));
        if ($requestId && strlen($requestId) > 64) {
            throw ValidationException::withMessages(['requestId' => 'Use an idempotency key of at most 64 characters.']);
        }
        if ($requestId && ($existing = StudioWorkspace::where('created_by', $request->user()->id)->where('request_id', $requestId)->first())) {
            return $this->respond($this->find($request, $existing->id));
        }
        $data = $this->validated($request);
        $media = $this->mediaService->authorize($data['media'], $request->user(), $this->scopeTeamId($request->user()));
        $shootIds = collect($media)->pluck('shootId')->filter()->unique();
        // Whole-shoot selections retain original exposures for the resumable HDR
        // batch processor. Existing merged-photo projects keep their paid route.
        $shootId = $data['presetId'] === 'full-shoot' && $shootIds->count() === 1
            && collect($media)->every(fn ($item) => ! empty($item['fileId']) || ! empty($item['stackFileIds'])) ? $shootIds->first() : null;
        if ($shootId) {
            // A preset change can arrive with an earlier individual selection.
            // Full Shoot always resolves the authoritative complete source set.
            $sources = app(\App\Services\Shoots\ShootPhotoSet::class)->files(\App\Models\Shoot::findOrFail($shootId))
                ->map(fn ($file) => ['id' => 'file:'.$file->id, 'fileId' => $file->id])->all();
            abort_if($sources === [], 422, 'This shoot has no original photos available for editing.');
            $media = $this->mediaService->authorize($sources, $request->user(), $this->scopeTeamId($request->user()));
            $data['config']['frames'] = [];
        }
        try {
            $workspace = StudioWorkspace::create([
                'team_id' => $this->scopeTeamId($request->user()), 'created_by' => $request->user()->id,
                'request_id' => $requestId, 'name' => $data['name'], 'preset_id' => $data['presetId'],
                'shoot_id' => $shootId,
                'media' => $media, 'config' => $this->config($data['config'] ?? [], $media, $data['presetId']), 'status' => 'draft',
            ]);
        } catch (\Illuminate\Database\QueryException $exception) {
            $existing = $requestId ? StudioWorkspace::where('created_by', $request->user()->id)->where('request_id', $requestId)->first() : null;
            if ($existing) {
                return $this->respond($this->find($request, $existing->id));
            }
            throw $exception;
        }

        return $this->respond($workspace->fresh(), 201);
    }

    public function show(Request $request, string $workspace): JsonResponse
    {
        return $this->respond($this->find($request, $workspace));
    }

    public function download(Request $request, string $workspace, string $output): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $record = $this->find($request, $workspace);
        $item = collect($record->outputs ?? [])->firstWhere('id', $output);
        abort_unless($item && in_array($item['status'] ?? '', ['completed', 'ready'], true), 404, 'This output is not available.');
        $disk = Storage::disk('public');
        $path = $item['path'] ?? null;
        if (! $path) {
            $prefix = rtrim($disk->url(''), '/').'/';
            abort_unless(str_starts_with($item['url'] ?? '', $prefix), 404, 'This output is not stored here.');
            $path = rawurldecode(substr($item['url'], strlen($prefix)));
        }
        abort_if(str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\'), 404);
        abort_unless($disk->exists($path), 404, 'This output file is no longer available.');

        $filename = basename(str_replace('\\', '/', (string) ($item['name'] ?? basename($path))));

        return $disk->download($path, $filename, ['Cache-Control' => 'private, no-store']);
    }

    public function update(Request $request, string $workspace): JsonResponse
    {
        $record = $this->find($request, $workspace);
        $data = $this->validated($request, $record);
        $media = isset($data['media']) ? $this->mediaService->authorize($data['media'], $request->user(), $record->team_id) : $record->media;
        if ($record->shoot_id) {
            abort_if(isset($data['presetId']) && $data['presetId'] !== $record->preset_id, 422, 'Create a new project to change the booked editing service.');
            abort_unless(collect($media)->every(fn ($item) => (int) ($item['shootId'] ?? 0) === $record->shoot_id), 422, 'This project belongs to one shoot. Choose photos from that shoot.');
        }

        return DB::transaction(function () use ($record, $data, $media): JsonResponse {
            $record = StudioWorkspace::lockForUpdate()->findOrFail($record->id);
            abort_if($record->isBusy(), 409, 'Wait for this operation to finish or cancel it before editing the draft.');
            abort_if(isset($data['version']) && $data['version'] !== $record->version, 409, 'The workspace changed. Reload before saving.');
            if ($record->outputs || $record->prepared_frames || $record->history) {
                $record->access_media = app(\App\Services\Studio\WorkspaceReadAccess::class)->retainedSources($record);
            }
            $next = array_replace_recursive($record->config, $data['config'] ?? []);
            foreach (['frames', 'adjustments', 'reviewedOutputIds', 'reviewedFrameIds', 'timeline'] as $field) {
                if (array_key_exists($field, $data['config'] ?? [])) {
                    $next[$field] = $data['config'][$field];
                }
            }
            $config = $this->config($next, $media, $data['presetId'] ?? $record->preset_id, $record);
            // Legacy/dispatch workspaces may omit newly introduced defaults.
            // Compare semantic settings so a no-op PATCH never discards paid checkpoints.
            $previousConfig = $this->normalizedConfig($record->config);
            $preparationChanged = $record->media !== $media || $previousConfig['ratio'] !== $config['ratio']
                || collect($previousConfig['frames'])->mapWithKeys(fn ($f) => [$f['mediaId'] => $f['method']])->sortKeys()->all() !== collect($config['frames'])->mapWithKeys(fn ($f) => [$f['mediaId'] => $f['method']])->sortKeys()->all();
            $reviewFields = ['reviewedOutputIds', 'reviewedFrameIds'];
            $changed = $record->media !== $media || StudioWorkspace::canonicalConfig(\Illuminate\Support\Arr::except($previousConfig, $reviewFields)) !== StudioWorkspace::canonicalConfig(\Illuminate\Support\Arr::except($config, $reviewFields)) || (isset($data['presetId']) && $record->preset_id !== $data['presetId']);
            $record->fill(['name' => $data['name'] ?? $record->name, 'preset_id' => $data['presetId'] ?? $record->preset_id, 'media' => $media, 'config' => $config, 'version' => $record->version + 1]);
            if ($changed && ContinuousReel::pending($record->operation ?? [])) {
                // Captions and titles are local edits. Keep the operation ID and both
                // provider checkpoints so that a late receipt can still be recovered.
                abort_unless(ContinuousReel::matchesReservation($record), 409,
                    'An earlier Reel submission is unconfirmed. Resolve that request before changing the footage.');
            } elseif ($changed) {
                $record->fill(['status' => $preparationChanged || ! $record->prepared_frames ? 'draft' : 'ready', 'prepared_frames' => $preparationChanged ? [] : $record->prepared_frames, 'operation' => null, 'error' => null, 'progress' => null]);
            }
            $record->save();

            return $this->respond($record);
        });
    }

    public function scenePreview(Request $request, string $workspace): JsonResponse
    {
        return $this->start($request, $workspace, 'scene-preview');
    }

    public function keepScenePreview(Request $request, string $workspace): JsonResponse
    {
        $record = $this->find($request, $workspace);
        $data = $request->validate(['mediaId' => ['required', 'string'], 'previewId' => ['required', 'uuid'],
            'version' => ['required', 'integer', 'min:1']]);

        $saved = \App\Support\LockedWrite::run(fn () => DB::transaction(function () use ($record, $data) {
            $current = StudioWorkspace::lockForUpdate()->findOrFail($record->id);
            abort_if($current->isBusy(), 409, 'Wait for the preview to finish.');
            $item = collect($current->media)->firstWhere('id', $data['mediaId']);
            abort_unless($item, 404);
            if ((WorkspaceSceneTreatments::find($current, $item, 'kept')['id'] ?? null) === $data['previewId']) {
                return $current;
            }
            $preview = WorkspaceSceneTreatments::find($current, $item, 'preview');
            abort_unless($current->version === (int) $data['version'] && ($preview['id'] ?? null) === $data['previewId'],
                409, 'The preview changed. Refresh and choose the version to keep.');
            abort_unless(Storage::disk('local')->exists(WorkspaceSceneTreatments::assetPath($current, $preview)), 409);
            $treatments = $current->scene_treatments ?? [];
            $previous = $treatments[$item['id']];
            $treatments[$item['id']]['kept'] = $preview;
            WorkspaceSceneTreatments::retireFiles($current, $previous, $treatments[$item['id']]);
            $current->scene_treatments = $treatments;
            if ($current->isVideo()) {
                $current->status = 'draft';
                $current->prepared_frames = array_values(array_filter($current->prepared_frames ?? [], fn ($frame) => $frame['mediaId'] !== $item['id']));
            } else {
                $outputs = $current->outputs ?? [];
                $outputVersion = 1 + (int) collect($outputs)->where('mediaId', $item['id'])->max('version');
                $outputs[] = $this->mediaService->store($current, WorkspaceSceneTreatments::bytes($current, $preview), 'kept-'.$preview['id']) + [
                    'id' => $preview['id'].'-'.$item['id'], 'mediaId' => $item['id'],
                    'kind' => 'image', 'status' => 'completed', 'version' => $outputVersion,
                    'ratio' => $preview['ratio'] ?? $current->config['ratio'], 'method' => $preview['preset'],
                ];
                $current->outputs = $outputs;
                $current->access_media = app(\App\Services\Studio\WorkspaceReadAccess::class)->retainedSources($current);
                $current->status = 'completed';
            }
            $current->version++;
            $current->save();

            return $current;
        }), 'studio.scene-preview.keep');

        return $this->respond($saved);
    }

    public function scenePreviewAsset(Request $request, string $workspace, string $preview)
    {
        $record = $this->find($request, $workspace);
        foreach ($record->media ?? [] as $item) {
            foreach (['preview', 'kept'] as $state) {
                $result = WorkspaceSceneTreatments::find($record, $item, $state);
                if (($result['id'] ?? null) === $preview) {
                    $path = WorkspaceSceneTreatments::assetPath($record, $result);
                    $disk = Storage::disk('local');
                    abort_unless($disk->exists($path), 404);

                    return $disk->response($path, 'robbie-preview.jpg', ['Cache-Control' => 'private, no-store']);
                }
            }
        }
        abort(404);
    }

    public function prepare(Request $request, string $workspace): JsonResponse
    {
        return $this->start($request, $workspace, 'prepare');
    }

    public function generate(Request $request, string $workspace): JsonResponse
    {
        return $this->start($request, $workspace, 'generate');
    }

    public function revisions(Request $request, string $workspace): JsonResponse
    {
        return $this->start($request, $workspace, 'revision');
    }

    public function upscale(Request $request, string $workspace): JsonResponse
    {
        return $this->start($request, $workspace, 'upscale');
    }

    public function edits(Request $request, string $workspace): JsonResponse
    {
        return $this->start($request, $workspace, 'adjust');
    }

    public function extensions(Request $request, string $workspace): JsonResponse
    {
        return $this->start($request, $workspace, 'extend');
    }

    public function editPreview(Request $request, string $workspace): \Illuminate\Http\Response
    {
        $record = $this->find($request, $workspace);
        $this->mediaService->authorize($record->media, $request->user(), $record->team_id);
        $data = $request->validate(['mediaId' => ['required', 'string'], 'outputId' => ['required_unless:original,true', 'prohibited_if:original,true', 'string'],
            'original' => ['sometimes', 'boolean'], 'sourceVersion' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'version' => ['required_if:original,true', 'integer', 'min:1'], 'edits' => ['required', 'array']]);
        $recipe = \App\Services\Studio\CustomPhotoEdits::validate($data['edits']);
        if (! empty($data['original'])) {
            abort_if($record->isBusy() || $record->version !== $data['version'], 409, 'The workspace changed. Reload the original photo.');
            $captured = app(\App\Services\Studio\WorkspaceOriginalPhoto::class)->capture($record, $data['mediaId']);
            $sourceVersion = app(\App\Services\Studio\WorkspaceOriginalPhoto::class)->sourceVersion($captured['receipt']);
            abort_if(isset($data['sourceVersion']) && ! hash_equals($sourceVersion, $data['sourceVersion']), 409, 'The original photo changed. Reopen photo tools.');
            $bytes = $captured['bytes'];
            $fresh = $this->find($request, $record->id);
            abort_if($fresh->isBusy() || $fresh->version !== $data['version'], 409, 'The workspace changed. Reload the original photo.');
            app(\App\Services\Studio\WorkspaceOriginalPhoto::class)->assertIdentity($fresh, $data['mediaId'], $captured['receipt']);
        } else {
            $output = collect($record->outputs ?? [])->firstWhere('id', $data['outputId']);
            $path = $output['path'] ?? '';
            abort_unless($output && collect($record->media)->contains('id', $data['mediaId']) && ($output['mediaId'] ?? '') === $data['mediaId'] && ($output['kind'] ?? '') === 'image' && ($output['status'] ?? '') === 'completed'
                && str_starts_with($path, 'studio/workspaces/'.$record->id.'/') && ! str_contains($path, '..') && ! str_contains($path, '\\') && Storage::disk('public')->exists($path), 422, 'Choose an available completed photo.');
            $bytes = Storage::disk('public')->get($path);
        }
        $size = @getimagesizefromstring($bytes);
        abort_unless($size && $size[0] * $size[1] <= 40000000, 422, 'This photo exceeds the 40 megapixel editing limit.');
        $small = (string) \Intervention\Image\ImageManager::gd()->read($bytes)->orient()->scaleDown(width: 1000, height: 1000)->toJpeg(96);

        return response(app(\App\Services\Studio\CustomPhotoEdits::class)->apply($small, $recipe, app(\App\Services\Studio\WorkspacePhotoLogo::class)->bytes($record, $recipe)), 200,
            ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store'] + (isset($sourceVersion) ? ['X-Studio-Source-Version' => $sourceVersion] : []));
    }

    public function photoLogo(Request $request, string $workspace): JsonResponse
    {
        $record = $this->find($request, $workspace);
        abort_if($record->isVideo() || $record->isBusy(), 409, 'Wait for the photo operation to finish.');
        $data = $request->validate(['logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048']]);

        return response()->json(['success' => true, 'data' => app(\App\Services\Studio\WorkspacePhotoLogo::class)->store($record, $data['logo']->get())], 201);
    }

    public function uploadAudio(Request $request, string $workspace, WorkspaceVideoAudio $audio): JsonResponse
    {
        $record = $this->find($request, $workspace);
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'audio' => ['required', 'file', 'mimes:mp3,mpga,m4a,mp4,aac,wav,flac', 'max:20480']]);
        abort_unless($record->isVideo(), 422, 'Audio is available for video projects.');
        abort_if($record->isBusy() || $record->version !== (int) $data['version'], 409, 'The workspace changed. Refresh before adding audio.');
        $asset = $audio->store($record, $data['audio']);
        try {
            // Transcoding is deliberately outside the write transaction. Recheck authorization and
            // use a single conditional write so a concurrent generation cannot accept stale audio.
            $this->find($request, $workspace);
            $updated = StudioWorkspace::whereKey($record->id)->where('version', $data['version'])
                ->whereNotIn('status', ['preparing', 'generating'])->increment('version');
            abort_unless($updated === 1, 409, 'The workspace changed. Refresh before adding audio.');
        } catch (\Throwable $exception) {
            $audio->delete($record, $asset['id']);
            throw $exception;
        }
        $asset['workspaceVersion'] = $record->version + 1;

        return response()->json(['success' => true, 'data' => $asset], 201);
    }

    public function audioLibrary(Request $request, string $workspace, WorkspaceVideoAudio $assets): JsonResponse
    {
        $record = $this->find($request, $workspace);

        return response()->json(['success' => true, 'data' => $assets->all($record), 'workspaceVersion' => $record->version]);
    }

    public function previewAudio(Request $request, string $workspace, string $audio, WorkspaceVideoAudio $assets)
    {
        $record = $this->find($request, $workspace);

        return response()->file($assets->path($record, $audio), ['Content-Type' => 'audio/mp4', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function deleteAudio(Request $request, string $workspace, string $audio, WorkspaceVideoAudio $assets): JsonResponse
    {
        $record = $this->find($request, $workspace);
        $data = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        return DB::transaction(function () use ($record, $data, $audio, $assets): JsonResponse {
            // Acquire the SQLite writer before reading config and removing the immutable asset.
            $changed = StudioWorkspace::whereKey($record->id)->where('version', $data['version'])
                ->whereNotIn('status', ['preparing', 'generating'])->increment('version');
            abort_unless($changed === 1, 409, 'The workspace changed. Refresh before removing audio.');
            $record = $record->fresh();
            abort_if(data_get($record->config, 'audio.musicId') === $audio
                || in_array($audio, data_get($record->config, 'timeline.variants.*.audio.uploadId', []), true), 409, 'Remove this audio from Sound before deleting it.');
            $assets->metadata($record, $audio);
            $assets->delete($record, $audio);

            return $this->respond($record);
        });
    }

    public function cancel(Request $request, string $workspace): JsonResponse
    {
        $record = $this->find($request, $workspace);

        return DB::transaction(function () use ($record): JsonResponse {
            $record = StudioWorkspace::lockForUpdate()->findOrFail($record->id);
            if ($record->isBusy()) {
                if ($id = data_get($record->operation, 'reelJobId')) {
                    AiReelJob::find($id)?->markAsCancelled();
                }
                $record->update(['status' => 'cancelled', 'video_notification' => null, 'error' => null, 'version' => $record->version + 1]);
                if ($record->preset_id === 'video-editor' && isset($record->operation['id'])) {
                    app(\App\Services\StudioVideo\VideoBilling::class)->stop($record->id, $record->operation['id'], 'cancelled');
                }
            }

            return $this->respond($record);
        });
    }

    public function videoNotification(Request $request, string $workspace, VideoNotifications $notifications): JsonResponse
    {
        abort_if($request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id'), 403);
        $record = $this->find($request, $workspace);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'operationId' => ['required', 'uuid'],
            'version' => ['required', 'integer', 'min:1'],
            'template' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'project' => ['nullable', 'uuid'],
            'listing' => ['nullable', 'string', 'max:512', 'not_regex:/[\x00-\x1F\x7F]/'],
            'film' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);

        return $this->respond($notifications->set($record, $request->user(), $data));
    }

    /** What Create video costs this user (clients pay through Listing Studio; staff renders are free). */
    public function videoPrice(Request $request, string $workspace, \App\Services\StudioVideo\VideoBilling $billing): JsonResponse
    {
        $record = $this->find($request, $workspace);
        abort_unless($record->preset_id === 'video-editor', 422, 'Pricing is for video projects.');

        return response()->json(['success' => true, 'data' => $billing->summary($record, $request->user())]);
    }

    /** Stripe checkout for a video waiting for card payment. */
    public function videoCheckout(Request $request, string $workspace, \App\Services\StudioVideo\VideoBilling $billing): JsonResponse
    {
        $record = $this->find($request, $workspace);
        $key = (string) $request->header('Idempotency-Key', '');
        abort_unless(Str::isUuid($key), 422, 'A request identifier is required.');
        $client = $billing->payer($request->user());
        abort_unless($client && $record->preset_id === 'video-editor', 403, 'Only the client paying for this video can check out.');
        try {
            return response()->json(['success' => true, 'data' => $billing->checkout($record, $client, $key)]);
        } catch (\App\Services\ListingStudio\StudioPaymentException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], $exception->httpStatus);
        }
    }

    /** What each photo shows, for Pick for me and effect suggestions. Classified once per photo. */
    public function videoScenes(Request $request, string $workspace, \App\Services\StudioVideo\VideoScenes $scenes): JsonResponse
    {
        $record = $this->find($request, $workspace);
        abort_unless($record->preset_id === 'video-editor', 422, 'Photo scenes are for video projects.');
        abort_unless($scenes->configured(), 503, 'Photo detection is not set up on this server.');
        try {
            return response()->json(['success' => true, 'data' => ['scenes' => $scenes->forWorkspace($record)]]);
        } catch (\App\Exceptions\StudioProviderException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 503);
        }
    }

    public function segments(Request $request, string $workspace, WorkspaceProcessor $processor): JsonResponse
    {
        $record = $this->find($request, $workspace);
        $this->mediaService->authorize($record->media, $request->user(), $record->team_id);
        $data = $request->validate(['mediaId' => ['required', 'string']]);
        abort_unless(collect($record->media)->contains('id', $data['mediaId']), 422, 'Select a workspace image.');
        abort_unless(filled(config('services.openai.api_key')), 503, 'Object detection is not configured. Contact an administrator.');

        try {
            return response()->json(['success' => true, 'data' => $processor->segments($record, $data['mediaId'])]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['success' => false, 'message' => 'Object detection could not finish. Please try again.'], 503);
        }
    }

    public function furnitureAnalysis(Request $request, string $workspace, VirtualStagingProcessor $processor): JsonResponse
    {
        $record = $this->find($request, $workspace);
        abort_if($record->isBusy(), 409, 'Wait for the current staging job to finish.');
        abort_unless($record->preset_id === 'virtual-staging', 422, 'Furniture detection is part of virtual staging.');
        $this->mediaService->authorize($record->media, $request->user(), $record->team_id);
        $data = $request->validate(['mediaId' => ['required', 'string']]);
        $item = collect($record->media)->firstWhere('id', $data['mediaId']);
        abort_unless(is_array($item), 422, 'Select a workspace image.');
        try {
            return response()->json(['success' => true, 'data' => $processor->analyze($record, $item)]);
        } catch (StudioProviderException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['success' => false, 'message' => 'Furniture in this photo could not be detected. Please retry.'], 503);
        }
    }

    private function start(Request $request, string $workspace, string $type): JsonResponse
    {
        $record = $this->find($request, $workspace);
        if ($record->isVideo()) {
            VideoGenerationAccess::authorize($request->user());
        }
        $this->mediaService->authorize($record->media, $request->user(), $record->team_id);
        // Check the history budget before any provider work can be accepted.
        app(\App\Services\Studio\WorkspaceReadAccess::class)->retainedSources($record);
        if ($type === 'generate') {
            $check = clone $record;
            $check->operation = ['type' => 'generate'];
            app(\App\Services\Shoots\ShootPhotoSet::class)->assertFullWorkspace($check);
        }
        $payload = $request->validate([
            'edits' => [$type === 'adjust' ? 'required' : 'prohibited', 'array'],
            'targets' => [$type === 'adjust' ? 'required' : 'prohibited', 'array', 'min:1', 'max:300'],
            'targets.*' => ['array:mediaId,outputId,original,sourceVersion'], 'targets.*.mediaId' => ['required', 'string', 'distinct'], 'targets.*.outputId' => ['sometimes', 'string', 'max:200'],
            'targets.*.sourceVersion' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'targets.*.original' => ['sometimes', 'boolean'],
            'original' => [in_array($type, ['revision', 'extend'], true) ? 'sometimes' : 'prohibited', 'boolean'],
            'sourceVersion' => [in_array($type, ['revision', 'extend'], true) ? 'sometimes' : 'prohibited', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'version' => [in_array($type, ['extend', 'scene-preview'], true) ? 'required' : 'sometimes', 'integer', 'min:1'],
            'ratio' => [in_array($type, ['extend', 'scene-preview'], true) ? 'nullable' : 'exclude', Rule::in(['9:16', '16:9', '1:1', '4:5'])],
            'treatment' => [$type === 'scene-preview' ? 'required' : 'exclude', Rule::in(['extend', ...array_keys(WorkspaceSceneTreatments::PRESETS)])],
            'strength' => [$type === 'scene-preview' ? 'sometimes' : 'exclude', Rule::in(WorkspaceSceneTreatments::STRENGTHS)],
            'requestId' => ['sometimes', 'string', 'max:64'], 'mediaId' => [in_array($type, ['revision', 'upscale', 'extend', 'scene-preview'], true) ? 'required' : 'sometimes', 'string'],
            'outputId' => [$type === 'upscale' || (($type === 'extend' || ($type === 'revision' && $request->boolean('customEdit'))) && ! $request->boolean('original')) ? 'required' : 'sometimes', 'prohibited_if:original,true', 'string', 'max:200'],
            'referenceMediaIds' => [$type === 'extend' ? 'prohibited' : 'sometimes', 'array', 'max:4'], 'referenceMediaIds.*' => ['string', 'distinct', 'max:100'],
            'customEdit' => [$type === 'revision' ? 'sometimes' : 'prohibited', 'boolean'],
            'prompt' => [$type === 'extend' ? 'prohibited' : ($type === 'revision' ? 'required' : 'sometimes'), 'string', 'max:4000'],
            'region' => [$type === 'extend' ? 'prohibited' : 'nullable', 'array:x,y,width,height'],
            'region.x' => ['required_with:region', 'numeric', 'between:0,1'], 'region.y' => ['required_with:region', 'numeric', 'between:0,1'],
            'region.width' => ['required_with:region', 'numeric', 'gt:0', 'max:1'], 'region.height' => ['required_with:region', 'numeric', 'gt:0', 'max:1'],
            'drawing' => [$type === 'extend' ? 'prohibited' : 'nullable', 'array', 'max:20'], 'drawing.*' => ['array', 'max:200'], 'drawing.*.*' => ['array:x,y'],
            'drawing.*.*.x' => ['required', 'numeric', 'between:0,1'], 'drawing.*.*.y' => ['required', 'numeric', 'between:0,1'],
        ]);
        if ($type === 'scene-preview') {
            abort_if($request->hasAny(['prompt', 'region', 'drawing', 'outputId', 'referenceMediaIds']), 422, 'Choose a preset and strength for the preview.');
            abort_unless($record->isRobbieWorkspace(), 403);
            $settings = app(\App\Services\Studio\StudioProviderSettings::class);
            $extending = $payload['treatment'] === 'extend';
            abort_if($extending && empty($payload['ratio']), 422, 'Choose a preview ratio.');
            $route = $extending ? 'outpaint' : 'revision';
            $readiness = $settings->readiness($extending ? 'outpaint' : 'custom-revision', $settings->route($route));
            abort_unless($readiness['ready'], 422, $readiness['reason'] ?? 'This treatment is currently unavailable.');
            $payload['version'] = (int) $payload['version'];
        }
        if ($type === 'extend') {
            abort_if(empty($payload['ratio']), 422, 'Choose an extension ratio.');
            abort_if($record->isVideo(), 422, 'Extend image requires a photo workspace.');
            abort_if(empty($payload['original']) && isset($payload['sourceVersion']), 422, 'Choose an original or a completed version, not both.');
            $payload['version'] = (int) $payload['version'];
        }
        $originalTargets = array_values(array_filter($type === 'adjust' ? ($payload['targets'] ?? []) : [$payload], fn ($target) => ! empty($target['original'])));
        if ($originalTargets) {
            abort_unless(isset($payload['version']) && (in_array($type, ['adjust', 'extend'], true) || ($type === 'revision' && ! empty($payload['customEdit']))), 422, 'Original photo edits require a workspace version and an explicit custom edit.');
            abort_if($record->isVideo(), 422, 'Original photo tools require a photo workspace.');
            foreach ($originalTargets as $target) {
                abort_unless(isset($target['sourceVersion']), 422, 'Preview this original photo before editing it.');
            }
        } else {
            // Version was historically ignored by these operation endpoints. Do
            // not change their fallback idempotency hash for output-only clients.
            if (! in_array($type, ['extend', 'scene-preview'], true)) {
                unset($payload['version']);
            }
            unset($payload['original'], $payload['sourceVersion']);
        }
        if ($type === 'adjust') {
            abort_if($record->isVideo(), 422, 'Custom edits are for photos.');
            $payload['edits'] = \App\Services\Studio\CustomPhotoEdits::validate($payload['edits']);
            app(\App\Services\Studio\WorkspacePhotoLogo::class)->bytes($record, $payload['edits']);
            abort_if(count($payload['targets']) > 1 && (! empty($payload['edits']['crop']) || ! empty($payload['edits']['blur']) || ! empty($payload['edits']['marks'])), 422, 'Area selections apply to one photo at a time.');
            foreach ($payload['targets'] as $target) {
                if (! empty($target['original'])) {
                    abort_if(array_key_exists('outputId', $target), 422, 'Choose an original or an output version, not both.');
                    app(\App\Services\Studio\WorkspaceOriginalPhoto::class)->selected($record, $target['mediaId']);

                    continue;
                }
                abort_unless(isset($target['outputId']), 422, 'Choose an explicit original or completed output version.');
                $output = collect($record->outputs ?? [])->firstWhere('id', $target['outputId']);
                abort_unless(collect($record->media)->contains('id', $target['mediaId']) && $output && ($output['mediaId'] ?? null) === $target['mediaId'] && ($output['kind'] ?? null) === 'image' && ($output['status'] ?? null) === 'completed', 422, 'Choose a completed version from this workspace.');
            }
        }
        if (isset($payload['region']) && ($payload['region']['x'] + $payload['region']['width'] > 1.00001 || $payload['region']['y'] + $payload['region']['height'] > 1.00001)) {
            throw ValidationException::withMessages(['region' => 'The selected region must fit inside the image.']);
        }
        if (in_array($type, ['revision', 'upscale', 'extend'], true) && ! collect($record->media)->contains('id', $payload['mediaId'])) {
            throw ValidationException::withMessages(['mediaId' => 'Select an image from this workspace.']);
        }
        foreach ($payload['referenceMediaIds'] ?? [] as $id) {
            abort_unless(collect($record->media)->contains('id', $id), 422, 'Choose reference photos from this workspace.');
        }
        if ($type === 'upscale' || (($type === 'extend' || ! empty($payload['customEdit'])) && empty($payload['original']))) {
            $output = collect($record->outputs ?? [])->firstWhere('id', $payload['outputId']);
            abort_unless($output && ($output['mediaId'] ?? null) === $payload['mediaId'] && ($output['kind'] ?? null) === 'image' && ($output['status'] ?? null) === 'completed', 422, 'Choose a completed image version.');
        }
        $key = $request->header('Idempotency-Key', $payload['requestId'] ?? null);
        if ($key && strlen($key) > 64) {
            throw ValidationException::withMessages(['requestId' => 'Use an idempotency key of at most 64 characters.']);
        }
        if (! $key && $record->shoot_dispatch_key && $record->status === 'failed' && $type === 'generate' && $payload === [] && ($record->operation['type'] ?? '') === 'generate') {
            $key = $record->operation['key'];
        }
        $key ??= hash('sha256', json_encode([$type, \Illuminate\Support\Arr::except($record->config, ['reviewedOutputIds', 'reviewedFrameIds']), $record->media, $payload]));
        $originalSources = [];
        // A replay is reconciled inside the lock before checking its older version.
        // A new request hashes decoded source bytes outside the write transaction.
        if ($originalTargets && ($record->operation['key'] ?? null) !== $key) {
            abort_if($record->version !== $payload['version'], 409, 'The workspace changed. Reload the original photo.');
            foreach ($originalTargets as $target) {
                $originalSources[$target['mediaId']] = app(\App\Services\Studio\WorkspaceOriginalPhoto::class)->capture($record, $target['mediaId'])['receipt'];
                abort_unless(hash_equals($target['sourceVersion'], app(\App\Services\Studio\WorkspaceOriginalPhoto::class)->sourceVersion($originalSources[$target['mediaId']])), 409, 'The original photo changed. Reopen photo tools.');
            }
        }
        if ($record->preset_id === 'video-editor' && $type === 'generate' && ($record->operation['key'] ?? null) !== $key) {
            // Network checks run before the write transaction: effects must suit their photos and
            // custom AI Motion text must pass moderation before anything is charged.
            foreach ($record->config['timeline']['variants'] ?? [] as $variant) {
                foreach ($variant['clips'] ?? [] as $clip) {
                    $host = $clip['effect']['presenter'] ?? null;
                    if ($host && ($host['mode'] ?? null) === 'portrait') {
                        abort_unless($record->created_by === (int) $request->user()->id, 403);
                        \App\Services\StudioVideo\VideoPresenter::validate($host, 'presenter', $record->created_by);
                    }
                }
            }
            app(\App\Services\StudioVideo\VideoScenes::class)->assertEffectsFit($record);
            app(\App\Services\StudioVideo\MotionPromptModeration::class)->assertAllowed($record);
        }
        if ($type === 'generate' && isset($record->config['timeline']['continuousReel'])
            && ! $record->isBusy() && (($record->operation['key'] ?? null) !== $key || $record->status !== 'completed')) {
            // Never run media tools while holding the SQLite write transaction.
            ContinuousReelMedia::checkCachedMaster($record);
        }
        $dispatch = false;
        $reviewedVersion = $record->version;
        $reserve = function () use ($request, $record, $type, $payload, $key, $originalTargets, $originalSources, $reviewedVersion, &$dispatch): StudioWorkspace {
            $dispatch = false;
            $record = StudioWorkspace::lockForUpdate()->findOrFail($record->id);
            // A draft may have switched from a photo preset while the request was being checked.
            if ($record->isVideo()) {
                VideoGenerationAccess::authorize($request->user());
            }
            $old = $record->operation ?? [];
            $same = ($old['key'] ?? null) === $key && ($old['type'] ?? null) === $type;
            if (($old['key'] ?? null) === $key && ($type === 'extend' || ($old['type'] ?? '') === 'extend' || $originalTargets || ! empty($old['originalSources']))) {
                abort_unless($same && StudioWorkspace::canonicalConfig(\Illuminate\Support\Arr::except($old['payload'] ?? [], ['requestId'])) === StudioWorkspace::canonicalConfig(\Illuminate\Support\Arr::except($payload, ['requestId'])), 409, 'This request key already belongs to a different edit.');
            }
            if ($same && (in_array($type, ['extend', 'scene-preview'], true) || $originalTargets) && $record->status === 'cancelled') {
                return $record;
            }
            if ($same && in_array($record->status, ['preparing', 'generating', 'ready', 'completed'], true)) {
                if ($type === 'scene-preview') {
                    abort_unless(StudioWorkspace::canonicalConfig($old['payload']) === StudioWorkspace::canonicalConfig($payload),
                        409, 'This request belongs to a different preview.');
                }
                return $record;
            }
            if ($type === 'extend') {
                abort_unless(($same && $record->status === 'failed') || $record->version === $payload['version'], 409, 'The workspace changed. Reopen Extend image.');
                abort_if($record->isVideo(), 422, 'Extend image requires a photo workspace.');
                app(\App\Services\Studio\WorkspaceReadAccess::class)->authorize($record, $request->user());
                abort_unless(collect($record->media)->contains('id', $payload['mediaId']), 409, 'The selected photo changed. Reopen Extend image.');
                if (! $originalTargets) {
                    $output = collect($record->outputs ?? [])->firstWhere('id', $payload['outputId']);
                    abort_unless($output && ($output['mediaId'] ?? '') === $payload['mediaId'] && ($output['kind'] ?? '') === 'image' && ($output['status'] ?? '') === 'completed', 409, 'The selected image version is no longer available.');
                }
                $settings = app(\App\Services\Studio\StudioProviderSettings::class);
                $route = $same ? ($old['routing']['outpaint'] ?? $settings->route('outpaint')) : $settings->route('outpaint');
                $availability = $settings->readiness('outpaint', $route);
                abort_unless($availability['ready'], 422, $availability['reason'] ?? 'Image extension is not configured.');
            }
            if ($originalTargets) {
                abort_unless(($same && $record->status === 'failed') || $record->version === $payload['version'], 409, 'The workspace changed. Reload the original photo.');
                app(\App\Services\Studio\WorkspaceReadAccess::class)->authorize($record, $request->user());
                // Full source authorization ran before capture. Recheck ACL and pinned
                // identities here without RAW decoding, downloads or HDR cache migration.
                $originalSources = $same ? ($old['originalSources'] ?? []) : $originalSources;
                foreach ($originalTargets as $target) {
                    app(\App\Services\Studio\WorkspaceOriginalPhoto::class)->assertIdentity($record, $target['mediaId'], $originalSources[$target['mediaId']] ?? []);
                }
            }
            abort_if($record->isBusy(), 409, 'This workspace already has an operation in progress.');
            if ($type === 'scene-preview') {
                abort_unless(($same && $record->status === 'failed') || $record->version === $payload['version'],
                    409, 'The workspace changed. Reload before generating a preview.');
                abort_unless(collect($record->media)->contains('id', $payload['mediaId']), 404);
                if ($same) {
                    abort_unless(StudioWorkspace::canonicalConfig($old['payload']) === StudioWorkspace::canonicalConfig($payload),
                        409, 'This request belongs to a different preview.');
                }
            }
            abort_if(count($record->media) === 0, 422, 'Add source photos before continuing.');
            // Source replacement may have happened after the initial read.
            app(\App\Services\Studio\WorkspaceReadAccess::class)->retainedSources($record);
            if ($record->preset_id === 'virtual-staging' && in_array($type, ['generate', 'revision'], true) && empty($payload['customEdit'])) {
                $settings = app(\App\Services\Studio\StudioProviderSettings::class);
                $availability = $settings->readiness('virtual-staging', $settings->route('virtual-staging'));
                abort_unless($availability['ready'], 422, $availability['reason'] ?? 'An administrator needs to finish configuring this service.');
                VirtualStagingOptions::assert($record->config['adjustments'] ?? []);
            }
            if ($record->preset_id === 'video-editor') {
                // Paid clips and rendering stay off until video pricing exists; drafts always save.
                if (! config('studio_videos.generation_enabled') || $type !== 'generate') {
                    throw ValidationException::withMessages(['workspace' => 'Creating the video from the editor is not switched on yet. Your draft is saved.']);
                }
                if (isset($record->config['timeline']['continuousReel'])) {
                    abort_unless(\App\Services\StudioVideo\ContinuousReel::available(), 503, 'Continuous Reel generation is unavailable. Your draft is saved.');
                    // Only the version actually reviewed and moderated may start a new purchase.
                    abort_unless(($same && $record->status === 'failed') || ($record->version === $request->integer('version')
                        && $record->version === $reviewedVersion), 409, 'The Reel changed. Review the updated plan before ordering.');
                    \App\Services\StudioVideo\ContinuousReel::assertSources($record->config['timeline'], $record->media, $request->user());
                    if (ContinuousReel::pending($old)) {
                        ContinuousReel::assertCanResume($record, $same);
                    }
                } else {
                    abort_unless(\App\Services\StudioVideo\VideoRenderer::configured(), 503, 'Video rendering is not set up on this server yet. Your draft is saved.');
                }
                $variants = $record->config['timeline']['variants'] ?? [];
                if (! collect($variants)->contains(fn ($variant) => ! empty($variant['clips']))) {
                    throw ValidationException::withMessages(['workspace' => 'Add photos to the timeline before creating the video.']);
                }
            }
            if ($record->isVideo() && $record->preset_id !== 'video-editor' && in_array($type, ['prepare', 'generate'], true)) {
                // Extending frames can incur provider charges before the reel is generated.
                $frameIds = $record->reelFrameIds();
                if (count($frameIds) > WorkspaceVideoOptions::MAX_FRAMES) {
                    throw ValidationException::withMessages(['config.frames' => WorkspaceVideoOptions::FRAME_LIMIT_MESSAGE]);
                }
                if ($type === 'generate') {
                    app(WorkspaceVideoAudio::class)->path($record, data_get($record->config, 'audio.musicId'));
                    WorkspaceVideoAudio::bundledPath(data_get($record->config, 'audio.bundledTrack'));
                    abort_if($record->preset_id === 'walkthrough' && ! filled(config('services.fal.walkthrough_model')), 503, 'The start/end-frame walkthrough model is not configured.');
                    $prepared = collect($record->prepared_frames ?? [])->where('status', 'completed')->keyBy('mediaId');
                    abort_unless(collect($frameIds)->every(fn ($id) => $prepared->has($id)), 422, 'Prepare every selected frame before generating a reel.');
                }
            }
            if (! empty($payload['customEdit'])) {
                abort_if($record->isVideo(), 422, 'Custom photo edits are for photos.');
                $settings = app(\App\Services\Studio\StudioProviderSettings::class);
                $availability = $settings->readiness('custom-revision', $settings->route('revision'));
                abort_unless($availability['ready'], 422, $availability['reason'] ?? 'AI refinement is not configured.');
            }
            $resuming = $same && ($record->status === 'failed'
                || ($record->status === 'cancelled' && ContinuousReel::pending($old)));
            $operation = $resuming ? $old : ['id' => (string) Str::uuid(), 'key' => $key, 'type' => $type, 'payload' => $payload, 'completed' => [], 'requests' => []];
            if ($record->preset_id === 'video-editor') {
                // Retries keep paid checkpoints and operation ID, but must not inherit a previous alert.
                $operation['attempt'] = $resuming ? ($old['attempt'] ?? 1) + 1 : 1;
                $operation['attemptVersion'] = $record->version + 1;
                $record->video_notification = null;
            }
            if (isset($record->config['timeline']['continuousReel'])) {
                $operation['continuous'] = \App\Services\StudioVideo\ContinuousReel::reservation($record);
            }
            if (! $resuming && $record->isRobbieWorkspace()) {
                $operation['startedAt'] = now()->toIso8601String();
                $operation['requestedBy'] = (int) $request->user()->id;
            }
            if (! $resuming && $type === 'generate' && ($recipe = \App\Services\Studio\StaffPhotoPresetRecipe::definition($record->preset_id))) {
                $operation['recipeVersion'] = $recipe['version'];
                $operation['presetPrompt'] = $recipe['prompt'];
            }
            if ($originalTargets) {
                $operation['originalSources'] = $originalSources;
            }
            if (! isset($operation['routing']) && empty($operation['requests'])) {
                $settings = app(\App\Services\Studio\StudioProviderSettings::class);
                $stored = $settings->stored();
                foreach (array_unique([$record->preset_id, 'revision', 'upscale', 'outpaint']) as $service) {
                    $operation['routing'][$service] = $resuming && ! isset($operation['recipeVersion'])
                        ? $settings->legacyRoute($service, $stored) : $settings->route($service, $stored);
                }
            }
            if ($record->preset_id === 'video-editor') {
                unset($operation['awaitingPayment']);
                $billing = app(\App\Services\StudioVideo\VideoBilling::class);
                if ($payer = $billing->payer($request->user())) {
                    // Clients pay through Listing Studio; a card order waits here until Stripe confirms it.
                    $order = $billing->open($record, $payer, $request->input('billing'), $operation['id']);
                    if ($order->funding_method === 'card' && $order->funding_status === 'pending') {
                        $operation['awaitingPayment'] = true;
                    }
                }
            }
            $record->update(['operation' => $operation, 'status' => $type === 'prepare' ? 'preparing' : 'generating', 'progress' => 0, 'error' => null, 'version' => $record->version + 1]);
            $dispatch = true;

            return $record;
        };
        $record = \App\Support\LockedWrite::run(fn () => DB::transaction($reserve), 'studio.workspace.start');
        if ($dispatch && ! empty($record->operation['awaitingPayment'])) {
            $dispatch = false;
        }
        if ($dispatch) {
            $videoJob = null;
            try {
                if ($record->preset_id === 'video-editor') {
                    $videoJob = new \App\Jobs\ProcessStudioVideo($record->id, $record->operation['id'], $record->operation['attempt']);
                    \Illuminate\Support\Facades\Bus::dispatch($videoJob);
                } else {
                    ProcessStudioWorkspace::dispatch($record->id, $record->operation['id']);
                }
            } catch (\Throwable $e) {
                if ($videoJob) {
                    $videoJob->failed($e);
                    $record->refresh();
                } else {
                    $record->update(['status' => 'failed', 'error' => 'The operation could not be queued. Please retry.']);
                }
                report($e);

                return $this->respond($record, 503);
            }
        }

        return $this->respond($record->fresh(), 202);
    }

    private function find(Request $request, string $id): StudioWorkspace
    {
        $record = StudioWorkspace::whereNull('listing_studio_trial_id')->whereNull('listing_studio_order_item_id')->findOrFail($id);
        if ($record->shoot_id && in_array($request->user()->role, self::STUDIO_PRIVILEGED_ROLES, true)) {
            app(\App\Services\Shoots\ShootAuthorizationSupport::class)->ensureShootAccess(\App\Models\Shoot::findOrFail($record->shoot_id), $request->user());
        } else {
            $this->authorizeStudioAction($request->user(), 'view', $record);
        }
        app(\App\Services\Studio\WorkspaceReadAccess::class)->authorize($record, $request->user());

        return $record;
    }

    private function respond(StudioWorkspace $workspace, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $workspace->present()], $status);
    }

    private function validated(Request $request, ?StudioWorkspace $workspace = null): array
    {
        if (MarketingStudioAccess::rep($request->user())) {
            abort_unless($request->input('presetId', $workspace?->preset_id) === 'video-editor', 403);
        }
        $presence = $workspace ? 'sometimes' : 'required';
        $maxDuration = WorkspaceVideoOptions::maxDuration($request->input('presetId', $workspace?->preset_id));

        return $request->validate([
            'requestId' => ['sometimes', 'string', 'max:64'], 'version' => ['sometimes', 'integer', 'min:1'],
            'name' => [$presence, 'string', 'max:255'], 'presetId' => [$presence, Rule::in(self::PRESETS)],
            'media' => [$presence, 'array', 'max:'.WorkspaceCatalog::MAX_MEDIA], 'media.*.id' => ['required', 'string', 'distinct', 'max:100'],
            'media.*.fileId' => ['nullable', 'integer'], 'media.*.shootId' => ['nullable', 'integer'], 'media.*.mediaRef' => ['nullable', 'string', 'max:1024'],
            'media.*.stackFileIds' => ['sometimes', 'array', 'min:2', 'max:7'], 'media.*.stackFileIds.*' => ['required', 'integer', 'min:1'],
            'config' => ['sometimes', 'array'], 'config.prompt' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'config.ratio' => ['sometimes', Rule::in(['9:16', '16:9', '1:1', '4:5'])], 'config.duration' => ['sometimes', 'integer', 'between:5,'.$maxDuration],
            'config.transition' => ['sometimes', Rule::in(\App\Services\Studio\ReelCompositionService::TRANSITIONS)], 'config.transitionDuration' => ['sometimes', 'numeric', 'between:0.1,2'],
            'config.text' => ['sometimes', 'array'], 'config.text.title' => ['sometimes', 'nullable', 'string', 'max:200'], 'config.text.subtitle' => ['sometimes', 'nullable', 'string', 'max:400'],
            'config.text.style' => ['sometimes', Rule::in(\App\Services\Studio\ReelCompositionService::TEXT_STYLES)], 'config.text.position' => ['sometimes', Rule::in(['top', 'center', 'bottom'])],
            'config.text.timing' => ['sometimes', Rule::in(['last-scene', 'all'])],
            'config.adjustments' => ['sometimes', 'array'], 'config.frames' => ['sometimes', 'array', 'max:'.WorkspaceCatalog::MAX_MEDIA],
            'config.reviewedOutputIds' => ['sometimes', 'array', 'max:1000'], 'config.reviewedOutputIds.*' => ['string', 'max:200'],
            'config.reviewedFrameIds' => ['sometimes', 'array', 'max:'.WorkspaceCatalog::MAX_MEDIA], 'config.reviewedFrameIds.*' => ['string', 'max:200'],
            'config.frames.*.mediaId' => ['required', 'string', 'distinct'], 'config.frames.*.method' => ['required', Rule::in(['extend', 'crop', 'fit'])],
            'config.frames.*.duration' => ['sometimes', 'numeric', 'between:0.5,30'], 'config.frames.*.prompt' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'config.timeline' => ['sometimes', 'nullable', 'array'],
            ...WorkspaceVideoOptions::rules(),
        ]);
    }

    private function config(array $config, array $media, string $preset, ?StudioWorkspace $workspace = null): array
    {
        $config = $this->normalizedConfig($config);
        abort_if($config['audio']['musicId'] && $config['audio']['bundledTrack'], 422, 'Choose one soundtrack.');
        if ($config['audio']['bundledTrack']) {
            abort_unless(in_array($preset, ['property-reel', 'walkthrough', 'social-teaser'], true), 422);
            WorkspaceVideoAudio::bundledPath($config['audio']['bundledTrack']);
        }
        if ($id = $config['audio']['musicId']) {
            abort_unless($workspace && in_array($preset, ['property-reel', 'walkthrough', 'social-teaser'], true), 422, 'Upload audio to this video workspace before selecting it.');
            app(WorkspaceVideoAudio::class)->path($workspace, $id);
        }
        $config['adjustments'] = \App\Services\Studio\PhotoPresetOptions::normalize($preset, $config['adjustments']);
        $ids = array_column($media, 'id');
        if ($preset === 'video-editor') {
            abort_unless(config('studio_videos.enabled'), 404);
            // The editor's whole draft lives in one validated timeline; other presets never carry one.
            $config['timeline'] = isset($config['timeline']) && is_array($config['timeline'])
                ? app(\App\Services\StudioVideo\TimelineValidator::class)->validate(
                    $config['timeline'],
                    $ids,
                    $workspace ? fn (string $id): bool => app(WorkspaceVideoAudio::class)->has($workspace, $id) : [],
                    presenterOwner: $workspace && (int) $workspace->created_by !== (int) auth()->id() ? null : (int) auth()->id(),
                )
                : null;
            if (isset($config['timeline']['continuousReel'])) {
                \App\Services\StudioVideo\ContinuousReel::assertSources($config['timeline'], $media, auth()->user());
                $config['ratio'] = '9:16';
                $config['duration'] = \App\Services\StudioVideo\ContinuousReel::SECONDS;
            }
        } else {
            unset($config['timeline']);
        }
        foreach ($config['frames'] as $frame) {
            if (! in_array($frame['mediaId'], $ids, true)) {
                throw ValidationException::withMessages(['config.frames' => 'Every frame must reference a selected image.']);
            }
        }

        return $config;
    }

    /** Pure normalization also permits comparing legacy config without revalidating old assets. */
    private function normalizedConfig(array $config): array
    {
        // Runtime state and file references are exclusively server-owned.
        $config = \Illuminate\Support\Arr::only($config, ['prompt', 'ratio', 'duration', 'transition', 'transitionDuration', 'text', 'adjustments', 'frames', 'reviewedOutputIds', 'reviewedFrameIds', 'resolution', 'audio', 'timeline']);
        $config = array_replace_recursive(['prompt' => '', 'ratio' => '9:16', 'duration' => 30, 'transition' => 'none', 'transitionDuration' => 0.4, 'text' => ['title' => '', 'subtitle' => '', 'style' => 'none', 'position' => 'bottom'], 'adjustments' => [], 'frames' => []], $config);

        return StudioWorkspace::normalizeConfigStrings(WorkspaceVideoOptions::normalize($config));
    }
}
