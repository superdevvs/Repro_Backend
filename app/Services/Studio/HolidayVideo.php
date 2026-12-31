<?php

namespace App\Services\Studio;

use App\Jobs\RenderHolidayVideo;
use App\Models\LightboxAiEdit;
use App\Models\ListingStudioOrderItem;
use App\Models\StudioHolidayVideo;
use App\Services\FalService;
use App\Services\LightboxAi\EditAccess;
use App\Services\LightboxAi\EditFiles;
use App\Services\ListingStudio\ListingStudioAiRevisionService;
use App\Services\ListingStudio\ListingStudioPaidMedia;
use App\Services\ListingStudio\ListingStudioPaidStorage;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Throwable;
use UnexpectedValueException;

/** Independent five-second companion to one finished, opted-in Christmas photo. */
final class HolidayVideo
{
    private const MODEL = FalService::KLING_25_TURBO_IMAGE_TO_VIDEO;
    private const MAX_BYTES = 40 * 1024 * 1024;

    public function __construct(private FalService $fal) {}

    public static function enqueue(ListingStudioOrderItem|LightboxAiEdit $source): void
    {
        try {
            if (! self::eligible($source)) {
                return;
            }
            $create = fn () => StudioHolidayVideo::firstOrCreate(self::key($source), [
                'source_fingerprint' => self::fingerprint($source), 'status' => 'queued',
            ]);
            $queue = config('queue.connections.'.config('services.fal.workspace_queue_connection', 'studio'));
            if (($queue['driver'] ?? null) === 'database'
                && ($queue['connection'] ?? DB::getDefaultConnection()) === DB::getDefaultConnection()) {
                // The usual Studio queue shares the app database. Commit its job and row atomically.
                LockedWrite::run(fn () => DB::transaction(function () use ($create) {
                    $video = $create();
                    if ($video->wasRecentlyCreated) {
                        Bus::dispatch((new RenderHolidayVideo($video->id))->beforeCommit());
                    }
                }), 'holiday-video.enqueue');
                return;
            }
            // A separate queue must see a committed row. Keep dispatch out of SQLite retries.
            $video = LockedWrite::run($create, 'holiday-video.create');
            if ($video->wasRecentlyCreated) {
                DB::afterCommit(fn () => self::dispatchCommitted($video->id));
            }
        } catch (Throwable) {
            // Queue or schema rollout failures must not turn an already delivered photo into a failure.
            rescue(fn () => logger()->error('Christmas video could not be queued.', self::key($source)), report: false);
        }
    }

    private static function dispatchCommitted(int $id): void
    {
        try {
            Bus::dispatch(new RenderHolidayVideo($id));
        } catch (Throwable) {
            rescue(fn () => StudioHolidayVideo::stop($id, 'queue_unavailable'), report: false);
        }
    }

    public static function status(ListingStudioOrderItem|LightboxAiEdit $source): ?string
    {
        if (! self::eligible($source)) {
            return null;
        }
        try {
            $status = StudioHolidayVideo::where(self::key($source))
                ->where('source_fingerprint', self::fingerprint($source))->value('status');
            if ($status === null) {
                // Image completion and video enqueue are separate commits. Keep polling across that gap.
                $completed = $source instanceof LightboxAiEdit ? $source->updated_at : $source->completed_at;
                return $completed?->gt(now()->subSeconds(90)) ? 'queued' : 'failed';
            }
            return in_array($status, ['queued', 'processing', 'completed', 'failed'], true) ? $status : 'failed';
        } catch (Throwable) {
            return 'failed';
        }
    }

