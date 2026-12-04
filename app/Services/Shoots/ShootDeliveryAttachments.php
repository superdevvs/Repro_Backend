<?php

namespace App\Services\Shoots;

use App\Exceptions\Scanning\ClamAvUnavailable;
use App\Models\{Shoot, ShootDeliveryAttachment, ShootService, User};
use App\Services\Scanning\ClamAvClient;
use App\Support\{LockedWrite, UploadLimit};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, File, Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToWriteFile;

class ShootDeliveryAttachments
{
    public const DISK = 'shoot_delivery_attachments';

    public function __construct(
        private DeliveryPlanService $delivery,
        private ShootAuthorizationSupport $authorization,
        private ShootUploadTargetPolicy $uploadTargets,
        private AdditionalMediaArchive $archives,
        private ClamAvClient $scanner,
    ) {}

    public function canManage(Shoot $shoot, ?User $actor): bool
    {
        return ! $shoot->isImportDraft() && $this->delivery->canFinalize($actor)
            && $this->authorization->canViewShootDetails($shoot, $actor);
    }

    public function isOwner(Shoot $shoot, ?User $actor): bool
    {
        return ! $shoot->isImportDraft() && $actor?->role === 'client' && (int) $shoot->client_id === (int) $actor->id;
    }

    public function allowedKinds(Shoot $shoot): array
    {
        // The booking determines eligibility. A commercial service can be sold on a residential property.
        $commercialService = $shoot->serviceItems()->with('service.category')->get()
            ->contains(fn (ShootService $item) => $this->uploadTargets->isWorkItem($item)
                && strtolower(trim((string) $item->service?->category?->name)) === 'commercial services');

        return $commercialService ? ShootDeliveryAttachment::KINDS : [ShootDeliveryAttachment::COMMERCIAL_RELEASE_PDF];
    }

    public function maxUploadBytes(): int
    {
        // The synchronous multipart transport also needs headroom for the request envelope.
        return min(UploadLimit::maxBytes(), AdditionalMediaArchive::MAX_EXPANDED_BYTES - 1024 * 1024);
    }

    public function store(Shoot $shoot, User $actor, UploadedFile $file, string $kind, string $key): ShootDeliveryAttachment
    {
        $this->ensureKindAllowed($shoot, $kind);
        $size = $file->getSize();
        if (! $size || $size > $this->maxUploadBytes()) $this->reject('Choose a nonempty file within the attachment upload limit.');

        $extension = $kind === ShootDeliveryAttachment::CAD_ZIP ? 'zip' : 'pdf';
        if (strtolower($file->getClientOriginalExtension()) !== $extension) $this->reject('Choose a .'.$extension.' file for this attachment type.');

        $filename = $this->safeFilename($file, $extension);
        $digest = hash_file('sha256', $file->getRealPath());
        abort_if($digest === false, 422, 'The upload could not be read. Choose the file again.');

        $identity = ['shoot_id' => $shoot->id, 'idempotency_key' => strtolower($key)];
        $existing = ShootDeliveryAttachment::withTrashed()->where($identity)->first();
        if ($existing) {
            abort_unless($this->canManage($shoot, $actor->fresh()), 403);

            return $this->checkRetry($existing, $kind, $filename, $digest);
        }

        $this->validateAndScan($file, $kind);
        $path = $shoot->id.'/'.Str::uuid().'.'.$extension;
        try {
            if (Storage::disk(self::DISK)->putFileAs(dirname($path), $file, basename($path)) === false) {
                abort(503, 'The attachment could not be saved. Retry the upload.');
            }
            $saved = LockedWrite::run(fn () => DB::transaction(function () use ($shoot, $actor, $kind, $identity, $filename, $path, $size, $digest) {
                $current = Shoot::findOrFail($shoot->id);
                abort_unless($this->canManage($current, $actor->fresh()), 403);
                $this->ensureKindAllowed($current, $kind);

                return ShootDeliveryAttachment::withTrashed()->firstOrCreate($identity, [
                    'uploaded_by' => $actor->id,
                    'kind' => $kind,
                    'filename' => $filename,
                    'path' => $path,
                    'file_size' => $size,
                    'sha256' => $digest,
                ]);
            }), 'shoot.delivery-attachment.store');
        } catch (UnableToWriteFile $error) {
            $this->deleteStoredFile($path);
            report($error);
            abort(503, 'The attachment could not be saved. Retry the upload.');
        } catch (\Throwable $error) {
            $this->deleteStoredFile($path);
            throw $error;
        }

        if ($saved->path !== $path) $this->deleteStoredFile($path);

        return $this->checkRetry($saved, $kind, $filename, $digest);
    }

