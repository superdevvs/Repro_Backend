<?php

return [
    'dispatch_enabled' => env('SOCIAL_STUDIO_DISPATCH_ENABLED', false) === true,
    'direct_channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('SOCIAL_STUDIO_DIRECT_CHANNELS', ''))))),
    'client_storage_bytes' => (int) env('SOCIAL_STUDIO_CLIENT_STORAGE_BYTES', 2 * 1024 * 1024 * 1024),
];
