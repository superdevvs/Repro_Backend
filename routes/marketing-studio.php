<?php

use App\Http\Controllers\API\MarketingStudioController;
use App\Http\Middleware\EnsureSocialStudioClient;
use Illuminate\Support\Facades\Route;

Route::prefix('marketing-studio/robbie')
    ->middleware(['auth:sanctum', EnsureSocialStudioClient::class, 'throttle:120,1,marketing-studio'])
    ->controller(MarketingStudioController::class)
    ->group(function () {
        Route::post('plan', 'plan')->middleware(['throttle:6,1,studio-plans', 'throttle:60,1440,studio-plans-daily']);
        Route::post('quote', 'quote');
        Route::post('save', 'save')->middleware('throttle:24,1,studio-saves');
        Route::get('projects', 'projects');
        Route::get('projects/{project}', 'show')->whereUuid('project');
    });
