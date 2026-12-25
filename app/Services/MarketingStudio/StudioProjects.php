<?php

namespace App\Services\MarketingStudio;

use App\Exceptions\PublicApiException;
use App\Models\User;
use App\Services\ListingStudio\ListingStudioCreditReservationService;
use App\Services\ListingStudio\ListingStudioCreditService;
use App\Services\SocialStudio\SocialDesigns;
use App\Support\LockedWrite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

final class StudioProjects
{
    public function __construct(
        private readonly DesignPlanner $planner,
        private readonly ListingStudioCreditReservationService $reservations,
        private readonly ListingStudioCreditService $credits,
        private readonly ProjectMedia $media,
        private readonly SocialDesigns $social,
    ) {}

    /** Persist a request key before contacting Robbie, so retrying never submits the same operation twice. */
    public function plan(User $client, array $data): array
    {
        $editId = (string) Str::uuid();
        $existing = LockedWrite::run(fn () => DB::transaction(function () use ($client, $data, $editId) {
            $project = $this->project($client, $data);
            $this->checkVersion($project, $data);
            $hash = $this->hash($data);
            $previous = DB::table('marketing_design_edits')->where([
                'project_id' => $project->id, 'request_id' => $data['request_id'],
            ])->first();
            if ($previous) {
                $this->sameRequest($previous, $hash);
                if ($previous->status !== 'ready') {
                    throw new PublicApiException('This request has no completed design yet. Check its status before starting another.', 'plan_incomplete', 409);
                }

                return ['edit_id' => $previous->id, 'plan' => json_decode($previous->plan, true, 32, JSON_THROW_ON_ERROR)];
            }
            DB::table('marketing_design_edits')->insert([
                'id' => $editId, 'project_id' => $project->id, 'base_version' => $project->version,
                'request_id' => $data['request_id'], 'request_hash' => $hash, 'status' => 'pending',
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);

            return null;
        }), 'marketing.start');
        if ($existing) {
            return $existing;
        }

        $edit = DB::table('marketing_design_edits')->where('id', $editId)->where('status', 'pending');
        try {
            // All network work is outside transactions, including when recovering a busy SQLite write.
            $fields = $this->planner->generate($data);
            $ready = LockedWrite::run(fn () => DB::transaction(function () use ($client, $data, $edit, $fields) {
                // Another tab may have saved while the request was in flight. Keep the meter
                // for reconciliation, but never offer those layers for a newer revision.
                $project = $this->project($client, $data, false);
                $current = $data['version'] === (int) $project->version;
                $updated = $edit->update($fields + ['status' => $current ? 'ready' : 'superseded', 'updated_at' => now('UTC')]);

                return $current && $updated === 1;
            }), 'marketing.ready');
            if (! $ready) {
                throw new PublicApiException('A newer version exists. Reload this design before continuing.', 'stale_design', 409);
            }
        } catch (Throwable $error) {
            LockedWrite::run(fn () => $edit->update(['status' => 'failed', 'updated_at' => now('UTC')]), 'marketing.failed');
            if ($error instanceof PublicApiException) {
                throw $error;
            }
            Log::warning('Marketing Studio proposal incomplete.', ['edit' => $editId, 'type' => $error::class]);
            throw new PublicApiException('Robbie could not finish this proposal. Your editing credit has not changed.', 'plan_incomplete', 503);
        }

        return ['edit_id' => $editId, 'plan' => json_decode($fields['plan'], true, 32, JSON_THROW_ON_ERROR)];
    }

    /** A proposal becomes part of the review only when the client includes it in edit_ids. */
    public function quote(User $client, array $data): array
    {
        return LockedWrite::run(fn () => DB::transaction(function () use ($client, $data) {
            $project = $this->project($client, $data);
            $this->checkVersion($project, $data);
            $review = $this->review($client, $project, $data['edit_ids']);
            $id = (string) Str::uuid();
            DB::table('marketing_projects')->where('id', $project->id)->update([
                'quote_id' => $id, 'quote_hash' => $review['hash'], 'quote_expires_at' => now('UTC')->addMinutes(15),
            ]);

            return ['quote_id' => $id] + $review['summary'];
        }), 'marketing.quote');
    }

    public function save(User $client, array $data): array
    {
        $hash = $this->hash($data);

        return LockedWrite::run(fn () => DB::transaction(function () use ($client, $data, $hash) {
            $project = $this->project($client, $data, false);
            $previous = DB::table('marketing_project_versions')->where([
                'project_id' => $project->id, 'idempotency_key' => $data['idempotency_key'],
            ])->first();
            if ($previous) {
                $this->sameRequest($previous, $hash);

                return $this->receipt($previous, $project->format);
            }
            $this->checkVersion($project, $data);
            $review = $this->review($client, $project, $data['edit_ids']);
            if ($project->quote_id !== $data['quote_id'] || $project->quote_hash !== $review['hash']
                || ! $project->quote_expires_at || CarbonImmutable::parse($project->quote_expires_at, 'UTC')->isPast()) {
                throw new PublicApiException('This review changed or expired. Review the total again before saving.', 'quote_stale', 409);
            }
            if (! $review['summary']['can_save']) {
                throw new PublicApiException('Add editing credit to save these changes.', 'insufficient_credits', 409);
            }

            $preview = $this->media->authorize($client, $data['format'], $data['document']);
            $socialVersion = $data['format'] === 'social' ? $this->saveSocial($client, $data) : null;
            $receipt = (string) Str::uuid();
            $total = $review['summary']['amount_cents'];
            if ($total > 0) {
                $this->reservations->captureDesign($client, $review['subscription'], $receipt, $total);
                $captured = DB::table('marketing_design_edits')->where('project_id', $project->id)
                    ->whereIn('id', $review['new'])->whereNull('receipt_id')
                    ->update(['receipt_id' => $receipt, 'updated_at' => now('UTC')]);
                if ($captured !== count($review['new'])) {
                    throw new PublicApiException('Review these changes again.', 'quote_stale', 409);
                }
            }

            $version = [
                'project_id' => $project->id, 'version' => $data['version'] + 1, 'social_version' => $socialVersion,
                'title' => $data['title'], 'mode' => $data['mode'], 'document' => $data['document'],
                'receipt_id' => $receipt, 'quote_id' => $data['quote_id'], 'idempotency_key' => $data['idempotency_key'],
                'request_hash' => $hash, 'amount_cents' => $total, 'remaining_cents' => $review['summary']['remaining_cents'],
                'created_at' => now('UTC')->toDateTimeString(),
            ];
            DB::table('marketing_project_versions')->insert($version);
            $changed = DB::table('marketing_projects')->where('id', $project->id)
                ->where('version', $data['version'])->where('quote_id', $data['quote_id'])->update([
                    'version' => $version['version'], 'format' => $data['format'], 'updated_at' => $version['created_at'],
                    'preview_asset_id' => $preview,
                    'quote_id' => null, 'quote_hash' => null, 'quote_expires_at' => null,
                ]);
            if (! $changed) {
                throw new PublicApiException('Reload this design before saving.', 'stale_design', 409);
            }

            return $this->receipt((object) $version, $data['format']);
        }), 'marketing.save');
    }

    private function saveSocial(User $client, array $data): int
    {
        $document = Validator::make(json_decode($data['document'], true, 64, JSON_THROW_ON_ERROR), [
            'socialVersion' => 'required|integer|min:1', 'changes' => 'required|array',
        ])->validate();
        $changes = Validator::make($document['changes'], SocialDesigns::DESIGN_RULES)->validate();
        $saved = $this->social->save($client, $changes + ['version' => $document['socialVersion']], $data['project_id']);

        return $saved['version'];
    }

    /** Owner, format and version are separate from the client-supplied editable document. */
    private function project(User $client, array $data, bool $create = true): object
    {
        $id = $data['project_id'];
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite can wait for a writer before the first read. Promoting a stale read
            // snapshot instead fails immediately, even with busy_timeout configured.
            DB::table('marketing_projects')->where(['id' => $id, 'client_id' => $client->id])
                ->update(['version' => DB::raw('version')]);
        }
        $format = $data['format'] ?? null;
        $social = DB::table('social_designs')->where('id', $id)->value('client_id');
        if ($social !== null || $format === 'social') {
            abort_unless((int) $social === (int) $client->id && ($format === null || $format === 'social'), 404);
            $format = 'social';
        }
        if ($create && ! $data['version']) {
            DB::table('marketing_projects')->insertOrIgnore([
                'id' => $id, 'client_id' => $client->id, 'version' => 0, 'format' => $format,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }
        $project = DB::table('marketing_projects')->where(['id' => $id, 'client_id' => $client->id])->lockForUpdate()->first();
        abort_unless($project, 404);
        if ($format && $project->format && $project->format !== $format) {
            throw new PublicApiException('Open the matching design to continue.', 'invalid_format', 409);
        }
        if ($format && ! $project->format && $create) {
            DB::table('marketing_projects')->where('id', $id)->update(['format' => $format]);
            $project->format = $format;
        }

        return $project;
    }

    private function checkVersion(object $project, array $data): void
    {
        if ($data['version'] !== (int) $project->version) {
            throw new PublicApiException('A newer version exists. Reload this design before saving.', 'stale_design', 409);
        }
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function sameRequest(object $previous, string $hash): void
    {
        if (! hash_equals($previous->request_hash, $hash)) {
            throw new PublicApiException('This request was already used for different changes.', 'idempotency_conflict', 409);
        }
    }

    private function review(User $client, object $project, array $ids): array
    {
        sort($ids, SORT_STRING);
        $edits = DB::table('marketing_design_edits')->where('project_id', $project->id)
            ->whereIn('id', $ids)->get(['id', 'status', 'receipt_id', 'base_version', 'direct_nanos']);
        if ($edits->count() !== count($ids)) {
            throw new PublicApiException('Review the selected changes in this project.', 'invalid_edits', 409);
        }
        $new = $edits->whereNull('receipt_id');
        foreach ($new as $edit) {
            if ($edit->status !== 'ready' || ! $edit->direct_nanos || (int) $edit->base_version !== (int) $project->version) {
                throw new PublicApiException('These changes are not ready to save in this version.', 'edit_pending', 409);
            }
        }
        // One 10x charge for all accepted work, rounded once to cents (half up), minimum $1 per paid save.
        $total = $new->isEmpty() ? 0 : max(100, intdiv((int) $new->sum('direct_nanos') + 500000, 1000000));
        $subscription = $this->reservations->selection($client)['creditSubscription'];
        $available = $subscription ? $this->credits->summary($subscription)['available_cents'] : 0;
        $summary = [
            'amount_cents' => $total, 'available_cents' => $available,
            'remaining_cents' => max(0, $available - $total), 'can_save' => $total <= $available,
        ];
        $hash = $this->hash([$client->id, $project->id, $project->version, $ids, $total,
            $total ? [$available, $subscription?->id, $subscription?->current_period_end] : null]);

        return ['summary' => $summary, 'hash' => $hash, 'subscription' => $subscription?->id, 'new' => $new->pluck('id')->all()];
    }

    private function query(User $client, ?int $version = null): Builder
    {
        return DB::table('marketing_projects as p')->where('p.client_id', $client->id)
            ->join('marketing_project_versions as v', 'v.project_id', '=', 'p.id')
            ->when($version, fn ($q) => $q->where('v.version', $version), fn ($q) => $q->whereColumn('v.version', 'p.version'))
            ->select(['v.project_id', 'v.version', 'p.format', 'v.title', 'v.mode', 'v.created_at', 'v.social_version']);
    }

    public function recent(User $client, ?string $format, int $page): array
    {
        $versions = $this->query($client)->when($format, fn ($q) => $q->where('p.format', $format))
            ->addSelect('p.preview_asset_id')->orderByDesc('p.updated_at')->orderByDesc('p.id')
            ->offset(($page - 1) * 30)->limit(31)->get();
        $rows = $versions->take(30);
        $types = $this->media->previewTypes($client, $rows->pluck('preview_asset_id')->filter()->unique()->values()->all());
        $projects = $rows->map(function ($row) use ($types) {
            $summary = $this->summary($row, $row->format);
            if (isset($types[$row->preview_asset_id])) {
                $summary['preview_asset_id'] = $row->preview_asset_id;
                $summary['preview_mime'] = $types[$row->preview_asset_id];
            }

            return $summary;
        });

        return ['projects' => $projects->all(), 'has_more' => $versions->count() > 30];
    }

    public function show(User $client, string $project, ?int $version): array
    {
        $row = $this->query($client, $version)->where('p.id', $project)->addSelect('v.document')->first();
        abort_unless($row, 404);
        if (MarketingStudioAccess::rep($client)) {
            if ($row->format === 'social') {
                $this->social->get($client, $project, $row->social_version);
            } else {
                $this->media->authorize($client, $row->format, $row->document);
            }
        }

        return $this->summary($row, $row->format) + ['document' => json_decode($row->document, false, 64, JSON_THROW_ON_ERROR)];
    }

    private function summary(object $row, string $format): array
    {
        return [
            'project_id' => $row->project_id, 'version' => (int) $row->version, 'format' => $format,
            'title' => $row->title, 'mode' => $row->mode,
            'updated_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String(),
        ] + ($row->social_version ? ['social_version' => (int) $row->social_version] : []);
    }

    private function receipt(object $row, string $format): array
    {
        return $this->summary($row, $format) + [
            'receipt_id' => $row->receipt_id, 'amount_cents' => (int) $row->amount_cents, 'remaining_cents' => (int) $row->remaining_cents,
        ];
    }
}