    public function setReleased(Shoot $shoot, User $actor, int $id, bool $released): ShootDeliveryAttachment
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($shoot, $actor, $id, $released) {
            $booking = Shoot::findOrFail($shoot->id);
            abort_unless($this->canManage($booking, $actor->fresh()), 403);
            $current = $booking->deliveryAttachments()->lockForUpdate()->findOrFail($id);
            if ($released === ($current->released_at !== null)) return $current;
            if ($released) {
                $this->ensureKindAllowed($booking, $current->kind);
                abort_unless(Storage::disk(self::DISK)->exists($current->path), 404, 'The attachment file is missing. Upload it again.');
            }
            $current->released_at = $released ? now() : null;
            $current->released_by = $released ? $actor->id : null;
            $current->save();

            return $current;
        }), 'shoot.delivery-attachment.release');
    }

    public function remove(Shoot $shoot, User $actor, int $id): void
    {
        LockedWrite::run(fn () => DB::transaction(function () use ($shoot, $actor, $id) {
            $booking = Shoot::findOrFail($shoot->id);
            abort_unless($this->canManage($booking, $actor->fresh()), 403);
            $attachment = $booking->deliveryAttachments()->withTrashed()->lockForUpdate()->findOrFail($id);
            abort_if($attachment->released_at !== null, 409, 'Revoke this attachment before removing it.');
            if (! $attachment->trashed()) $attachment->delete();
            DB::afterCommit(fn () => $this->deleteStoredFile($attachment->path));
        }), 'shoot.delivery-attachment.remove');
    }

    public function removeShootFiles(int $shootId): void
    {
        $directory = (string) $shootId;
        if (! is_dir((string) config('filesystems.disks.'.self::DISK.'.root').'/'.$directory)) return;

        try {
            $disk = Storage::disk(self::DISK);
            if ($disk->directoryExists($directory) && ! $disk->deleteDirectory($directory)) {
                report(new \RuntimeException('Could not remove delivery attachment files for shoot '.$shootId));
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function ensureKindAllowed(Shoot $shoot, string $kind): void
    {
        if (! in_array($kind, $this->allowedKinds($shoot), true)) {
            throw ValidationException::withMessages(['kind' => 'This attachment type requires a booked commercial service.']);
        }
    }

    private function checkRetry(ShootDeliveryAttachment $existing, string $kind, string $filename, string $digest): ShootDeliveryAttachment
    {
        abort_if($existing->trashed() || $existing->kind !== $kind || $existing->filename !== $filename
            || ! hash_equals($existing->sha256, $digest), 409, 'This upload key has already been used. Choose the file again.');

        return $existing;
    }

    private function validateAndScan(UploadedFile $file, string $kind): void
    {
        try {
            if ($kind !== ShootDeliveryAttachment::CAD_ZIP) {
                $this->validatePdf($file);
                $this->scan($file);

                return;
            }

            $scratch = storage_path('app/private/delivery-attachment-intake/'.Str::uuid());
            File::makeDirectory($scratch, 0700, true);
            try {
                $entries = $this->archives->extractUsing($file, $scratch, $this->validateCadEntry(...), skipDesktopMetadata: false);
                if (! collect($entries)->contains(fn (array $entry) => in_array(
                    strtolower($entry['file']->getClientOriginalExtension()), ['dwg', 'dxf'], true))) {
                    $this->reject('A CAD package must contain at least one DWG or DXF drawing.');
                }
                $this->scan($file);
                foreach ($entries as $entry) $this->scan($entry['file']);
            } finally {
                File::deleteDirectory($scratch);
            }
        } catch (ClamAvUnavailable $error) {
            abort(503, 'The file scanner is temporarily unavailable. Retry the upload.');
        } catch (ValidationException $error) {
            // The shared archive reader uses the bulk media field; this endpoint accepts one file.
            if (isset($error->errors()['files'])) throw ValidationException::withMessages(['file' => $error->errors()['files']]);

            throw $error;
        }
    }

    private function validateCadEntry(UploadedFile $entry): void
    {
        $extension = strtolower($entry->getClientOriginalExtension());
        if ($extension === 'pdf') {
            $this->validatePdf($entry);

            return;
        }

        $header = file_get_contents($entry->getRealPath(), length: 8192);
        $valid = is_string($header) && match ($extension) {
            'dwg' => preg_match('/\AAC\d{4}/', $header) === 1,
            'dxf' => str_starts_with($header, "AutoCAD Binary DXF\r\n\x1a\0")
                || preg_match('/(?:\A|\r?\n)[ \t]*0[ \t]*\r?\n[ \t]*SECTION[ \t]*(?:\r?\n|$)/i', $header) === 1,
            default => false,
        };
        if (! $valid) $this->reject('CAD ZIPs may only contain valid DWG, DXF, and PDF files. Check '.$entry->getClientOriginalName().'.');
    }

    private function validatePdf(UploadedFile $file): void
    {
        if ($file->getMimeType() !== 'application/pdf') $this->reject('The file is not a valid PDF.');
    }

    private function scan(UploadedFile $file): void
    {
        if (! $this->scanner->scan($file->getRealPath())->isClean()) {
            $this->reject('A file failed the security scan. No attachment was saved.');
        }
    }

    private function safeFilename(UploadedFile $file, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $stem = pathinfo($name, PATHINFO_FILENAME);
        $clean = preg_replace('/[\x00-\x1f\x7f:"<>|?*]/u', '_', $stem);

        return Str::limit(trim($clean ?? '', ". \t") ?: 'attachment', 200, '').'.'.$extension;
    }

    private function deleteStoredFile(string $path): void
    {
        try {
            if (! Storage::disk(self::DISK)->delete($path)) report(new \RuntimeException('Could not remove a delivery attachment file.'));
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
