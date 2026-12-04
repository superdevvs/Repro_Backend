<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\{Shoot, ShootDeliveryAttachment};
use App\Services\Shoots\{ShootClientReleaseAccessService, ShootDeliveryAttachments};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ShootDeliveryAttachmentController extends Controller
{
    public function __construct(
        private ShootDeliveryAttachments $attachments,
        private ShootClientReleaseAccessService $releaseAccess,
    ) {}

    public function index(Request $request, Shoot $shoot)
    {
        $actor = $request->user();
        $canManage = $this->attachments->canManage($shoot, $actor);
        abort_unless($canManage || $this->attachments->isOwner($shoot, $actor), 403);
        $canDownload = $canManage || ! $this->releaseAccess->isClientReleaseLocked($shoot, $actor);
        $attachments = $shoot->deliveryAttachments()
            ->when(! $canManage, fn ($query) => $query->whereNotNull('released_at'))
            ->latest('id')->get();

        return $this->json([
            'attachments' => $attachments->map(fn (ShootDeliveryAttachment $attachment) => $this->present($attachment, $canDownload))->all(),
            'capabilities' => [
                'can_manage' => $canManage,
                'allowed_kinds' => $canManage ? $this->attachments->allowedKinds($shoot) : [],
                'max_upload_bytes' => $this->attachments->maxUploadBytes(),
            ],
        ]);
    }

    public function store(Request $request, Shoot $shoot)
    {
        $actor = $request->user();
        abort_unless($this->attachments->canManage($shoot, $actor), 403);
        $input = $request->validate([
            'file' => ['required', 'file'],
            'kind' => ['required', Rule::in(ShootDeliveryAttachment::KINDS)],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $attachment = $this->attachments->store($shoot, $actor, $input['file'], $input['kind'], $input['idempotency_key']);

        return $this->json(['attachment' => $this->present($attachment, true)], $attachment->wasRecentlyCreated ? 201 : 200);
    }

    public function release(Request $request, Shoot $shoot, int $attachment)
    {
        return $this->changeRelease($request, $shoot, $attachment, true);
    }

    public function revoke(Request $request, Shoot $shoot, int $attachment)
    {
        return $this->changeRelease($request, $shoot, $attachment, false);
    }

    public function destroy(Request $request, Shoot $shoot, int $attachment)
    {
        $actor = $request->user();
        abort_unless($this->attachments->canManage($shoot, $actor), 403);
        $this->attachments->remove($shoot, $actor, $attachment);

        return response()->noContent();
    }

    public function download(Request $request, Shoot $shoot, int $attachment)
    {
        $actor = $request->user();
        $canManage = $this->attachments->canManage($shoot, $actor);
        abort_unless($canManage || $this->attachments->isOwner($shoot, $actor), 403);
        $file = $shoot->deliveryAttachments()
            ->when(! $canManage, fn ($query) => $query->whereNotNull('released_at'))
            ->findOrFail($attachment);

        if (! $canManage && $this->releaseAccess->isClientReleaseLocked($shoot, $actor)) {
            return $this->releaseAccess->downloadLockedResponse()->header('Cache-Control', 'private, no-store');
        }

        $disk = Storage::disk(ShootDeliveryAttachments::DISK);
        abort_unless($disk->exists($file->path), 404);

        return $disk->download($file->path, $file->filename, [
            'Cache-Control' => 'private, no-store',
            'Content-Length' => (string) $file->file_size,
            'Content-Type' => $file->mimeType(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function changeRelease(Request $request, Shoot $shoot, int $id, bool $release)
    {
        $actor = $request->user();
        abort_unless($this->attachments->canManage($shoot, $actor), 403);
        $file = $this->attachments->setReleased($shoot, $actor, $id, $release);

        return $this->json(['attachment' => $this->present($file, true)]);
    }

    private function present(ShootDeliveryAttachment $attachment, bool $canDownload): array
    {
        return [
            'id' => $attachment->id,
            'kind' => $attachment->kind,
            'filename' => $attachment->filename,
            'file_size' => $attachment->file_size,
            'uploaded_at' => $attachment->created_at?->toIso8601String(),
            'released_at' => $attachment->released_at?->toIso8601String(),
            'can_download' => $canDownload,
        ];
    }

    private function json(array $payload, int $status = 200)
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