    /** The route also checks the caller's access to this exact order or edit. */
    public static function download(ListingStudioOrderItem|LightboxAiEdit $source): Response
    {
        abort_unless(self::eligible($source), 404);
        try {
            $video = StudioHolidayVideo::where(self::key($source))->where('status', 'completed')->firstOrFail();
            $fresh = self::current($video);
            self::still($fresh, $video);
            $path = self::path($fresh);
            abort_unless(is_file($path) && ! is_link($path) && filesize($path) <= self::MAX_BYTES
                && hash_equals((string) $video->output_sha256, hash_file('sha256', $path)), 404);
        } catch (Throwable) {
            abort(404);
        }

        $response = response()->download($path, 'christmas-weather.mp4', [
            'Content-Type' => 'video/mp4', 'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private static function key(ListingStudioOrderItem|LightboxAiEdit $source): array
    {
        return ['source_type' => $source instanceof LightboxAiEdit ? 'edit' : 'item', 'source_id' => (string) $source->id];
    }

    private static function eligible(ListingStudioOrderItem|LightboxAiEdit $source): bool
    {
        if ($source instanceof LightboxAiEdit) {
            return $source->includesHolidayVideo() && in_array($source->status, ['ready', 'publishing', 'published'], true)
                && in_array($source->source_kind, ['raw', 'delivered', 'review'], true) && $source->quota_state === 'consumed'
                && ! $source->expired() && ! $source->undone_at && ! $source->private_bytes_deleted_at && $source->result_path;
        }
        return $source->service === 'holiday' && $source->kind === 'ai_edit' && $source->status === 'completed'
            && HolidayWeather::includesVideo($source->options ?? []) && $source->workspace_id && $source->output_descriptor;
    }

    private static function fingerprint(ListingStudioOrderItem|LightboxAiEdit $source): string
    {
        $identity = $source instanceof LightboxAiEdit
            ? [$source->actor_id, $source->shoot_id, $source->shoot_file_id, $source->source_signature, $source->result_path]
            : [(int) $source->client_id, $source->order_id, $source->workspace_id];
        return hash('sha256', json_encode([$identity, $source->options], JSON_THROW_ON_ERROR));
    }

    private static function current(StudioHolidayVideo $video): ListingStudioOrderItem|LightboxAiEdit
    {
        $source = $video->source_type === 'edit'
            ? LightboxAiEdit::find($video->source_id)
            : ListingStudioOrderItem::find($video->source_id);
        abort_unless($source && self::eligible($source)
            && hash_equals($video->source_fingerprint, self::fingerprint($source)), 404);
        if ($source instanceof LightboxAiEdit) {
            app(EditAccess::class)->assertCurrent($source);
        } else {
            $order = $source->order;
            abort_unless($order?->funding_status === 'settled' && $order->refunded_amount_cents === 0
                && ($order->funding_method === 'credits' || ($order->funding_method === 'card' && $order->paid_amount_cents === $order->total_cents))
                && (int) $order->client_id === (int) $source->client_id && $source->client?->role === 'client'
                && $source->client->isAccountEligibleForAuthentication(), 404);
        }
        return $source;
    }

    private static function still(ListingStudioOrderItem|LightboxAiEdit $source, StudioHolidayVideo $video): string
    {
        if ($source instanceof LightboxAiEdit) {
            $path = $source->result_path;
            $disk = EditFiles::disk();
            abort_unless(in_array($path, [EditFiles::path($source->id, 'clean.jpg'), EditFiles::path($source->id, 'clean.png')], true)
                && ! is_link($disk->path($path)) && $disk->exists($path) && $disk->size($path) <= 67108864, 404);
            $bytes = $disk->get($path);
        } else {
            // A later optional revision must not silently replace the original movie frame.
            $descriptor = app(ListingStudioAiRevisionService::class)->version($source, 'initial');
            abort_unless(($descriptor['itemId'] ?? null) === $source->id && (int) ($descriptor['clientId'] ?? 0) === (int) $source->client_id
                && ($descriptor['disk'] ?? null) === ListingStudioPaidStorage::DISK && isset($descriptor['sha256'])
                && str_starts_with($descriptor['path'] ?? '', 'studio/workspaces/'.$source->workspace_id.'/'), 404);
            $bytes = app(ListingStudioPaidMedia::class)->read($descriptor);
        }
        abort_if($video->input_sha256 && ! hash_equals($video->input_sha256, hash('sha256', $bytes)), 404);
        return $bytes;
    }

    private static function path(ListingStudioOrderItem|LightboxAiEdit $source): string
    {
        if ($source instanceof LightboxAiEdit) {
            // The existing expiry task removes all lightbox-edit-{id}-* artifacts.
            return EditFiles::disk()->path(EditFiles::path($source->id, 'holiday.mp4'));
        }
        app(ListingStudioPaidStorage::class)->prepareItemDirectory($source->id);
        return Storage::disk(ListingStudioPaidStorage::DISK)->path('items/'.$source->id.'/holiday.mp4');
    }

    /** Returns false while waiting for the same provider request. No polling sleeps on the worker. */
    public function advance(StudioHolidayVideo $video): bool
    {
        $key = trim((string) config('services.fal.key'));
        $account = hash('sha256', $key);
        $enabled = $video->source_type === 'edit'
            ? config('lightbox-ai.enabled') && config('lightbox-ai.tools.holiday.enabled')
            : config('listing-studio.paid_enabled') && config('listing-studio.paid_services.holiday');
        if ($key === '' || $key === 'PASTE_YOUR_FAL_KEY_HERE' || config('services.fal.test_mode')
            || (! $video->submission_started_at && ! $enabled)
            || ($video->provider_account && ! hash_equals($video->provider_account, $account))) {
            StudioHolidayVideo::stop($video->id, 'provider_unavailable');
            return true;
        }
        $source = self::current($video);
        if (! $video->provider_request_id) {
            if ($video->submission_started_at) {
                // A previous worker died after claiming submission. Its POST may have succeeded.
                StudioHolidayVideo::stop($video->id, 'submission_unconfirmed');
                return true;
            }
            return $this->submit($video, $source, $account);
        }
        $status = $this->fal->modelStatus(self::MODEL, $video->provider_request_id);
        if (in_array($status, ['FAILED', 'CANCELLED', 'CANCELED', 'ERROR'], true)) {
            StudioHolidayVideo::stop($video->id, 'provider_failed');
            return true;
        }
        if ($status !== 'COMPLETED') {
            return false;
        }
        $url = $this->fal->modelVideoResult(self::MODEL, $video->provider_request_id);
        $this->save($video, $url, self::path($source));
        return true;
    }

    private function submit(StudioHolidayVideo $video, ListingStudioOrderItem|LightboxAiEdit $source, string $account): bool
    {
        $bytes = self::still($source, $video);
        $mime = EditFiles::dimensions($bytes)['mime'];
        $payload = ['duration' => '5', 'image_url' => 'data:'.$mime.';base64,'.base64_encode($bytes),
            'prompt' => HolidayWeather::motionPrompt($source->options),
            'negative_prompt' => HolidayWeather::motionNegativePrompt($source->options)];

        // Only this conditional write authorizes the paid POST. Retrying a DB write or
        // redelivering the queue job must never repeat an uncertain submission.
        $claim = ['status' => 'processing', 'submission_started_at' => now(),
            'input_sha256' => hash('sha256', $bytes), 'provider_account' => $account];
        $claimed = LockedWrite::run(fn () => StudioHolidayVideo::whereKey($video->id)->where('status', 'queued')
            ->whereNull('submission_started_at')->update($claim), 'holiday-video.claim');
        if (! $claimed) {
            return true;
        }
        try {
            $id = $this->fal->submitModel(self::MODEL, $payload);
        } catch (Throwable) {
            StudioHolidayVideo::stop($video->id, 'submission_unconfirmed');
            return true;
        }
        LockedWrite::run(fn () => StudioHolidayVideo::whereKey($video->id)
            ->update(['provider_request_id' => $id]), 'holiday-video.receipt');
        return false;
    }

    private function save(StudioHolidayVideo $video, string $url, string $path): void
    {
        // Same restricted result origin as the Lightbox and Topaz Fal downloads.
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])
            || ! filter_var($url, FILTER_VALIDATE_URL) || ($host !== 'fal.media' && ! str_ends_with($host, '.fal.media'))) {
            throw new UnexpectedValueException();
        }
        $temp = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        try {
            $response = Http::connectTimeout(10)->timeout(90)->withOptions([
                'allow_redirects' => false, 'decode_content' => false, 'sink' => $temp,
                'progress' => static function ($total, $downloaded): void {
                    if (max($total, $downloaded) > self::MAX_BYTES) {
                        throw new UnexpectedValueException();
                    }
                },
            ])->get($url);
            if (! $response->ok()) {
                throw new RuntimeException('Video download unavailable.');
            }
            self::validateMp4($temp);
            self::still(self::current($video), $video);
            $hash = hash_file('sha256', $temp);
            if (! $hash || ! chmod($temp, 0660) || ! rename($temp, $path)) {
                throw new RuntimeException('Video storage unavailable.');
            }
            LockedWrite::run(fn () => StudioHolidayVideo::whereKey($video->id)->where('status', 'processing')
                ->update(['status' => 'completed', 'output_sha256' => $hash]), 'holiday-video.complete');
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    private static function validateMp4(string $path): void
    {
        if (filesize($path) > self::MAX_BYTES || file_get_contents($path, false, null, 4, 4) !== 'ftyp') {
            throw new UnexpectedValueException();
        }
        $probe = new Process([config('studio.ffprobe_path', 'ffprobe'), '-v', 'error', '-protocol_whitelist', 'file,pipe',
            '-f', 'mov', '-select_streams', 'v:0', '-show_entries', 'format=duration:stream=codec_name,width,height,nb_frames,duration',
            '-of', 'json', $path]);
        $probe->setTimeout(20)->run();
        $info = json_decode($probe->getOutput(), true, 16);
        $stream = $info['streams'][0] ?? [];
        if (! $probe->isSuccessful() || ($stream['codec_name'] ?? null) !== 'h264'
            || abs((float) ($info['format']['duration'] ?? 0) - 5) > 0.5 || abs((float) ($stream['duration'] ?? 0) - 5) > 0.5
            || min($stream['width'] ?? 0, $stream['height'] ?? 0) < 1 || max($stream['width'], $stream['height']) > 4096
            || (int) ($stream['nb_frames'] ?? 0) < 2 || (int) $stream['nb_frames'] > 330) {
            throw new UnexpectedValueException();
        }
    }
}
