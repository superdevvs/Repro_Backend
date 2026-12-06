<?php

namespace App\Services\Shoots;

use App\Models\Shoot;
use App\Support\ShootAddress;
use Illuminate\Http\Response;

/** Serves the reviewed, self-contained viewer with inert model data. */
class ShootThreeDPlanViewer
{
    public const NO_STORE = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function generated(array $model, Shoot $shoot): Response
    {
        $path = resource_path('three-d-plan');
        $script = file_get_contents($path.'/viewer.js');
        $template = file_get_contents($path.'/viewer.html');
        $scriptSource = "'sha256-".base64_encode(hash('sha256', $script, true))."'";

        // Only room and floor geometry reaches the viewer. File names,
        // provider identifiers, validation notes and addresses in source
        // exports are deliberately outside this projection.
        $viewModel = [
            'address' => ShootAddress::streetWithAptSuite($shoot->address, $shoot->property_details ?? []),
            'city' => $shoot->city,
            'state' => $shoot->state,
            'scale' => ['unit' => 'meters'],
            'source' => in_array($model['sourceType'] ?? '', ['iguide-svg', 'iguide-vector-pdf', 'iguide-reviewed'], true)
                ? 'iGUIDE floor plan' : 'Floor plan',
            'defaultFloorId' => $model['defaultFloorId'] ?? null,
            'floors' => $model['floors'],
        ];
        $html = strtr($template, [
            '__PLAN_VIEWER_POLICY__' => e($this->resourcesPolicy([$scriptSource])),
            '__PLAN_VIEWER_SCRIPT__' => $script,
            '__PLAN_MODEL_JSON__' => json_encode($viewModel, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR),
        ]);

        return $this->response($html, [$scriptSource]);
    }

    public function response(string $html, array $scriptSources): Response
    {
        return response($html, 200, self::NO_STORE + [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => $this->resourcesPolicy($scriptSources)."; frame-ancestors 'self'; sandbox allow-scripts",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }

    private function resourcesPolicy(array $scriptSources): string
    {
        return implode('; ', [
            "default-src 'none'",
            'script-src '.implode(' ', $scriptSources),
            "style-src 'unsafe-inline'",
            'img-src data: blob:',
            'font-src data:',
            "base-uri 'none'",
            "form-action 'none'",
        ]);
    }
}
