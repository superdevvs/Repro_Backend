<?php

return [
    'google_routes' => [
        'key' => env('GOOGLE_ROUTES_API_KEY'),
        'base_url' => 'https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix',
        'timeout_seconds' => 3,
        'limit_elements' => 10000,
        'rolling_days' => 31,
        'budget_usd' => 100,
        'cost_per_element_usd' => 0.01,
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'stripe' => [
        'secret_key' => env('STRIPE_SECRET_KEY'),
        'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Keep this stable across deploys; distinct applications sharing Stripe need distinct values.
        'app_instance' => env('STRIPE_APP_INSTANCE', 'reprodashboard-'.env('APP_ENV', 'production')),
        'currency' => env('STRIPE_CURRENCY', 'USD'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID', env('GOOGLE_CALENDAR_CLIENT_ID')),
        'client_secret' => env('GOOGLE_CLIENT_SECRET', env('GOOGLE_CALENDAR_CLIENT_SECRET')),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('GOOGLE_CALENDAR_REDIRECT_URI', env('APP_URL').'/api/google-calendar/callback')),
        'places_api_key' => env('GOOGLE_PLACES_API_KEY'),
        'maps_api_key' => env('GOOGLE_MAPS_API_KEY'),
        'calendar' => [
            'client_id' => env('GOOGLE_CALENDAR_CLIENT_ID', env('GOOGLE_CLIENT_ID')),
            'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET', env('GOOGLE_CLIENT_SECRET')),
            'redirect' => env('GOOGLE_CALENDAR_REDIRECT_URI', env('GOOGLE_REDIRECT_URI', env('APP_URL').'/api/google-calendar/callback')),
            'scope' => env('GOOGLE_CALENDAR_SCOPE', 'openid email https://www.googleapis.com/auth/calendar.events.owned'),
            'auth_url' => env('GOOGLE_CALENDAR_AUTH_URL', 'https://accounts.google.com/o/oauth2/v2/auth'),
            'token_url' => env('GOOGLE_CALENDAR_TOKEN_URL', 'https://oauth2.googleapis.com/token'),
            'userinfo_url' => env('GOOGLE_CALENDAR_USERINFO_URL', 'https://openidconnect.googleapis.com/v1/userinfo'),
            'base_url' => env('GOOGLE_CALENDAR_BASE_URL', 'https://www.googleapis.com/calendar/v3'),
            'default_calendar_id' => env('GOOGLE_CALENDAR_DEFAULT_CALENDAR_ID', 'primary'),
            'dashboard_url' => env('DASHBOARD_URL', 'https://reprodashboard.com'),
            'mirror_sync_status' => env('GOOGLE_CALENDAR_MIRROR_SYNC_STATUS', false),
        ],
        'upload_sources_google_drive_redirect' => env('GOOGLE_DRIVE_UPLOAD_REDIRECT_URI', env('APP_URL').'/api/upload-sources/google_drive/callback'),
        'upload_sources_google_photos_redirect' => env('GOOGLE_PHOTOS_UPLOAD_REDIRECT_URI', env('APP_URL').'/api/upload-sources/google_photos/callback'),
    ],

    'microsoft' => [
        'client_id' => env('MICROSOFT_CLIENT_ID'),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
        'redirect' => env('MICROSOFT_UPLOAD_REDIRECT_URI', env('APP_URL').'/api/upload-sources/onedrive/callback'),
    ],

    // LocationIQ (OSM-backed) for address autocomplete/geocoding
    'locationiq' => [
        'key' => env('LOCATIONIQ_API_KEY', 'pk.3a2d28377d12c16abd80db803710ff03'),
        'base_url' => env('LOCATIONIQ_BASE_URL', 'https://api.locationiq.com/v1'),
    ],

    // Geoapify for address autocomplete/geocoding
    'geoapify' => [
        'key' => env('GEOAPIFY_API_KEY', '26c00c91ab3744c5a6b89362001fe905'),
        'base_url' => env('GEOAPIFY_BASE_URL', 'https://api.geoapify.com/v1'),
    ],

    // Zillow / Bridge Data Output API
    'zillow' => [
        'client_id' => env('ZILLOW_CLIENT_ID', '5bOfqJUnM7v65ZflG5lF'),
        'client_secret' => env('ZILLOW_CLIENT_SECRET', 'lNU1jMbR8nssVbwZQPPAWN1z22Q0EN2aVG5sR3Zr'),
        'server_token' => env('ZILLOW_SERVER_TOKEN', '78c8cbd5fbbba256de6dc99f22e77d92'),
        'browser_token' => env('ZILLOW_BROWSER_TOKEN', '4f3d8422267deb1e05e83cc409b6bb61'),
        'base_url' => env('ZILLOW_BASE_URL', 'https://api.bridgedataoutput.com/api/v2'),
        'legacy_lookup_url' => env('ZILLOW_LEGACY_LOOKUP_URL', 'https://pro.reprophotos.com/get_zillow_info.php'),
    ],

    // Address provider selector
    'address' => [
        // Supported: google, locationiq, geoapify, zillow
        'provider' => env('ADDRESS_PROVIDER', 'google'),
    ],

    // Public Nominatim usage is limited to one request per second for the
    // entire application. Use a shared, atomic-lock-capable cache store in
    // multi-process deployments (database and Redis both qualify).
    'nominatim' => [
        'throttle_cache_store' => env('NOMINATIM_THROTTLE_CACHE_STORE'),
        'min_interval_milliseconds' => (int) env('NOMINATIM_MIN_INTERVAL_MS', 1000),
        'lock_seconds' => (int) env('NOMINATIM_LOCK_SECONDS', 20),
        'lock_wait_seconds' => (int) env('NOMINATIM_LOCK_WAIT_SECONDS', 15),
        'request_timeout_seconds' => (int) env('NOMINATIM_REQUEST_TIMEOUT_SECONDS', 10),
        'user_agent' => env('NOMINATIM_USER_AGENT', 'REPRO Dashboard App/1.0 (contact@reprophotos.com)'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
        'domain_verified' => env('RESEND_DOMAIN_VERIFIED', false),
        'webhook_secret' => env('RESEND_WEBHOOK_SECRET'),
    ],

    'ayrshare' => [
        'api_key' => env('AYRSHARE_API_KEY'),
        'base_url' => env('AYRSHARE_BASE_URL', 'https://app.ayrshare.com/api'),
    ],

    'post_for_me' => [
        'api_key' => env('POST_FOR_ME_API_KEY'),
        'upload_hosts' => array_filter(array_map('trim', explode(',', (string) env('POST_FOR_ME_UPLOAD_HOSTS', '')))),
        'media_hosts' => array_filter(array_map('trim', explode(',', (string) env('POST_FOR_ME_MEDIA_HOSTS', '')))),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o'),
        'email_model' => env('OPENAI_EMAIL_MODEL', 'gpt-6-astra'),
        'email_image_model' => env('OPENAI_EMAIL_IMAGE_MODEL', 'gpt-image-2.5-sunburst'),
    ],

    'cubicasa' => [
        'api_key' => env('CUBICASA_API_KEY'),
        'environment' => env('CUBICASA_ENVIRONMENT', 'staging'),
        'base_url' => env('CUBICASA_BASE_URL', env('CUBICASA_ENVIRONMENT', 'staging') === 'production'
            ? 'https://app.cubi.casa/api/integrate/v3'
            : 'https://qa-customers.cubi.casa/api/integrate/v3'),
        // Required on every order. Must name a user in our CubiCasa company
        // account — the shared ops mailbox photographers work out of.
        'owner_email' => env('CUBICASA_OWNER_EMAIL'),
        // Public URL CubiCasa should POST status events to. Defaults to {APP_URL}/cubicasa_webhook.php.
        'webhook_url' => env('CUBICASA_WEBHOOK_URL'),
        // Optional shared secret for webhook signature verification (header pinned at first delivery).
        'webhook_secret' => env('CUBICASA_WEBHOOK_SECRET'),
    ],

    'telnyx' => [
        // REST API bearer token (Telnyx Portal -> Keys & Credentials -> API Keys)
        'api_key' => env('TELNYX_API_KEY'),
        // Ed25519 base64 public key for webhook signature verification (Telnyx Portal -> Keys & Credentials -> Public Key)
        'public_key' => env('TELNYX_PUBLIC_KEY'),
        'messaging_profile_id' => env('TELNYX_MESSAGING_PROFILE_ID'),
        'from_number' => env('TELNYX_FROM_NUMBER'),
        // Optional default Telnyx phone_number id (UUID-like string from /v2/phone_numbers)
        'phone_number_id' => env('TELNYX_PHONE_NUMBER_ID'),
        'default_label' => env('TELNYX_DEFAULT_LABEL', 'Telnyx SMS'),
        'api_base' => rtrim(env('TELNYX_API_BASE', 'https://api.telnyx.com/v2'), '/'),
        'webhook_tolerance_seconds' => (int) env('TELNYX_WEBHOOK_TOLERANCE_SECONDS', 300),

        // AI SMS Agent (Phase B). All flags off-by-default; enable via env on rollout.
        // Ops outbound SMS pause (2026-09-30 storm). Prefer Cache::forever('ops.telnyx_sms_paused', true)
        // for immediate effect; env survives config:cache when read via this key.
        'sms_paused' => env('TELNYX_SMS_PAUSED', false),
        'ai_sms_enabled' => env('TELNYX_AI_SMS_ENABLED', false),
        'ai_takeover_pause_minutes' => (int) env('TELNYX_AI_TAKEOVER_PAUSE_MINUTES', 120),
        'ai_session_idle_ttl_minutes' => (int) env('TELNYX_AI_SESSION_IDLE_TTL_MINUTES', 1440),
        'ai_pending_action_ttl_minutes' => (int) env('TELNYX_AI_PENDING_ACTION_TTL_MINUTES', 10),
        'ai_max_segments' => (int) env('TELNYX_AI_SMS_MAX_SEGMENTS', 3),
        'ai_max_replies_per_hour' => (int) env('TELNYX_AI_SMS_MAX_REPLIES_PER_HOUR', 20),
        'ai_verification_ttl_minutes' => (int) env('TELNYX_AI_VERIFICATION_TTL_MINUTES', 10),
        'ai_static_replies' => [
            'stop' => env('TELNYX_AI_STATIC_STOP', "You're unsubscribed from RepRO SMS. Reply START to resume."),
            'start' => env('TELNYX_AI_STATIC_START', "You're resubscribed. Standard rates may apply."),
            'help' => env('TELNYX_AI_STATIC_HELP', 'RepRO support: contact@reprophotos.com. Reply STOP to opt out.'),
        ],
        'voice' => [
            'enabled' => env('TELNYX_VOICE_ENABLED', false),
            'browser_enabled' => env('TELNYX_WEBRTC_ENABLED', false),
            'credential_connection_id' => env('TELNYX_WEBRTC_CREDENTIAL_CONNECTION_ID'),
            'browser_session_ttl' => 3600,
            'assistant_id' => env('TELNYX_VOICE_ASSISTANT_ID'),
            'connection_id' => env('TELNYX_VOICE_CONNECTION_ID'),
            'webhook_url' => env('TELNYX_VOICE_WEBHOOK_URL'),
            // This enables consent-gated Call Control recording. The assistant's
            // own automatic recording remains disabled by the sync service.
            'recording_enabled' => env('TELNYX_VOICE_RECORDING_ENABLED', true),
            'support_handoff_number' => env('TELNYX_VOICE_SUPPORT_HANDOFF_NUMBER'),
            'allow_unverified_transfer' => env('TELNYX_VOICE_ALLOW_UNVERIFIED_TRANSFER', true),
            'disclosure_text' => env('TELNYX_VOICE_DISCLOSURE_TEXT', "Hi, this is Robbie, RePro's AI assistant. With your permission, this call can be recorded and transcribed to help manage your booking. Say yes to consent, no to continue without recording, or say human to reach a person."),
        ],
        'tool_bridge' => [
            'secret' => env('TELNYX_TOOL_BRIDGE_SECRET'),
            'base_url' => env('TELNYX_TOOL_BRIDGE_BASE_URL'),
            'tolerance_seconds' => (int) env('TELNYX_TOOL_BRIDGE_TOLERANCE_SECONDS', 300),
            'idempotency_ttl_seconds' => (int) env('TELNYX_TOOL_BRIDGE_IDEMPOTENCY_TTL', 86400),
            'debug_capture' => env('TELNYX_TOOL_BRIDGE_DEBUG_CAPTURE', false),
            'raw_capture_disk' => env('TELNYX_TOOL_BRIDGE_RAW_DISK', 'local'),
            'raw_capture_ttl_days' => (int) env('TELNYX_TOOL_BRIDGE_RAW_TTL_DAYS', 7),
        ],
        'assistant_sms' => [
            'enabled' => env('TELNYX_ASSISTANT_SMS_ENABLED', false),
            'assistant_id' => env('TELNYX_ASSISTANT_SMS_ID'),
        ],
        'webhook_events' => [
            'raw_retention_days' => (int) env('TELNYX_WEBHOOK_RAW_RETENTION_DAYS', 30),
        ],
        // While the app is in maintenance mode, save signed Telnyx texts to a
        // private spool and answer 200; telnyx:replay-spool replays them. Voice
        // and Vapi events are kept for telnyx:missed-calls only. Off by default.
        // See docs/sqlite-first/telnyx-receiver.md.
        'maintenance_capture' => [
            'enabled' => (bool) env('TELNYX_MAINTENANCE_CAPTURE_ENABLED', false),
            'spool_path' => env('TELNYX_MAINTENANCE_SPOOL_PATH', storage_path('app/telnyx-spool')),
            'max_body_bytes' => 1048576,
            // How long a replay waits for a capture that is still saving.
            'drain_wait_seconds' => 30,
            // The replay refuses to run under another group, so files it
            // creates stay writable by PHP-FPM. Empty turns the check off.
            'replay_group' => env('TELNYX_SPOOL_REPLAY_GROUP', 'www-data'),
            'keep_days' => (int) env('TELNYX_SPOOL_KEEP_DAYS', 14),
        ],
    ],

    // QA / test harness configuration
    'qa' => [
        // Outbound destination number used by QA/test scripts (e.g. the SMS check).
        // MUST be a valid, owned E.164 number. The documented default below uses the
        // reserved North American 555-01xx test range, which is safe for non-delivering
        // test runs; override per environment with QA_OUTBOUND_TEST_NUMBER as needed.
        'outbound_test_number' => env('QA_OUTBOUND_TEST_NUMBER', '+12025550100'),
    ],

    // Bright MLS Integration
    'bright_mls' => [
        'api_mode' => env('BRIGHT_MLS_API_MODE', 'new'),
        'environment' => env('BRIGHT_MLS_ENVIRONMENT', 'p1'),
        'api_url' => env('BRIGHT_MLS_API_URL', 'https://agl1paz1msaasservices.bright-solutions.co'),
        'import_url_base' => env('BRIGHT_MLS_IMPORT_URL_BASE', 'https://agl1paz1msaasservices.bright-solutions.co'),
        'api_user' => env('BRIGHT_MLS_API_USER'),
        'api_key' => env('BRIGHT_MLS_API_KEY'),
        'vendor_id' => env('BRIGHT_MLS_VENDOR_ID'),
        'vendor_name' => env('BRIGHT_MLS_VENDOR_NAME', 'R/E Pro Photos'),
        'default_doc_visibility' => env('BRIGHT_MLS_DEFAULT_DOC_VISIBILITY', 'private'),
        'enabled' => env('BRIGHT_MLS_ENABLED', true),
    ],

    // iGUIDE Integration
    'iguide' => [
        'api_username' => env('IGUIDE_API_USERNAME'),
        'api_password' => env('IGUIDE_API_PASSWORD'),
        'api_key' => env('IGUIDE_API_KEY'),
        'app_id' => env('IGUIDE_APP_ID'),
        'app_token' => env('IGUIDE_APP_TOKEN'),
        'base_url' => env('IGUIDE_API_URL', 'https://manage.youriguide.com/api/v1'),
        'legacy_base_url' => env('IGUIDE_LEGACY_API_URL', 'https://api.iguide.com'),
        'webhook_url' => env('IGUIDE_WEBHOOK_URL', env('APP_URL').'/iguide_webhook.php'),
        // Query token on the registered webhook URL. iGUIDE deliveries are unsigned
        // (User-Agent: iGUIDE-Event-Dispatcher); HMAC is unused because the portal
        // has no signing secret. Keep IGUIDE_WEBHOOK_SECRET empty in production.
        'webhook_token' => env('IGUIDE_WEBHOOK_TOKEN'),
        // Optional HMAC-SHA256 of the raw body (X-Iguide-Signature). Not sent by iGUIDE.
        'webhook_secret' => env('IGUIDE_WEBHOOK_SECRET'),
    ],

    // AI Photo Editing provider selector
    'ai_editing' => [
        'provider' => env('AI_EDITING_PROVIDER', 'autoenhance'),
    ],

    // Autoenhance AI Photo Editing Integration
    'autoenhance' => [
        'api_key' => env('AUTOENHANCE_API_KEY'),
        'base_url' => env('AUTOENHANCE_BASE_URL', 'https://api.autoenhance.ai'),
        'api_version' => env('AUTOENHANCE_API_VERSION', '2026-09-02'),
        'poll_timeout' => env('AUTOENHANCE_POLL_TIMEOUT', 900),
        'poll_interval' => env('AUTOENHANCE_POLL_INTERVAL', 5),
        'timeout' => env('AUTOENHANCE_TIMEOUT', 120),
        'retry_attempts' => env('AUTOENHANCE_RETRY_ATTEMPTS', 3),
        'dev_mode' => env('AUTOENHANCE_DEV_MODE', false),
        'webhook_secret' => env('AUTOENHANCE_WEBHOOK_SECRET'),
    ],

    // Higgsfield AI Video Generation Integration
    'higgsfield' => [
        'api_key' => env('HIGGSFIELD_API_KEY'),
        'api_secret' => env('HIGGSFIELD_API_SECRET'),
        'base_url' => env('HIGGSFIELD_BASE_URL', 'https://platform.higgsfield.ai'),
        'timeout' => env('HIGGSFIELD_TIMEOUT', 120),
        'retry_attempts' => env('HIGGSFIELD_RETRY_ATTEMPTS', 3),
        'video_model' => env('HIGGSFIELD_VIDEO_MODEL', 'kling-video/v2.1/pro/image-to-video'),
        'image_model' => env('HIGGSFIELD_IMAGE_MODEL', 'higgsfield-ai/soul/reference'),
    ],

    'topaz' => [
        'enabled' => env('MEDIA_ENHANCE_TOPAZ_ENABLED', false),
        'provider' => env('MEDIA_ENHANCE_TOPAZ_PROVIDER', 'fal'),
        'ffmpeg_path' => env('MEDIA_ENHANCE_FFMPEG_PATH'),
        'ffprobe_path' => env('MEDIA_ENHANCE_FFPROBE_PATH'),
        'higgsfield_workspace' => env('MEDIA_ENHANCE_HIGGSFIELD_WORKSPACE_ID'),
        'higgsfield_max_seconds' => (int) env('MEDIA_ENHANCE_HIGGSFIELD_MAX_SECONDS', 120),
        'higgsfield_concurrency' => (int) env('MEDIA_ENHANCE_HIGGSFIELD_CONCURRENCY', 1),
        'higgsfield_4k' => env('MEDIA_ENHANCE_HIGGSFIELD_4K', false),
        'higgsfield_upload_hosts' => ['upload.higgsfield.ai'],
        'higgsfield_result_hosts' => ['d8j0ntlcm91z4.cloudfront.net'],
    ],

    'fal' => [
        'key' => env('FAL_KEY'),
        'model' => env('FAL_MODEL', 'fal-ai/wan-pro/image-to-video'),
        'image_model' => env('FAL_IMAGE_MODEL', 'fal-ai/flux-kontext/dev'),
        'outpaint_model' => env('FAL_OUTPAINT_MODEL', 'fal-ai/flux-2-pro/outpaint'),
        'reel_font' => env('FAL_REEL_FONT'),
        'workspace_queue_connection' => env('STUDIO_QUEUE_CONNECTION', 'studio'),
        'walkthrough_model' => env('FAL_WALKTHROUGH_MODEL', 'fal-ai/kling-video/v2.5-turbo/pro/image-to-video'),
        'test_mode' => env('FAL_TEST_MODE', false),
        'connect_timeout' => env('FAL_CONNECT_TIMEOUT', 10),
        'http_timeout' => env('FAL_HTTP_TIMEOUT', 60),
        'upload_timeout' => env('FAL_UPLOAD_TIMEOUT', 120),
        'video_poll_interval' => env('FAL_VIDEO_POLL_INTERVAL', 5),
        'video_poll_timeout' => env('FAL_VIDEO_POLL_TIMEOUT', 900),
        'video_job_stale_after' => env('FAL_VIDEO_JOB_STALE_AFTER', 2100),
    ],

    // MyMarketingMatters (MMM) Punchout/SSO Integration
    'mmm' => [
        'enabled' => env('MMM_ENABLED', true),
        'duns' => env('MMM_DUNS'),
        'shared_secret' => env('MMM_SHARED_SECRET'),
        'user_agent' => env('MMM_USER_AGENT', 'REPro Photos'),
        'punchout_url' => env('MMM_PUNCHOUT_URL'),
        'template_external_number' => env('MMM_TEMPLATE_EXTERNAL_NUMBER'),
        'deployment_mode' => env('MMM_DEPLOYMENT_MODE', 'test'),
        'start_point' => env('MMM_START_POINT', 'category'),
        'to_identity' => env('MMM_TO_IDENTITY', ''),
        'sender_identity' => env('MMM_SENDER_IDENTITY', ''),
        'url_return' => env('MMM_URL_RETURN', env('APP_URL').'/api/integrations/mmm/return'),
        'return_redirect_url' => env('MMM_RETURN_REDIRECT_URL'),
        'timeout' => env('MMM_TIMEOUT', 20),
    ],

    // External Booking API (for Lovable / third-party sites)
    'external_booking' => [
        'api_key' => env('EXTERNAL_BOOKING_API_KEY'),
    ],

    'repro_dashboard' => [
        'api_key' => env('REPRO_DASHBOARD_API_KEY'),
    ],

    // Cakemail Email API Integration
    'cakemail' => [
        'username' => env('CAKEMAIL_USERNAME', 'contact@reprophotos.com'),
        'password' => env('CAKEMAIL_PASSWORD'),
        'sender_id' => env('CAKEMAIL_SENDER_ID'),
        'list_id' => env('CAKEMAIL_LIST_ID'),
        'base_url' => env('CAKEMAIL_BASE_URL'),
        'webhook_secret' => env('CAKEMAIL_WEBHOOK_SECRET'),
    ],

    'vapi' => [
        'api_key' => env('VAPI_API_KEY'),
        'api_base' => rtrim(env('VAPI_API_BASE', 'https://api.vapi.ai'), '/'),
        'assistant_id' => env('VAPI_ASSISTANT_ID'),
        'phone_number_id' => env('VAPI_PHONE_NUMBER_ID'),
        'server_secret' => env('VAPI_SERVER_SECRET'),
        'webhook_url' => env('VAPI_WEBHOOK_URL'),
    ],

    'voice' => [
        'provider' => strtolower((string) env('VOICE_PROVIDER', 'telnyx')),
        // Canary mode is fail-closed. Disable it only after the controlled rollout
        // has passed and the assistant version has been promoted deliberately.
        'canary_mode' => filter_var(env('VOICE_CANARY_MODE', true), FILTER_VALIDATE_BOOL),
        'canary_numbers' => array_values(array_filter(array_map(
            static fn ($number) => trim((string) $number),
            explode(',', (string) env('VOICE_CANARY_NUMBERS', '')),
        ))),
    ],

];
