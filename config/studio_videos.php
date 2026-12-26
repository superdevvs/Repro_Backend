<?php

return [
    // Listing Studio videos (photo-to-video editor and avatar templates). Off until rollout.
    'enabled' => (bool) env('STUDIO_VIDEOS_ENABLED', false),

    // Paid clip generation and server rendering. Separate switch: stays off until video pricing exists.
    'generation_enabled' => (bool) env('STUDIO_VIDEOS_GENERATION_ENABLED', false),

    // Consent can be collected now. Switch on delivery only after both benefits are supported.
    'launch_offer' => [
        'email_enabled' => (bool) env('STUDIO_VIDEO_OFFER_EMAIL_ENABLED', false),
        'bonus_grants_ready' => false,
        'annual_billing_ready' => false,
        'monthly' => ['starter' => 20, 'pro' => 30, 'studio' => 50],
        'annual' => 100,
    ],

    // fal models: image-to-video (with optional tail frame) and the image edit that makes reveal frames.
    'clip_model' => env('STUDIO_VIDEOS_CLIP_MODEL', 'fal-ai/kling-video/v2.5-turbo/pro/image-to-video'),
    'frame_model' => env('STUDIO_VIDEOS_FRAME_MODEL', 'fal-ai/nano-banana/edit'),
    'clip_seconds' => 5,

    // Full-width reel frames: each extended photo is checked, made again when wrong, then cut to the frame instead.
    'fit' => [
        'attempts' => (int) env('STUDIO_VIDEOS_FIT_ATTEMPTS', 3),
        // Largest average brightness difference (0 to 255) between the photo and its place in the extended frame.
        // On 16 real test frames the good ones scored 2 to 12 and the wrong ones 17 to 38.
        'max_difference' => (float) env('STUDIO_VIDEOS_FIT_MAX_DIFFERENCE', 14),
        // A small vision review for invented objects and seams; needs the OpenAI key.
        'review' => (bool) env('STUDIO_VIDEOS_FIT_REVIEW', true),
        'review_model' => env('STUDIO_VIDEOS_FIT_REVIEW_MODEL', 'gpt-6.1-terra'),
    ],

    // Output files (private) and the Remotion renderer: frontend scripts/studio-video/render.mjs with
    // the bundle from `npm run studio-video:bundle`, deployed together so preview and render match.
    'disk' => 'studio_videos',

    // Additional kill switch for single-take Reel orders. Existing access and checkout gates still apply.
    'continuous_reels' => (bool) env('STUDIO_CONTINUOUS_REELS_ENABLED', true),
    'reel_previews' => storage_path('app/private/studio/reel-previews'),
    'render' => [
        'node' => env('STUDIO_VIDEOS_NODE', 'node'),
        'script' => env('STUDIO_VIDEOS_RENDER_SCRIPT'),
        'bundle' => env('STUDIO_VIDEOS_BUNDLE'),
        'concurrency' => env('STUDIO_VIDEOS_RENDER_CONCURRENCY'),
        'timeout' => (int) env('STUDIO_VIDEOS_RENDER_TIMEOUT', 1500),
    ],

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
