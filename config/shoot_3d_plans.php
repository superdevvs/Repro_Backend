<?php

return [
    'enabled' => (bool) env('SHOOT_3D_PLANS_ENABLED', false),
    'shoot_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('SHOOT_3D_PLAN_SHOOT_IDS', ''))))),
    'queue' => 'floorplan-3d',
    'python' => env('SHOOT_3D_PLANS_PYTHON', '/usr/bin/python3'),
    'sandbox' => '/usr/bin/bwrap',
    'timeout_seconds' => 120,
    'max_source_bytes' => 12 * 1024 * 1024,
    'max_artifact_bytes' => 4 * 1024 * 1024,
];
