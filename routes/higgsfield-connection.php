<?php

use App\Http\Controllers\API\HiggsfieldConnectionController as Connection;
use Illuminate\Support\Facades\Route;

Route::prefix('integrations/higgsfield')->group(function () {
    Route::get('oauth/client-metadata.json', [Connection::class, 'metadata']);
    Route::get('oauth/callback', [Connection::class, 'callback'])->middleware('throttle:60,1');

    Route::middleware(['auth:sanctum', 'role:admin,superadmin'])->group(function () {
        Route::get('status', [Connection::class, 'status']);
        Route::post('connect', [Connection::class, 'connect'])->middleware('throttle:12,1');
        Route::delete('connection', [Connection::class, 'disconnect'])->middleware('throttle:12,1');
    });
});
