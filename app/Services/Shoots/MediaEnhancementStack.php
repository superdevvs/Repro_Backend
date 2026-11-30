<?php

namespace App\Services\Shoots;

use App\Models\{MediaEnhancement, Shoot, ShootFile, User};
use Illuminate\Support\Collection;

/** Resolve a photo's full bracket from source rows, independent of grid filters and pagination. */
class MediaEnhancementStack
{
    private const MAX_EXPOSURES = 7;

    public function __construct(private MediaEnhancementAccess $access, private ShootAuthorizationSupport $media,
        private BracketModeResolver $brackets) {}

    public function members(User $user, Shoot $shoot, ShootFile $file, array $hint = []): ?Collection
    {
        $files = $this->group($shoot, $file);
        $ids = $files->pluck('id')->all();
        if (! $files->contains('id', $file->id) || array_diff($hint, $ids)) return null;

        foreach ($files as $member) {
            $member->setRelation('shoot', $shoot);
            if (! $this->access->canUse($user, $shoot, $member)) return null;
        }
        return $files;
    }

    public function snapshot(Collection $files): array
    {
        $sources = $files->map(fn (ShootFile $file) => [
            $file->id, $file->content_version, $file->file_size, $file->shoot_service_id, $file->bracket_group, $file->sequence,
        ])->values();
        return ['ids' => $files->pluck('id')->values()->all(), 'signature' => hash('sha256', $sources->toJson())];
    }

    public function forJob(MediaEnhancement $job, User $user, Shoot $shoot, ShootFile $file): ?Collection
    {
        if ($job->shoot_id !== (int) $shoot->id || $job->user_id !== (int) $user->id) return null;
        $members = $this->members($user, $shoot, $file);
        if (! $members || (int) $members->first()->id !== $job->shoot_file_id
            || (int) $members->first()->content_version !== $job->source_version) return null;
        $snapshot = $job->provider_state['photo_stack'] ?? null;
        if (! $snapshot) return $members->count() === 1 ? $members : null;
        return $this->snapshot($members)['signature'] === ($snapshot['signature'] ?? null) ? $members : null;
    }

    private function group(Shoot $shoot, ShootFile $file): Collection
    {
        $tagged = (int) $file->bracket_group > 0;
        if (! $tagged && ! $this->stackCandidate($file)) return collect([$file]);

        $size = (int) $shoot->bracket_mode;
        $assignment = null;
        if ($file->shoot_service_id) {
            $assignment = $file->serviceItem;
            if (! $assignment || (int) $assignment->shoot_id !== (int) $shoot->id) return collect();
            $assignment->setRelation('shoot', $shoot);
            $size = $this->brackets->effectiveBracketMode($assignment);
            if ($size === null) return collect([$file]);
        }

        $query = ShootFile::where('shoot_id', $shoot->id)->where('shoot_service_id', $file->shoot_service_id)
            ->where(fn ($q) => $q->whereNull('workflow_stage')->orWhere('workflow_stage', ShootFile::STAGE_TODO))
            ->orderBy('id');
        if (! $tagged) {
            $query->where('uploaded_by', $file->uploaded_by);
            if ($size < 2 && (clone $query)->where('bracket_group', '>', 0)->exists()) return collect([$file]);
        }
        if ($tagged) $query->where('bracket_group', $file->bracket_group);
        else $query->where(fn ($q) => $q->whereNull('bracket_group')->orWhere('bracket_group', '<=', 0));
        $files = $query->get()->filter(function (ShootFile $candidate) use ($assignment, $tagged) {
            $candidate->setRelation('serviceItem', $assignment);
            return ($tagged || $this->stackCandidate($candidate)) && $this->access->kind($candidate) === 'photo';
        });
        $times = $files->mapWithKeys(fn ($member) => [$member->id => $this->captured($member) ?? $member->created_at?->timestamp]);
        $files = $files->sort(function ($a, $b) use ($tagged, $times) {
            if ($tagged && $a->sequence && $b->sequence && $a->sequence !== $b->sequence) {
                return (int) $a->sequence <=> (int) $b->sequence;
            }
            return ($times[$a->id] <=> $times[$b->id]) ?: strnatcasecmp($a->filename, $b->filename) ?: ($a->id <=> $b->id);
        })->values();

        if ($tagged || $size > 1) {
            $size = $size > 1 ? min($size, self::MAX_EXPOSURES) : self::MAX_EXPOSURES;
            return $files->chunk($size)->first(fn ($chunk) => $chunk->contains('id', $file->id))?->values() ?? collect();
        }
        // The grid infers untagged legacy bursts when the shoot has no recorded bracket size.
        // Consecutive camera filenames may cross a minute boundary. Contradictory names always split a burst.
        $group = collect();
        foreach ($files as $member) {
            if ($group->isNotEmpty() && ($group->count() >= self::MAX_EXPOSURES || ! $this->sameBurst($group->last(), $member))) {
                if ($group->contains('id', $file->id)) return $group;
                $group = collect();
            }
            $group->push($member);
        }
        return $group;
    }

    private function stackCandidate(ShootFile $file): bool
    {
        return strtolower((string) $file->media_type) === 'raw' || $this->media->isRawCameraFile($file);
    }

    private function captured(ShootFile $file): ?int
    {
        $value = data_get($file->metadata, 'captured_at');
        if (! is_string($value) || $value === '') return null;
        $stamp = strtotime(preg_replace('/^(\d{4}):(\d{2}):(\d{2})/', '$1-$2-$3', $value));
        return $stamp === false ? null : $stamp;
    }

    private function sameBurst(ShootFile $a, ShootFile $b): bool
    {
        $at = $this->captured($a);
        $bt = $this->captured($b);
        $gap = $at !== null && $bt !== null ? abs($at - $bt) : null;
        $numbered = preg_match('/^(.*?)(\d+)(?!.*\d)/', pathinfo($a->filename, PATHINFO_FILENAME), $left)
            && preg_match('/^(.*?)(\d+)(?!.*\d)/', pathinfo($b->filename, PATHINFO_FILENAME), $right);
        if ($numbered) {
            return $left[1] === $right[1] && abs((int) $left[2] - (int) $right[2]) === 1
                && ($gap === null || $gap <= 120);
        }
        return $gap !== null && $gap <= 15;
    }
}
