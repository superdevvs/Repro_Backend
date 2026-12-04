<?php

return [
    // Listing Studio videos (photo-to-video editor and avatar templates). Off until rollout.
    'enabled' => (bool) env('STUDIO_VIDEOS_ENABLED', false),

    'limits' => [
        'variants' => 3,
        'clips' => 40,
        'clip_seconds' => ['min' => 1.5, 'max' => 15.0],
        'total_seconds' => ['min' => 5, 'max' => 180],
        'text_items' => 30,
        'text_chars' => 120,
        'motion_prompt_chars' => 300,
        'transition_seconds' => ['min' => 0.2, 'max' => 2.0],
    ],

    'formats' => ['landscape', 'portrait'],
    'branding' => ['unbranded', 'branded', 'both'],
    'resolutions' => ['720p', '1080p', '4K'],

    // Finishing is rendered by the shared composition engine; ids must match the frontend compositions.
    'transitions' => ['cut', 'dissolve', 'dip-black', 'dip-white', 'slide', 'push', 'zoom-through', 'whip-pan', 'light-leak', 'speed-ramp'],
    'text_styles' => ['kinetic-rise', 'mask-reveal', 'serif-fade', 'typewriter', 'lower-third', 'price-pop', 'address-pin', 'stat-row', 'listing-intro', 'brand-outro'],
    'text_positions' => ['top', 'center', 'bottom', 'lower-left', 'lower-right'],
];
