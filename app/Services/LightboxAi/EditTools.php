<?php

namespace App\Services\LightboxAi;

use App\Services\Studio\{StudioProviderSettings, VirtualStagingOptions};
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EditTools
{
    public function __construct(private StudioProviderSettings $providers) {}

    public function available(string $id, array $definition, array $credentials, ?string $scene = null): bool
    {
        if (! $definition['enabled']) {
            return false;
        }
        if ($id === 'virtual-staging' && ($definition['recipe_version'] ?? null) === StagingQualityReview::RECIPE && ! StagingQualityReview::configured()) return false;
        if (! EditRecipes::referencesReady($id, $scene)) {
            return false;
        }
        return filled($this->providers->credentials($definition['provider'], $credentials)['api_key'] ?? null);
    }

    public function catalog(array $scene, array $balances): array
    {
        $stored = $this->providers->stored();
        $tools = [];
        foreach (config('lightbox-ai.tools') as $id => $definition) {
            $reason = match (true) {
                ! $this->available($id, $definition, $stored, $scene['scene'] ?? null) => 'This edit is currently unavailable.',
                ! in_array($id, $scene['tools'] ?? [], true) => 'This edit is unavailable for this scene.',
                default => null,
            };
            $quotaExhausted = $reason === null && $balances[$id]['remaining'] === 0;
            $tools[] = ['id' => $id, 'label' => $definition['label'], 'recipe_version' => $definition['recipe_version'],
                'enabled' => $reason === null && ! $quotaExhausted, 'reason' => $quotaExhausted ? 'No previews remaining.' : $reason,
                'quota_exhausted' => $quotaExhausted] + $balances[$id];
        }

        return $tools;
    }

    public function options(string $tool, array $input): array
    {
        $regions = null;
        $mask = null;
        if (in_array($tool, EditAreaMasks::TOOLS, true) && array_key_exists('auto_mask', $input)) {
            $mask = Validator::make($input, ['auto_mask' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/D']])->validate()['auto_mask'];
            unset($input['auto_mask']);
        }
        if (in_array($tool, ['declutter', 'virtual-staging', 'green-grass', 'sky-replacement'], true)) {
            if (array_key_exists('regions', $input) || $tool === 'declutter') {
                $regions = $this->regions($input['regions'] ?? null);
            }
            unset($input['regions']);
        }
        $defaults = match ($tool) {
            'virtual-staging' => ['room_type' => 'living', 'style' => 'modern'],
            'extend-vertically' => ['ratio' => '4:5'],
            'sky-replacement' => ['sky' => 'CLEAR'],
            default => [],
        };
        if (array_diff_key($input, $defaults)) {
            throw ValidationException::withMessages(['settings' => 'Choose a supported setting for this edit.']);
        }
        $options = array_replace($defaults, $input);
        $choices = ['room_type' => array_keys(VirtualStagingOptions::ROOMS), 'style' => array_keys(VirtualStagingOptions::STYLES),
            'ratio' => ['4:5', '9:16'], 'sky' => ['CLEAR', 'LOW_CLOUD', 'HIGH_CLOUD']];
        foreach ($options as $key => $value) {
            Validator::make([$key => $value], [$key => ['required', 'string', Rule::in($choices[$key])]])->validate();
        }
        if ($regions !== null) $options['regions'] = $regions;
        if ($mask !== null) $options['auto_mask'] = $mask;
        return $options;
    }

    private function regions(mixed $polygons): array
    {
        $invalid = fn () => ValidationException::withMessages(['settings.regions' => 'Mark a valid area on the source photo.']);
        if (! is_array($polygons) || ! array_is_list($polygons) || ! $polygons || count($polygons) > 20) throw $invalid();
        $count = 0;
        $regions = [];
        foreach ($polygons as $polygon) {
            if (! is_array($polygon) || ! array_is_list($polygon) || count($polygon) < 3 || count($polygon) > 256) throw $invalid();
            $count += count($polygon);
            if ($count > 1024) throw $invalid();
            $points = [];
            foreach ($polygon as $point) {
                if (! is_array($point) || ! array_is_list($point) || count($point) !== 2) throw $invalid();
                foreach ($point as $value) {
                    if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0 || $value > 1) throw $invalid();
                }
                $points[] = [round($point[0], 6), round($point[1], 6)];
            }
            $twiceArea = 0.0;
            foreach ($points as $i => [$x, $y]) {
                [$nextX, $nextY] = $points[($i + 1) % count($points)];
                $twiceArea += $x * $nextY - $nextX * $y;
            }
            if (abs($twiceArea) < 0.000001) throw $invalid();
            $regions[] = $points;
        }
        return $regions;
    }
}
