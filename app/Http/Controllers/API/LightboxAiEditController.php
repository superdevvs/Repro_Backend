<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Jobs\PrepareLightboxSelection;
use App\Models\{LightboxAiEdit, Shoot, ShootFile, User};
use App\Services\LightboxAi\{EditAccess, EditArtifacts, EditFiles, EditPresentation, EditPublisher, EditRequests, EditSources};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class LightboxAiEditController extends Controller
{
    private const SOURCE_RULES = [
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
        abort_unless($edit->usable(), 409, 'This preview is not ready.');
        $disk = Storage::disk(LightboxAiEdit::DISK);
        $path = match ($asset) {
            'download' => $edit->result_path && $disk->exists($edit->result_path)
                ? $edit->result_path : app(EditArtifacts::class)->clean($edit),
            'original' => $edit->provider_state['source_preview_path'] ?? null,
            default => $edit->preview_path,
        };
        abort_unless($path && $disk->exists($path), 404);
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
        abort_if($request->attributes->get('is_impersonating'), 403, 'Switch back to your account to use AI edits.');
        return $request->user();
    }

    private function response(LightboxAiEdit $edit, int $status = 200)
    {
        return response()->json(['data' => EditPresentation::job($edit, (int) ($edit->file()->value('content_version') ?? 1))], $status);
    }
}
