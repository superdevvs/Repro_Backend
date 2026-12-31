<?php

namespace App\Services\LightboxAi;

use App\Jobs\ProcessLightboxAiEdit;
use App\Models\{LightboxAiEdit, Shoot, ShootFile, User};
use App\Services\Shoots\DeliveryPlanService;
use App\Services\Studio\StudioProviderSettings;
use App\Services\StudioVideo\VideoGenerationAccess;
use App\Support\LockedWrite;
use Illuminate\Support\Facades\DB;

class EditRequests
{
    public function __construct(private EditAccess $access, private EditScenes $scenes,
        private EditTools $tools, private EditAllowance $allowance, private StudioProviderSettings $providers) {}

    public function source(User $actor, Shoot $shoot, ShootFile $file, array $input): array
    {
        // Background selection jobs may know only the parent. Keep every step in
        // the same workflow even when a booking appears between previews.
        $parent = isset($input['parent_id']) ? LightboxAiEdit::where('actor_id', $actor->id)
            ->where('shoot_id', $shoot->id)->findOrFail($input['parent_id']) : null;
        $requested = $input['source_kind'] ?? $parent?->source_kind;
        [$members, $kind, $orders] = $this->access->resolve($actor, $shoot, $file,
            array_map('intval', $input['stack_file_ids'] ?? []), $requested);
        abort_if($requested !== null && $requested !== $kind, 409, 'The editing workflow changed. Reopen the photo.');
        $canonical = $members->first();
        $signature = $this->access->snapshot($members)['signature'];
        if ($parent) {
            abort_unless((int) $parent->shoot_file_id === (int) $canonical->id, 404);
            abort_unless($parent->source_kind === $kind, 409, 'Reopen the original edit to continue.');
            $this->access->authorizeJob($actor, $shoot, $file, $parent);
            abort_if($parent->expired(), 410, 'This draft has expired.');
            abort_unless($parent->usable(), 409, 'Wait for the parent preview to finish.');
            $this->access->assertCurrent($parent);
        }

        return [$members, $canonical, $signature, $parent, $kind, $orders];
    }

    public function catalog(User $actor, Shoot $shoot, ShootFile $file, array $input): array
    {
        [$members, $canonical, $signature, $parent, $kind, $booked] = $this->source($actor, $shoot, $file, $input);
        $scene = $this->scenes->catalog($actor, $shoot, $canonical, $members, $signature, $parent);
        $ordered = $kind === 'ordered';
        $period = $ordered ? ['plan' => 'ordered'] : $this->allowance->period($actor);
        if ($ordered) {
            $orders = app(OrderedEdits::class);
            $balances = array_fill_keys(array_keys(config('lightbox-ai.tools')), [
                'remaining' => 0, 'limit' => 0, 'resets_at' => null, 'unlimited' => false,
            ]);
            foreach ($booked as $order) {
                $id = $order['tool'];
                $balances[$id]['remaining'] += $orders->available($order, $canonical);
                $balances[$id]['limit'] += $order['limit'];
                $balances[$id]['order_label'] = implode(' · ', array_filter([$order['unit'], $order['name']]));
            }
            $tools = array_values(array_filter($this->tools->catalog($scene, $balances), fn ($t) => isset($t['order_label'])));
        } else {
            $tools = $this->tools->catalog($scene, $this->allowance->balances($actor, $period));
        }
        $enabled = collect($tools)->where('enabled', true)->pluck('id')->all();
        $scene['suggestions'] = array_slice(array_values(array_intersect($scene['tools'], $enabled)), 0, 2);
        $version = (int) ($canonical->content_version ?? 1);
        [$width, $height] = app(EditPublisher::class)->dimensions($canonical);
        $jobs = LightboxAiEdit::where('actor_id', $actor->id)->where('shoot_id', $shoot->id)
            ->where('shoot_file_id', $canonical->id)->where('source_kind', $kind)
            ->when($ordered, fn ($query) => $query->where(function ($scope) use ($booked) {
                foreach ($booked as $order) {
                    $scope->orWhere(['quota_bucket' => $order['bucket'], 'tool' => $order['tool']]);
                }
            }))
            ->whereNull('private_bytes_deleted_at')->where('status', '!=', 'expired')
            ->latest('id')->limit(100)->get()
            ->filter(fn ($job) => $job->source_ids === $members->pluck('id')->all() && ! $job->expired());

        return ['source' => ['kind' => $kind, 'version' => $version, 'signature' => $signature,
                'width' => $width, 'height' => $height],
            'destination' => match ($kind) {
                'ordered' => 'review', 'review' => 'edited', 'raw' => 'versions', 'delivered' => 'gallery',
            },
            'can_switch_mode' => $booked && OrderedEdits::canEditPhoto($actor),
            'scene' => $scene,
            'billing' => GenerationBilling::offer($actor, $period['plan'] === 'free'), 'tools' => $tools,
            'jobs' => $jobs->map(fn ($job) => EditPresentation::job($job, $version))->values()->all()];
    }

