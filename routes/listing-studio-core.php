<?php

use App\Http\Controllers\API\ListingStudioClientController;
use App\Http\Controllers\API\LightboxGenerationGrantController;
use App\Http\Middleware\EnsureListingStudioClient;
use App\Http\Middleware\ValidateListingStudioBridge;
use Illuminate\Support\Facades\Route;

// The existing website bridge can read this catalog but cannot create paid orders.
Route::get('external/listing-studio/catalog', [ListingStudioClientController::class, 'catalog'])
    ->middleware([ValidateListingStudioBridge::class, 'throttle:120,1'])->name('listing-studio.catalog.external');

Route::middleware(['auth:sanctum', EnsureListingStudioClient::class, 'throttle:60,1'])
    ->prefix('listing-studio/client')->group(function () {
        Route::get('catalog', [ListingStudioClientController::class, 'catalog'])->name('listing-studio.client.catalog');
        Route::get('account', [ListingStudioClientController::class, 'account'])->name('listing-studio.client.account');
        Route::get('transactions', [ListingStudioClientController::class, 'transactions'])->name('listing-studio.client.transactions');
        Route::get('orders', [ListingStudioClientController::class, 'index'])->name('listing-studio.client.orders.index');
        Route::get('orders/{orderId}', [ListingStudioClientController::class, 'show'])->whereUuid('orderId')->name('listing-studio.client.orders.show');
        Route::post('quotes', [ListingStudioClientController::class, 'quote'])->middleware('throttle:30,1');
        Route::post('orders', [ListingStudioClientController::class, 'store'])->middleware('throttle:20,1');
        Route::post('orders/{orderId}/cancel', [ListingStudioClientController::class, 'cancel'])->whereUuid('orderId');
        Route::post('orders/{orderId}/ai-revisions', [ListingStudioClientController::class, 'aiRevision'])->whereUuid('orderId')->middleware('throttle:10,1');
        require __DIR__.'/listing-studio-payments.php';
    });

require __DIR__.'/listing-studio-delegated.php';

Route::get('marketing-studio/generation-credits', [LightboxGenerationGrantController::class, 'mine'])
    ->middleware(['auth:sanctum', \App\Http\Middleware\EnsureMarketingStudioAccount::class, 'throttle:60,1']);

Route::middleware(['auth:sanctum', 'role:superadmin,admin', 'throttle:60,1'])
    ->prefix('admin/robbie-settings/listing-studio/credit-accounts')->controller(LightboxGenerationGrantController::class)->group(function () {
        Route::get('/', 'search');
        Route::get('{account}', 'show')->whereNumber('account');
        Route::post('{account}/top-ups', 'store')->whereNumber('account');
    });
