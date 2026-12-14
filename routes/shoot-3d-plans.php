<?php

use App\Http\Controllers\API\ShootThreeDPlanController;
use Illuminate\Support\Facades\Route;

Route::get('/shoots/{shoot}/3d-plan', [ShootThreeDPlanController::class, 'show'])->middleware('throttle:120,1,staff-3d-plan');
Route::get('/shoots/{shoot}/3d-plan/preview', [ShootThreeDPlanController::class, 'preview'])
    ->middleware('throttle:30,1,staff-3d-plan-preview')->name('api.shoots.3d-plan.preview');
Route::post('/shoots/{shoot}/3d-plan/retry', [ShootThreeDPlanController::class, 'retry'])->middleware('throttle:20,1,staff-3d-plan-retry');