    public function correct(User $actor, Shoot $shoot, ShootFile $file, array $input): array
    {
        [$members, $canonical, $signature, $parent] = $this->source($actor, $shoot, $file, $input);
        abort_if(isset($input['source_signature']) && $input['source_signature'] !== $signature, 409, 'The source has changed.');
        $signals = array_map(fn ($value) => (bool) $value, $input['signals'] ?? []);
        $this->scenes->correct($actor, $shoot, $canonical, $members, $signature, $parent, $input['scene'], $signals);
        return $this->catalog($actor, $shoot, $file, $input);
    }

    public function start(User $actor, Shoot $shoot, ShootFile $file, array $input): LightboxAiEdit
    {
        [$members, $canonical, $signature, $parent, $kind] = $this->source($actor, $shoot, $file, $input);
        $tool = $input['tool'];
        $definition = config('lightbox-ai.tools')[$tool];
        $options = $this->tools->options($tool, $input['settings'] ?? []);
        $version = (int) ($canonical->content_version ?? 1);
        $variation = (bool) ($input['variation'] ?? false);
        abort_if($version !== (int) $input['source_version'] || (isset($input['source_signature']) && $input['source_signature'] !== $signature),
            409, 'The source has changed. Refresh this photo before previewing.');
        $identityForRecipe = static fn (string $recipe): string => hash('sha256', json_encode([
            $actor->id, $shoot->id, $canonical->id, $signature, $parent?->id, $tool, $recipe, $options,
        ], JSON_THROW_ON_ERROR));
        if (in_array($kind, ['ordered', 'review'], true)) {
            $base = $identityForRecipe;
            $identityForRecipe = static fn (string $recipe): string => hash('sha256', $kind.':'.$base($recipe));
        }
        $identity = $identityForRecipe($definition['recipe_version']);
        $key = strtolower($input['idempotency_key']);
        $fingerprintForRecipe = static fn (string $recipe): string => hash('sha256', $identityForRecipe($recipe).(int) $variation);
        if ($known = $this->requested($actor, $key, $fingerprintForRecipe)) {
            $this->access->authorizeJob($actor, $shoot, $canonical, $known);
            return $known;
        }
        VideoGenerationAccess::authorizeHoliday($actor, $tool, $options);
        if (isset($options['auto_mask'])) {
            $sourceKeys = EditAreaMasks::sourceKeys($actor->id, $shoot->id, $canonical->id, $signature, $parent?->id, $tool);
            abort_unless(EditAreaMasks::ready($sourceKeys, $options['auto_mask']), 422,
                'The automatic selection is unavailable for this source. Select the area again.');
        }

        // Outpainting depends on the source and target dimensions, so it can start before classification.
        $scene = $tool === 'extend-vertically'
            ? $this->scenes->present('pending', [], $parent, $canonical)
            : $this->scenes->catalog($actor, $shoot, $canonical, $members, $signature, $parent);
        if ($tool === 'golden-hour') {
            $options['source_scene'] = $scene['scene'];
            $identity = hash('sha256', json_encode([$identity, $scene['scene']], JSON_THROW_ON_ERROR));
        }
        return LockedWrite::run(fn () => DB::transaction(function () use ($actor, $shoot, $file, $input, $signature, $parent, $kind,
            $tool, $definition, $options, $version, $variation, $identity, $key, $fingerprintForRecipe, $scene) {
            $this->reserveWriter();
            // A release can change the billing and destination without changing the JPEG.
            if ($file->workflow_stage === ShootFile::STAGE_VERIFIED) app(DeliveryPlanService::class)->forgetReleasedFiles($shoot);
            $actor = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->isAccountEligibleForAuthentication(), 403);
            if ($known = $this->requested($actor, $key, $fingerprintForRecipe)) {
                $this->access->authorizeJob($actor, $shoot->fresh(), $file->fresh(), $known);
                return $known;
            }
            // Recheck every exposure and the selected private parent after serializing the reservation.
            [$members, $canonical, $current, , $currentKind] = $this->source($actor, $shoot->newQuery()->findOrFail($shoot->id),
                $file->newQuery()->findOrFail($file->id), $input);
            abort_unless($current === $signature && $currentKind === $kind, 409, 'The source has changed.');
            $existing = $variation ? null : LightboxAiEdit::where('identity_key', $identity)
                ->whereIn('status', [...LightboxAiEdit::ACTIVE, 'ready', 'publishing', 'published'])
                ->where(fn ($q) => $q->where('status', '!=', 'ready')->orWhereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->latest('id')->first();
            if ($existing) $this->access->authorizeJob($actor, $shoot->fresh(), $canonical, $existing);
            if (! $existing) {
                if (isset($options['auto_mask'])) {
                    $retained = DB::table('lightbox_area_selections')->where('token', $options['auto_mask'])->where('state', 'ready')
                        ->update(['updated_at' => now()]);
                    abort_unless($retained, 422, 'The automatic selection has expired. Select the area again.');
                }
                abort_if($variation && LightboxAiEdit::where('identity_key', $identity)->where('status', 'reconciling')->exists(),
                    409, 'A previous request for this edit is still being checked.');
                abort_unless($this->tools->available($tool, $definition, $this->providers->stored(), $scene['scene']), 503, 'This edit is currently unavailable.');
                abort_unless(in_array($tool, $scene['tools'] ?? [], true), 422, 'This edit is unavailable for this scene.');
                if ($kind === 'ordered') {
                    $bucket = app(OrderedEdits::class)->reserve($actor, $shoot->fresh(), $canonical, $tool);
                } else {
                    $period = $this->allowance->period($actor);
                    $balance = $this->allowance->balances($actor, $period)[$tool];
                    if (! $balance['unlimited'] && $balance['remaining'] < 1) {
                        throw GenerationBilling::exhausted($actor, $period['plan'] === 'free', $tool, 'No previews remaining for this edit.', 429);
                    }
                    $bucket = $this->allowance->reservationBucket($period, $balance);
                }
                $lineage = $parent?->lineage ?? data_get($canonical->ai_editing_metadata, 'lineage', []);
                $treatment = ShootFile::normalizeTreatment($canonical->treatment);
                if ($treatment) $lineage[] = str_replace('_', '-', $treatment);
                $existing = LightboxAiEdit::create([
                    'actor_id' => $actor->id, 'quota_owner_id' => $actor->id, 'shoot_id' => $shoot->id,
                    'shoot_file_id' => $canonical->id, 'source_kind' => $kind,
                    'source_version' => $version, 'source_signature' => $signature, 'source_ids' => $members->pluck('id')->all(),
                    'parent_id' => $parent?->id, 'tool' => $tool, 'options' => $options,
                    'lineage' => array_values(array_unique([...$lineage, $tool])), 'recipe_version' => $definition['recipe_version'],
                    'identity_key' => $identity, 'quota_bucket' => $bucket, 'quota_state' => 'reserved',
                    'status' => 'queued', 'phase' => 'queued', 'provider_state' => $tool === 'green-grass' && ! isset($options['auto_mask']) && empty($options['regions'])
                        ? ['shared_lawn_selection' => true] : [],
                ]);
                // The studio queue uses the same database, so the row and its enqueue commit together.
                ProcessLightboxAiEdit::dispatch($existing->id)->beforeCommit();
            }
            DB::table('lightbox_ai_edit_requests')->insert([
                'actor_id' => $actor->id, 'request_key' => $key, 'fingerprint' => $fingerprintForRecipe($definition['recipe_version']), 'edit_id' => $existing->id,
            ]);

            return $existing;
        }), 'lightbox-ai-reserve-preview');
    }

