<?php

namespace App\Services\LightboxAi;

use App\Services\Studio\{StudioProviderSettings, VirtualStagingOptions};
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EditTools
{
    public function __construct(private StudioProviderSettings $providers) {}

    public function available(string $id, array $definition, array $credentials): bool
    {
        if (! $definition['enabled']) {
            return false;
        }
        if ($id === 'extend-vertically') {
            $route = $this->providers->route('outpaint', $credentials);
            return in_array($route['provider'] ?? '', ['fal', 'openai'], true)
                && $this->providers->readiness('outpaint', $route, $credentials)['ready'];
        }
        $providers = in_array($id, ['green-grass', 'twilight'], true)
            ? ['autoenhance', 'fal'] : [$definition['provider']];
        foreach ($providers as $provider) {
            if (! filled($this->providers->credentials($provider, $credentials)['api_key'] ?? null)) {
                return false;
            }
        }
        return true;
    }

    public function catalog(array $scene, array $balances): array
    {
        $stored = $this->providers->stored();
        $tools = [];
        foreach (config('lightbox-ai.tools') as $id => $definition) {
            $reason = match (true) {
                ! $this->available($id, $definition, $stored) => 'This edit is currently unavailable.',
                ! in_array($id, $scene['tools'] ?? [], true) => 'This edit is unavailable for this scene.',
                $balances[$id]['remaining'] === 0 => 'No previews remaining.',
                default => null,
            };
            $tools[] = ['id' => $id, 'label' => $definition['label'], 'enabled' => $reason === null, 'reason' => $reason] + $balances[$id];
        }

        return $tools;
    }

    public function options(string $tool, array $input): array
    {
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
        return $options;
    }
}
