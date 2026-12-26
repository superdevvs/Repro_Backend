<?php

use App\Http\Controllers\API\MarketingSeasonController;
use App\Http\Controllers\API\MarketingStudioController;
use App\Http\Controllers\API\MarketingStudioMediaController;
use App\Http\Controllers\API\StudioVideoInterestController;
use App\Http\Middleware\EnsureMarketingStudioAccount;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', EnsureMarketingStudioAccount::class.':staff', 'throttle:30,1,marketing-season'])
    ->group(function () {
        Route::get('marketing-studio/holiday', [MarketingSeasonController::class, 'show']);
        Route::put('marketing-studio/holiday', [MarketingSeasonController::class, 'update']);
    });

Route::get('marketing-studio/media', MarketingStudioMediaController::class)
    ->middleware(['auth:sanctum', EnsureMarketingStudioAccount::class, 'throttle:90,1,marketing-media']);

Route::get('marketing-studio/insights', [MarketingStudioController::class, 'insights'])
    ->middleware(['auth:sanctum', EnsureMarketingStudioAccount::class.':staff', 'throttle:30,1,marketing-insights']);

Route::prefix('marketing-studio/video-interest')->middleware('auth:sanctum')
    ->controller(StudioVideoInterestController::class)->group(function () {
        Route::get('/', 'show')->middleware('throttle:90,1,video-interest-read');
        Route::post('/', 'store')->middleware('throttle:6,1,video-interest-signup');
        Route::get('insights', 'insights')->middleware([EnsureMarketingStudioAccount::class.':staff', 'throttle:30,1,video-interest-insights']);
    });

Route::get('marketing-studio/listing-for-photo/{listingShootId}/{listingFileId}', [MarketingStudioController::class, 'listingForPhoto'])
    ->whereNumber('listingShootId')->whereNumber('listingFileId')
    ->middleware(['auth:sanctum', EnsureMarketingStudioAccount::class.':staff', 'throttle:60,1,marketing-photo']);

Route::prefix('marketing-studio/robbie')
    ->middleware(['auth:sanctum', EnsureMarketingStudioAccount::class, 'throttle:120,1,marketing-studio'])
    ->controller(MarketingStudioController::class)
    ->group(function () {
        Route::post('plan', 'plan')->middleware(['throttle:6,1,studio-plans', 'throttle:60,1440,studio-plans-daily']);
        Route::post('quote', 'quote');
        Route::post('save', 'save')->middleware('throttle:24,1,studio-saves');
        Route::get('projects', 'projects');
        Route::get('projects/{project}', 'show')->whereUuid('project');
    });
