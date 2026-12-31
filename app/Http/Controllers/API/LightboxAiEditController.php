<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\PrepareLightboxSelection;
use App\Models\{LightboxAiEdit, Shoot, ShootFile, User};
use App\Services\LightboxAi\{EditAccess, EditArtifacts, EditFiles, EditPresentation, EditPublisher, EditRequests, EditSources};
use App\Services\LightboxAi\EditAreaMasks;
use App\Services\Studio\HolidayVideo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class LightboxAiEditController extends Controller
{
    private const SOURCE_RULES = [
        'source_kind' => 'sometimes|string|in:review,ordered,delivered,raw',
        'parent_id' => 'nullable|integer|min:1',
        'stack_file_ids' => 'sometimes|array|min:1|max:7',
        'stack_file_ids.*' => 'required|integer|min:1|distinct',
    ];

    public function __construct(private EditAccess $access, private EditRequests $edits) {}

    public function index(Request $request, Shoot $shoot, ShootFile $file)
    {
        $actor = $this->actor($request, true);
        return response()->json(['data' => $this->edits->catalog($actor, $shoot, $file, $request->validate(self::SOURCE_RULES))]);
    }

    public function correct(Request $request, Shoot $shoot, ShootFile $file)
    {
        $actor = $this->actor($request, true);
        $input = $request->validate(self::SOURCE_RULES + [
            'scene' => ['required', Rule::in(['interior', 'exterior', 'unknown'])],
            'source_signature' => 'sometimes|string|size:64',
            'signals' => 'sometimes|array:lawn,sky,daylight,emptyRoom,clutter,portraitSuitable',
            'signals.*' => 'required|boolean',
        ]);
        return response()->json(['data' => $this->edits->correct($actor, $shoot, $file, $input)]);
    }

    public function selectionSource(Request $request, Shoot $shoot, ShootFile $file)
    {
        $actor = $this->actor($request, true);
        $input = $request->validate(['source_signature' => 'required|string|size:64',
            'source_kind' => self::SOURCE_RULES['source_kind'],
            'stack_file_ids' => self::SOURCE_RULES['stack_file_ids'], 'stack_file_ids.*' => self::SOURCE_RULES['stack_file_ids.*']]);
        [, $canonical, $signature] = $this->edits->source($actor, $shoot, $file, $input);
        abort_unless(hash_equals($signature, $input['source_signature']), 409, 'The photo has changed. Reopen it to mark an area.');
        $path = EditSources::selectionPath($shoot->id, $signature);
        $disk = EditFiles::disk();
        if ($disk->exists($path)) {
            return $disk->response($path, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store']);
        }
        $job = new PrepareLightboxSelection($actor->id, $shoot->id, $canonical->id, $signature);
        abort_if(Cache::store('database')->has($job->failureKey()), 422, 'The source preview could not be prepared. Reopen the photo to retry.');
        dispatch($job);
        return response()->json(['data' => ['status' => 'preparing']], 202, ['Cache-Control' => 'private, no-store', 'Retry-After' => '3']);
    }

    public function selectionMask(Request $request, Shoot $shoot, ShootFile $file, EditAreaMasks $masks)
    {
        $actor = $this->actor($request, true);
        abort_unless($actor->isAccountEligibleForAuthentication(), 403);
        $input = $request->validate(self::SOURCE_RULES + ['tool' => ['required', Rule::in(EditAreaMasks::SELECTION_TOOLS)],
            'source_signature' => 'required|string|size:64', 'mask_token' => 'sometimes|string|size:64']);
        [, $canonical, $signature, $parent] = $this->edits->source($actor, $shoot, $file, $input);
        abort_unless(hash_equals($signature, $input['source_signature']), 409, 'The photo has changed. Reopen the selection.');
        $tool = $input['tool'];
        if ($request->isMethod('post')) {
            $catalog = $this->edits->catalog($actor, $shoot, $file, $input);
            $entry = collect($catalog['tools'])->firstWhere('id', $tool);
            abort_unless($entry && in_array($tool, $catalog['scene']['tools'], true), 422, 'This selection is unavailable for this photo.');
            abort_if(! $entry['enabled'] && ! $entry['quota_exhausted'], 503, 'This edit is unavailable.');
            $token = $masks->reserve($actor, $shoot, $canonical, $signature, $parent?->id, $tool);
        } else {
            $sourceKeys = EditAreaMasks::sourceKeys($actor->id, $shoot->id, $canonical->id, $signature, $parent?->id, $tool);
            $rows = \Illuminate\Support\Facades\DB::table('lightbox_area_selections');
            if (isset($input['mask_token'])) {
                $token = (clone $rows)->whereIn('source_key', $sourceKeys)->where('token', $input['mask_token'])->value('token');
                abort_if(! $token && $rows->whereIn('source_key', $sourceKeys)->exists(), 409, 'This selection changed. Select the area again.');
            } else {
                $token = $rows->where('source_key', $sourceKeys[0])->value('token');
            }
            abort_unless($token, 404);
        }
        $selection = \Illuminate\Support\Facades\DB::table('lightbox_area_selections')->where('token', $token)->first(['state', 'items']);
        abort_unless($selection, 404);
        $state = $selection->state;
        if ($tool === 'declutter' && in_array($state, ['failed', 'expired', 'invalid', 'unconfirmed', 'unavailable'], true)) {
            [$code, $message, $status] = match ($state) {
                'unavailable' => ['declutter_detection_unavailable', 'Item detection is temporarily unavailable. Try again or mark items manually.', 503],
                'invalid' => ['declutter_detection_invalid', 'The items could not be outlined reliably. Try again or mark them manually.', 422],
                default => ['declutter_detection_unconfirmed', 'Item detection did not finish. Try again or mark items manually.', 422],
            };
            return response()->json(['code' => $code, 'message' => $message], $status, ['Cache-Control' => 'private, no-store']);
        }
        if ($state === 'no_sky') {
            return response()->json(['message' => 'No sky could be selected confidently. Mark the sky manually.'], 422, ['Cache-Control' => 'private, no-store']);
        }
        abort_if(in_array($state, ['failed', 'unconfirmed', 'expired'], true), 422, 'Automatic selection could not be confirmed. Mark the area manually.');
        $ready = $state === 'ready';
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($ready && $tool === 'declutter') {
            abort_if($selection->items === null, 410, 'These suggestions have expired. Select the items again.');
            return response()->json(['data' => ['status' => 'ready', 'token' => $token,
                'items' => json_decode($selection->items, true, 512, JSON_THROW_ON_ERROR)]], 200, $headers);
        }
        if ($ready && ! $request->isMethod('post')) {
            $path = EditAreaMasks::path($token);
            abort_unless(EditFiles::disk()->exists($path), 410, 'This selection has expired. Mark an area manually.');
            return EditFiles::disk()->response($path, null, $headers + ['Content-Type' => 'image/png']);
        }
        return response()->json(['data' => ['token' => $token, 'status' => $ready ? 'ready' : 'preparing']],
            $ready ? 200 : 202, $headers + ['Retry-After' => '3']);
    }

    public function store(Request $request, Shoot $shoot, ShootFile $file)
    {
        $actor = $this->actor($request, true);
        $input = $request->validate(self::SOURCE_RULES + [
            'tool' => ['required', 'string', Rule::in(array_keys(config('lightbox-ai.tools')))],
            'settings' => 'sometimes|array', 'source_version' => 'required|integer|min:1',
            'source_signature' => 'sometimes|string|size:64',
            'idempotency_key' => 'required|uuid', 'variation' => 'sometimes|boolean',
        ]);
        $edit = $this->edits->start($actor, $shoot, $file, $input);
        return $this->response($edit, 202);
    }

    public function batch(Request $request, Shoot $shoot)
    {
        $actor = $this->actor($request, true);
        $tools = config('lightbox-ai.tools');
        $tool = $request->validate(['tool' => ['required', 'string', Rule::in(array_keys($tools))]])['tool'];
        $maxImages = \App\Services\LightboxAi\EditAllowance::batchLimit($tools[$tool]);
        $items = $request->validate([
            'photos' => "required|array|min:1|max:{$maxImages}",
            'photos.*' => 'required|array:file_id,source_kind,source_version,source_signature,settings,idempotency_key,stack_file_ids',
            'photos.*.source_kind' => self::SOURCE_RULES['source_kind'],
            'photos.*.stack_file_ids' => self::SOURCE_RULES['stack_file_ids'],
            'photos.*.stack_file_ids.*' => 'integer|min:1',
            'photos.*.file_id' => 'required|integer|min:1|distinct',
            'photos.*.source_version' => 'required|integer|min:1',
            'photos.*.source_signature' => 'required|string|size:64|distinct',
            'photos.*.idempotency_key' => 'required|uuid|distinct',
            'photos.*.settings' => 'sometimes|array',
        ])['photos'];
        $jobs = $this->edits->startBatch($actor, $shoot, $tool, $items);
        return response()->json(['data' => $jobs], 202, ['Cache-Control' => 'private, no-store']);
    }

    public function show(Request $request, Shoot $shoot, ShootFile $file, LightboxAiEdit $edit)
    {
        $this->access->authorizeJob($this->actor($request), $shoot, $file, $edit);
        return $this->response($edit);
    }

    public function asset(Request $request, Shoot $shoot, ShootFile $file, LightboxAiEdit $edit, string $asset)
    {
        $actor = $this->actor($request);
        $this->access->authorizeJob($actor, $shoot, $file, $edit);
        abort_if($edit->expired(), 410, 'This draft has expired.');
        abort_if(in_array($asset, ['download', 'video'], true) && $edit->source_kind === 'ordered', 403, 'Save this edit for review first.');
        abort_unless($edit->usable(), 409, 'This preview is not ready.');
        if ($asset === 'video') {
            abort_if($edit->private_bytes_deleted_at, 410, 'This draft has expired.');
            abort_unless($edit->includesHolidayVideo(), 404);

            return HolidayVideo::download($edit);
        }
        $disk = Storage::disk(LightboxAiEdit::DISK);
        $path = match ($asset) {
            'download' => $edit->result_path && $disk->exists($edit->result_path)
                ? $edit->result_path : app(EditArtifacts::class)->clean($edit),
            'original' => $edit->provider_state['source_preview_path'] ?? null,
            default => $edit->preview_path,
        };
        abort_unless($path && $disk->exists($path), 404);
        if ($asset === 'thumbnail') {
            $thumbnail = EditFiles::path($edit->id, 'thumbnail.jpg');
            $headers = ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
            // Jobs rendered before history thumbnails shipped still have a bounded review preview.
            return $disk->exists($thumbnail) ? $disk->response($thumbnail, null, $headers)
                : response(EditFiles::jpeg($disk->get($path), EditFiles::THUMBNAIL_EDGE), 200, $headers);
        }
        $mime = match ($asset) {
            'download' => $edit->result_mime,
            'original' => match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'png' => 'image/png', 'webp' => 'image/webp', default => 'image/jpeg',
            },
            default => $edit->preview_mime,
        };
        $extension = match ($mime) {
            'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg',
        };
        $name = pathinfo($file->filename, PATHINFO_FILENAME).'-'.$edit->tool.'.'.$extension;
        $headers = ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        return $asset === 'download' ? $disk->download($path, $name, $headers) : $disk->response($path, null, $headers);
    }

    public function publish(Request $request, Shoot $shoot, ShootFile $file, LightboxAiEdit $edit, EditPublisher $publisher)
    {
        $actor = $this->actor($request);
        $this->access->authorizeJob($actor, $shoot, $file, $edit);
        abort_if($edit->expired(), 410, 'This draft has expired.');
        $input = $request->validate(['expected_version' => 'required|integer|min:1', 'confirm_size' => 'sometimes|boolean']);
        return $this->response($publisher->publish($edit, $actor, (bool) ($input['confirm_size'] ?? false), (int) $input['expected_version'])->refresh(), 202);
    }

    public function undo(Request $request, Shoot $shoot, ShootFile $file, LightboxAiEdit $edit, EditPublisher $publisher)
    {
        $actor = $this->actor($request);
        $this->access->authorizeJob($actor, $shoot, $file, $edit);
        $input = $request->validate(['expected_version' => 'required|integer|min:1']);
        return $this->response($publisher->undo($edit, $actor, (int) $input['expected_version'])->refresh(), 202);
    }

    private function actor(Request $request, bool $requireEnabled = false): User
    {
        abort_if($requireEnabled && ! config('lightbox-ai.enabled'), 404);
        abort_if($request->attributes->get('is_impersonating') || $request->hasHeader('X-Impersonate-User-Id'), 403, 'Switch back to your account to use AI edits.');
        return $request->user();
    }

    private function response(LightboxAiEdit $edit, int $status = 200)
    {
        return response()->json(['data' => EditPresentation::job($edit, (int) ($edit->file()->value('content_version') ?? 1))], $status);
    }
}
