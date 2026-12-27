<?php

use App\Http\Controllers\API\SocialStudioController;
use App\Http\Middleware\EnsureMarketingStudioAccount;
use Illuminate\Support\Facades\Route;

Route::prefix('social-studio')->middleware(['auth:sanctum', EnsureMarketingStudioAccount::class, 'throttle:240,1,social-api'])->group(function () {
    Route::controller(SocialStudioController::class)->group(function () {
        Route::get('likes', 'likes');
        Route::put('likes/{templateId}', 'setLike')->middleware('throttle:90,1,social-likes');
        Route::get('listings', 'listings');
        Route::get('listings/{id}', 'listing')->where('id', 'l[A-Za-z0-9_-]{43}');
        Route::get('assets/{id}', 'asset')->where('id', '[A-Za-z0-9_-]{36,64}');
        Route::post('assets', 'upload')->middleware('throttle:40,1,social-uploads');
        Route::get('designs', 'designs');
        Route::get('designs/{id}', 'design')->whereUuid('id');
        Route::post('designs', 'save');
        Route::put('designs/{id}', 'save')->whereUuid('id');
        Route::get('channels', 'channels');
        Route::get('posts', 'posts');
        Route::get('approvals/{key}', 'approval')->whereUuid('key');
        Route::get('posts/{id}', 'details')->whereUuid('id');
        Route::post('posts', 'schedule')->middleware('throttle:20,1,social-posts');
        Route::post('posts/{id}/cancel', 'cancel')->whereUuid('id');
        Route::post('posts/{id}/complete', 'complete')->whereUuid('id');
        Route::get('automation', 'automation');
        Route::put('automation', 'configure');
    });
    require __DIR__.'/social-providers.php';
});
