<?php

namespace App\Jobs;

use App\Exceptions\{EnhancementInputException, GeminiRequestFailure, StudioProviderException};
use App\Models\{Shoot, ShootFile, User};
use App\Services\IguideLab\LabMachineSegmentationTransport;
use App\Services\LightboxAi\{DeclutterItems, EditAreaMasks, EditFiles, EditRequests, EditSources, LawnMask, SkyMask};
use App\Support\LockedWrite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\{Cache, DB, Log};
use Throwable;

class DetectLightboxArea implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 1800;
    public int $tries = 45;
    public int $backoff = 8;

    public function __construct(public int $actor, public int $shoot, public int $file, public string $signature,
        public ?int $parent, public string $tool, public string $token)
    {
        $this->onConnection(config('services.fal.workspace_queue_connection', 'studio'))->onQueue('studio');
    }

    private function update(array $fields, string $expected): int
    {
        return LockedWrite::run(fn () => DB::table('lightbox_area_selections')->where('token', $this->token)
            ->where('state', $expected)->update($fields + ['updated_at' => now()]), 'lightbox-area.worker');
    }

    public function handle(EditRequests $edits, EditSources $sources, LabMachineSegmentationTransport $transport, LawnMask $masks, SkyMask $sky): void
    {
        $token = $this->token;
        $lock = Cache::store('database')->lock('lightbox:area:'.$token, $this->timeout + 30);
        if (! $lock->get()) { $this->release(5); return; }
        try {
            $row = DB::table('lightbox_area_selections')->where('token', $token)->first();
            if (! $row || ! in_array($row->state, ['queued', 'submitting', 'polling'], true)) return;
            if ($row->state === 'submitting') { $this->update(['state' => 'unconfirmed'], 'submitting'); return; }
            $source = function () use ($edits) {
                $actor = User::findOrFail($this->actor);
                abort_unless($actor->isAccountEligibleForAuthentication() && config('lightbox-ai.enabled')
                    && config('lightbox-ai.tools.'.$this->tool.'.enabled'), 403);
                return $edits->source($actor, Shoot::findOrFail($this->shoot), ShootFile::findOrFail($this->file), ['parent_id' => $this->parent]);
            };
            [$members, , $signature, $parent] = $source();
            abort_unless(hash_equals($this->signature, $signature), 409);
            $disk = EditFiles::disk();
            $account = hash('sha256', (string) config('services.fal.key'));
            if ($row->state === 'queued') {
                $path = $parent ? $parent->preview_path : $sources->prepare($this->shoot, $signature, $members);
                abort_unless($path && $disk->exists($path), 422);
                if ($this->tool === 'sky-replacement') {
                    $this->detectSky($sky, $path, $source);
                    return;
                }
                $photo = EditFiles::jpeg($disk->get($path), 1600);
                [$width, $height] = EditFiles::dimensions($photo);
                if ($this->tool === 'declutter') {
                    abort_unless(hash_equals($this->signature, $source()[2]), 409);
                    if (! $this->update(['state' => 'submitting'], 'queued')) return;
                    try {
                        $items = app(DeclutterItems::class)->detect($photo);
                    } catch (StudioProviderException|EnhancementInputException $e) {
                        $state = $e instanceof EnhancementInputException ? 'invalid' : ($e->ambiguous ? 'unconfirmed' : 'unavailable');
                        $this->update(['state' => $state], 'submitting');
                        Log::error('Declutter item detection failed.', ['file_id' => $this->file, 'state' => $state,
                            'provider_status' => $e instanceof GeminiRequestFailure ? $e->httpStatus : null]);
                        return;
                    }
                    abort_unless(hash_equals($this->signature, $source()[2]), 409);
                    $this->update(['state' => 'ready', 'items' => json_encode($items, JSON_THROW_ON_ERROR),
                        'width' => $width, 'height' => $height], 'submitting');
                    return;
                }
                abort_unless(hash_equals($this->signature, $source()[2]) && $transport->ready(), 409);
                if (! $this->update(['state' => 'submitting', 'account' => $account, 'width' => $width, 'height' => $height], 'queued')) return;
                $receipt = $transport->submit(LawnMask::payload($photo, $this->tool), private: true);
                if ($receipt['status'] !== 'received') {
                    $this->update(['state' => $receipt['status'] === 'rejected' ? 'failed' : 'unconfirmed'], 'submitting');
                    return;
                }
                $this->update(['state' => 'polling', 'receipt' => $receipt['providerRequestId']], 'submitting');
                $this->release(3);
                return;
            }
            if (! hash_equals($row->account, $account)) { $this->update(['state' => 'unconfirmed'], 'polling'); return; }
            $result = $transport->poll($row->receipt);
            if ($result === null) { $this->release(5); return; }
            if ($result['status'] !== 'completed') { $this->update(['state' => 'failed'], 'polling'); return; }
            $png = $masks->coverage($result['result'], $row->width, $row->height, $this->tool);
            abort_unless(hash_equals($this->signature, $source()[2]), 409);
            EditFiles::put(EditAreaMasks::path($token), $png);
            $this->update(['state' => 'ready'], 'polling');
        } catch (\App\Exceptions\EnhancementInputException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->failed(null);
        } finally {
            $lock->release();
        }
    }

    private function detectSky(SkyMask $sky, string $path, callable $source): void
    {
        // One model per host cluster keeps simultaneous requests within the Studio worker memory budget.
        $slot = Cache::store('database')->lock('lightbox:sky-matte:inference', SkyMask::TIMEOUT + 60);
        if (! $slot->get()) { $this->release(4); return; }
        try {
            $jpeg = EditFiles::jpeg(EditFiles::disk()->get($path), 1600);
            try {
                $png = $sky->detect($jpeg);
            } catch (\RuntimeException $e) {
                if ($this->attempts() < 3) throw $e;
                report($e);
                $this->update(['state' => 'failed'], 'queued');
                return;
            }
            abort_unless(hash_equals($this->signature, $source()[2]), 409);
            if ($png === null) {
                $this->update(['state' => 'no_sky'], 'queued');
                return;
            }
            [$width, $height] = EditFiles::dimensions($png);
            EditFiles::put(EditAreaMasks::path($this->token), $png);
            $this->update(['state' => 'ready', 'width' => $width, 'height' => $height], 'queued');
        } finally {
            $slot->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        foreach (['queued', 'submitting', 'polling'] as $state) {
            $this->update(['state' => $state === 'submitting' ? 'unconfirmed' : 'failed'], $state);
        }
    }
}
