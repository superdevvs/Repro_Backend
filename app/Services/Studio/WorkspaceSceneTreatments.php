<?php

namespace App\Services\Studio;

use App\Models\StudioWorkspace;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class WorkspaceSceneTreatments
{
    public const PRESETS = [
        'virtual-staging' => 'Virtually stage an unfurnished room with proportionate neutral contemporary furniture. Leave an already furnished room structurally and materially intact.',
        'green-grass' => 'Restore natural green color to the existing lawn only. Preserve shadows, grass texture, pavement, mulch and the original landscaping.',
        'twilight' => 'Apply a photographic twilight grade with muted dusk tones and restrained warmth through existing windows. Preserve the property and sky geometry.',
        'golden-hour' => 'Give the scene soft warm late-afternoon light. Preserve its existing surfaces, landmarks, windows, and camera position.',
        'sky-replacement' => 'In an exterior, replace only the visible sky with natural blue sky and soft light clouds. Leave interiors and every structure unchanged.',
        'declutter' => 'Remove small loose clutter only. Preserve furniture, built-ins, fixtures, finishes, lighting, and the original composition.',
        'listing-ready' => 'Balance exposure, white balance and highlight detail for a clean real estate listing photograph. Preserve all objects and geometry.',
        'window-recovery' => 'Restore readable detail in overly bright windows while retaining a naturally lit interior. Do not invent a new view or alter the window openings.',
    ];

    public const STRENGTHS = ['subtle', 'balanced', 'strong'];

    public static function prompt(string $preset, string $strength): string
    {
        return self::PRESETS[$preset].' Use a '.$strength.' treatment. Preserve property structure, permanent fixtures, camera perspective, and photorealism. Do not add text or logos.';
    }

    public static function fingerprint(array $item): string
    {
        return hash('sha256', json_encode(StudioWorkspace::canonicalConfig(Arr::only($item,
            ['id', 'fileId', 'stackFileIds', 'shootId', 'mediaRef', 'path', 'mergedPath', 'sourceVersion'])), JSON_THROW_ON_ERROR));
    }

    public static function find(StudioWorkspace $workspace, array $item, string $state): ?array
    {
        $record = $workspace->scene_treatments[$item['id']][$state] ?? null;

        return $record && ($record['source'] ?? '') === self::fingerprint($item) ? $record : null;
    }

    public static function assetPath(StudioWorkspace $workspace, array $record): string
    {
        $id = $record['id'];

        return "studio/scene-previews/{$workspace->id}/{$id}.jpg";
    }

    public static function bytes(StudioWorkspace $workspace, array $record): string
    {
        $bytes = Storage::disk('local')->get(self::assetPath($workspace, $record));
        if (! is_string($bytes) || $bytes === '') {
            throw new RuntimeException('This photo preview is no longer available. Regenerate it before rendering.');
        }

        return $bytes;
    }

    /** Remove superseded files only after the new scene state commits successfully. */
    public static function retireFiles(StudioWorkspace $workspace, array $before, array $after): void
    {
        $removed = array_diff_key(self::files($before), self::files($after));
        if ($removed) {
            $paths = array_map(fn (array $record) => self::assetPath($workspace, $record), array_values($removed));
            DB::afterCommit(fn () => Storage::disk('local')->delete($paths));
        }
    }

    private static function files(array $states): array
    {
        $files = [];
        foreach ($states as $record) {
            $files[$record['id']] = $record;
            if (! empty($record['base'])) {
                $files[$record['base']['id']] = $record['base'];
            }
        }

        return $files;
    }

    public static function present(StudioWorkspace $workspace): array
    {
        $result = [];
        foreach ($workspace->media ?? [] as $item) {
            foreach (['preview', 'kept'] as $state) {
                if ($record = self::find($workspace, $item, $state)) {
                    $result[$item['id']][$state] = Arr::except($record, ['source', 'base']) + [
                        'url' => '/api/studio/workspaces/'.$workspace->id.'/scene-previews/'.$record['id'],
                    ];
                }
            }
        }

        return $result;
    }
}
