<?php

$tools = [];
foreach ([
    'green-grass' => ['Green grass', 'fal'],
    'virtual-staging' => ['Virtual staging', 'virtualstagingai'],
    'twilight' => ['Twilight', 'fal'],
    'golden-hour' => ['Golden hour', 'fal'],
    'extend-vertically' => ['Extend vertically', 'fal'],
    'sky-replacement' => ['Sky replacement', 'autoenhance'],
    'declutter' => ['Declutter', 'fal'],
    'holiday' => ['Christmas weather', 'fal'],
] as $id => [$label, $provider]) {
    $prefix = 'LIGHTBOX_AI_'.strtoupper(str_replace('-', '_', $id));
    $tools[$id] = [
        'label' => $label,
        'provider' => $provider,
        'enabled' => (bool) env($prefix.'_ENABLED', true),
        'recipe_version' => match ($id) {
            'virtual-staging' => \App\Services\LightboxAi\StagingQualityReview::RECIPE,
            'declutter' => \App\Services\LightboxAi\EditRecipes::DECLUTTER,
            default => 'lightbox-v2',
        },
        'limits' => [
            'free' => (int) env($prefix.'_FREE_LIMIT', 3),
            'pro' => (int) env($prefix.'_PRO_LIMIT', 10),
            'studio' => (int) env($prefix.'_STUDIO_LIMIT', 10),
        ],
    ];
}

return [
    'enabled' => (bool) env('LIGHTBOX_AI_ENABLED', false),
    'composite_python' => env('LIGHTBOX_AI_COMPOSITE_PYTHON'),
    'sky_model_path' => env('LIGHTBOX_AI_SKY_MODEL_PATH', storage_path('app/private/lightbox-models/skyseg.onnx')),
    'tools' => $tools,
];
