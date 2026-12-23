<?php

return [
    // First invoice only. Without an explicit Stripe coupon this campaign stays off.
    'early_access_coupon' => env('LISTING_STUDIO_EARLY_ACCESS_COUPON'),
    'subscription_receipts_enabled' => (bool) env('LISTING_STUDIO_SUBSCRIPTION_RECEIPTS_ENABLED', true),
    'delegated_enabled' => (bool) env('LISTING_STUDIO_DELEGATED_ENABLED', false),
    'subscription_controls_enabled' => (bool) env('LISTING_STUDIO_SUBSCRIPTION_CONTROLS_ENABLED', false),
    'billing_request_limit' => 20,
    'billing_email_daily_limit' => 3,
    'billing_email_cooldown_minutes' => 60,
    // Paid ordering is separate from both legacy requests and free trial admission.
    'paid_enabled' => (bool) env('LISTING_STUDIO_PAID_ENABLED', false),
    'paid_checkout_enabled' => (bool) env('LISTING_STUDIO_PAID_CHECKOUT_ENABLED', false),
    'human_revisions_enabled' => (bool) env('LISTING_STUDIO_HUMAN_REVISIONS_ENABLED', false),
    'ai_revisions_enabled' => (bool) env('LISTING_STUDIO_AI_REVISIONS_ENABLED', true),
    'max_active_sources_per_client' => 20,
    'max_unpaid_orders_per_client' => 20,
    // Eastern calendar dates. Both Listing Studio and the lightbox use this window.
    'holiday' => [
        'starts_on' => env('STUDIO_HOLIDAY_STARTS_ON', '2026-12-01'),
        'ends_on' => env('STUDIO_HOLIDAY_ENDS_ON', '2027-01-06'),
    ],
    'paid_services' => [
        'staging' => (bool) env('LISTING_STUDIO_PAID_STAGING_ENABLED', false),
        'decluttering' => (bool) env('LISTING_STUDIO_PAID_DECLUTTERING_ENABLED', false),
        'grass' => (bool) env('LISTING_STUDIO_PAID_GRASS_ENABLED', false),
        'twilight' => (bool) env('LISTING_STUDIO_PAID_TWILIGHT_ENABLED', false),
        'holiday' => (bool) env('LISTING_STUDIO_PAID_HOLIDAY_ENABLED', true),
        'video' => (bool) env('LISTING_STUDIO_PAID_VIDEO_ENABLED', false),
    ],
    'services' => [
        'staging' => ['name' => 'Virtual staging', 'ai_price_cents' => 1500, 'revision_price_cents' => 3000],
        'decluttering' => ['name' => 'Decluttering', 'ai_price_cents' => 1200, 'revision_price_cents' => 1500],
        'grass' => ['name' => 'Grass enhancement', 'ai_price_cents' => 700, 'revision_price_cents' => 1500],
        'twilight' => ['name' => 'Virtual twilight', 'ai_price_cents' => 1000, 'revision_price_cents' => 1500],
        'holiday' => ['name' => 'Christmas weather', 'ai_price_cents' => 1000, 'revision_price_cents' => 1500],
    ],
    // Studio Videos (AI Editing > Videos). Placeholder prices until the owner sets them: one charge per
    // Create video, captured only after the videos render. Branded + unbranded copies of one version
    // count once; AI clips already generated for this project are reused and not charged again.
    'video_pricing' => [
        'name' => 'Listing video',
        'base_cents' => (int) env('LISTING_STUDIO_VIDEO_BASE_CENTS', 1900),
        'extra_version_cents' => (int) env('LISTING_STUDIO_VIDEO_EXTRA_VERSION_CENTS', 900),
        'ai_clip_cents' => (int) env('LISTING_STUDIO_VIDEO_AI_CLIP_CENTS', 300),
        // Each photo a full-width reel extends above and below. 0 keeps it included in the base price.
        'extended_photo_cents' => (int) env('LISTING_STUDIO_VIDEO_EXTENDED_PHOTO_CENTS', 0),
    ],
    // Enable after the matching account, webhook subscriptions and queue are configured.
    'stripe_enabled' => (bool) env('LISTING_STUDIO_STRIPE_ENABLED', false),
    'stripe_secret_key' => env('LISTING_STUDIO_STRIPE_SECRET_KEY', env('STRIPE_SECRET_KEY')),
    'webhook_secret' => env('LISTING_STUDIO_STRIPE_WEBHOOK_SECRET'),
    'stripe_account_id' => env('LISTING_STUDIO_STRIPE_ACCOUNT_ID', 'acct_15OuBBLsiebrQZS4'),
    'stripe_mode' => env('LISTING_STUDIO_STRIPE_MODE', 'live'),
    'plans' => [
        'starter' => ['name' => 'Starter', 'live_price' => 'price_1UKekLLsiebrQZS44LVexrW5', 'test_price' => env('LISTING_STUDIO_STARTER_TEST_PRICE'), 'revision_discount_percent' => 0, 'monthly_credit_cents' => 6000, 'price_cents' => 4900, 'currency' => 'usd'],
        'pro' => ['name' => 'Pro', 'live_price' => 'price_1UKel0LsiebrQZS4jGdQ1odm', 'test_price' => env('LISTING_STUDIO_PRO_TEST_PRICE'), 'revision_discount_percent' => 20, 'monthly_credit_cents' => 13500, 'price_cents' => 9900, 'currency' => 'usd'],
        'studio' => ['name' => 'Studio', 'live_price' => 'price_1UKeliLsiebrQZS4kLxw418v', 'test_price' => env('LISTING_STUDIO_STUDIO_TEST_PRICE'), 'revision_discount_percent' => 30, 'monthly_credit_cents' => 37500, 'price_cents' => 24900, 'currency' => 'usd'],
    ],
];
