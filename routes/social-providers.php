<?php

use App\Http\Controllers\API\SocialProviderController;
use Illuminate\Support\Facades\Route;

// Included only inside the authenticated Marketing Studio account group.
Route::prefix('accounts')->controller(SocialProviderController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('link', 'link')->middleware('throttle:5,1,social-links');
    Route::post('refresh', 'refresh')->middleware('throttle:10,1,social-refresh');
    Route::post('{id}/disconnect', 'disconnect')->whereUuid('id')->middleware('throttle:5,1,social-links');
});