    public function startBatch(User $actor, Shoot $shoot, string $tool, array $items): array
    {
        // Only reservations and database queue rows are created here. Provider work starts
        // after commit, so one ineligible photo cannot leave a half-charged selection.
        return LockedWrite::run(fn () => DB::transaction(function () use ($actor, $shoot, $tool, $items) {
            $this->reserveWriter();
            $files = ShootFile::where('shoot_id', $shoot->id)->whereIn('id', array_column($items, 'file_id'))->get()->keyBy('id');
            abort_if($files->count() !== count($items), 404, 'One of the selected photos is no longer available.');
            $accepted = [];
            foreach ($items as $item) {
                $job = $this->start($actor, $shoot, $files->get($item['file_id']), ['tool' => $tool] + $item);
                $accepted[] = ['file_id' => (int) $item['file_id'], 'job_id' => $job->id, 'status' => $job->status];
            }
            return $accepted;
        }), 'lightbox-ai-reserve-batch');
    }

    private function reserveWriter(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite ignores FOR UPDATE. Acquire the writer before replay and quota reads.
            DB::statement('UPDATE lightbox_ai_edit_requests SET edit_id = edit_id WHERE 0');
        }
    }

    private function requested(User $actor, string $key, callable $fingerprintForRecipe): ?LightboxAiEdit
    {
        $request = DB::table('lightbox_ai_edit_requests')->where('actor_id', $actor->id)->where('request_key', $key)->first();
        if (! $request) {
            return null;
        }
        $edit = LightboxAiEdit::where('actor_id', $actor->id)->findOrFail($request->edit_id);
        // A deployment can change the server-selected recipe between a submission and its retry.
        abort_unless(hash_equals($request->fingerprint, $fingerprintForRecipe($edit->recipe_version)), 409, 'This request key was already used for a different edit.');
        return $edit;
    }
}
