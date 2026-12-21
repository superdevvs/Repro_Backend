<?php

use App\Http\Controllers\API\ListingStudioPaymentController;
use Illuminate\Support\Facades\Route;

// Required by the authenticated client group in api.php; existing verification remains in force.
Route::middleware(\App\Http\Middleware\EnsureListingStudioClient::class)->group(function () {
    Route::get('early-access', [ListingStudioPaymentController::class, 'offer']);
    Route::post('early-access/dismiss', [ListingStudioPaymentController::class, 'dismissOffer'])->middleware('throttle:20,1');
    Route::post('early-access/checkout', [ListingStudioPaymentController::class, 'subscribeEarly'])->middleware('throttle:20,1');
    Route::post('orders/{orderId}/checkout', [ListingStudioPaymentController::class, 'order'])->whereUuid('orderId')->middleware('throttle:20,1');
    Route::post('subscription-checkout', [ListingStudioPaymentController::class, 'subscription'])->middleware('throttle:20,1');
    Route::post('billing-portal', [ListingStudioPaymentController::class, 'portal'])->middleware('throttle:20,1');
});
