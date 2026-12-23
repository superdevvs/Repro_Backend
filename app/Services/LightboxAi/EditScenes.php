<?php

namespace App\Services\LightboxAi;

use App\Jobs\DetectLightboxScene;
use App\Models\{LightboxAiEdit, Shoot, ShootFile, User};
use App\Services\Studio\HolidayWeather;
use App\Support\LockedWrite;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EditScenes
{
    public const SIGNALS = ['lawn', 'sky', 'daylight', 'emptyRoom', 'clutter', 'portraitSuitable'];

    public function key(string $signature, ?int $parentId, int $actorId = 0): string
    {
        return hash('sha256', "scene-2|{$signature}|{$parentId}|{$actorId}");
    }

    public function catalog(User $actor, Shoot $shoot, ShootFile $canonical, Collection $members, string $signature, ?LightboxAiEdit $parent): array
    {
        $private = $this->key($signature, $parent?->id, $actor->id);
        $shared = $this->key($signature, $parent?->id);
        $rows = DB::table('lightbox_ai_scenes')->whereIn('cache_key', [$private, $shared])->get()->keyBy('cache_key');
        $row = $rows->get($private) ?? $rows->get($shared);
        if (! $row) {
            LockedWrite::run(fn () => DB::transaction(function () use ($shared, $actor, $shoot, $canonical, $parent, $signature) {
                $inserted = DB::table('lightbox_ai_scenes')->insertOrIgnore(['cache_key' => $shared, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
                if ($inserted) DetectLightboxScene::dispatch($actor->id, $shoot->id, $canonical->id, $signature, $parent?->id)->beforeCommit();
            }), 'lightbox.scene.enqueue');
        }
        $status = $row->status ?? 'pending';
        if ($row && $status === 'pending' && now()->subMinutes(5)->gt($row->updated_at)) $status = 'unavailable';

        return $this->present($status, json_decode($row->result ?? '{}', true) ?: [], $parent, $canonical);
    }

    public function correct(User $actor, Shoot $shoot, ShootFile $canonical, Collection $members, string $signature, ?LightboxAiEdit $parent, string $scene, array $signals = []): array
    {
        abort_unless(in_array($scene, ['interior', 'exterior', 'unknown'], true), 422);
        $prior = $this->catalog($actor, $shoot, $canonical, $members, $signature, $parent);
        $result = ['scene' => $scene, 'signals' => array_replace($prior['scene'] === $scene ? $prior['signals'] : [],
            array_intersect_key($signals, array_flip(self::SIGNALS)))];
        LockedWrite::run(fn () => DB::table('lightbox_ai_scenes')->upsert([['cache_key' => $this->key($signature, $parent?->id, $actor->id),
            'status' => 'manual', 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]],
            ['cache_key'], ['status', 'result', 'updated_at']), 'lightbox.scene.override');

        return $this->present('manual', $result, $parent, $canonical);
    }

    public function present(string $status, array $result, ?LightboxAiEdit $parent, ?ShootFile $source = null): array
    {
        $scene = $result['scene'] ?? 'unknown';
        $signals = $result['signals'] ?? [];
        $choices = $scene === 'interior' ? ['virtual-staging' => 'emptyRoom', 'declutter' => 'clutter', 'golden-hour' => 'daylight']
            : ($scene === 'exterior' ? ['green-grass' => 'lawn', 'twilight' => 'daylight', 'sky-replacement' => 'sky', 'golden-hour' => 'daylight'] : []);
        $applied = $parent?->lineage ?? data_get($source?->ai_editing_metadata, 'lineage', []);
        if ($source?->treatment) $applied[] = str_replace('_', '-', $source->treatment);
        $tools = [];
        foreach ($choices as $name => $signal) {
            if (in_array($name, $applied, true) || ($signals[$signal] ?? false) !== true) continue;
            if (in_array($name, ['twilight', 'golden-hour'], true) && array_intersect($applied, ['twilight', 'golden-hour'])) continue;
            $tools[] = $name;
        }
        // Snow removal must also work on overcast photos without visible grass or sky.
        if ($scene === 'exterior' && ! in_array('holiday', $applied, true)
            && config('lightbox-ai.tools.holiday.enabled') && HolidayWeather::availableUntil()) {
            $tools[] = 'holiday';
        }
        if (! in_array('extend-vertically', $applied, true)) $tools[] = 'extend-vertically';
        $suggestions = array_values(array_filter($tools, fn ($tool) => config("lightbox-ai.tools.{$tool}.enabled", false)));

        return ['status' => $status, 'scene' => $scene, 'signals' => $signals, 'tools' => $tools, 'suggestions' => array_slice($suggestions, 0, 2)];
    }
}
