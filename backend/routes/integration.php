<?php

use App\Http\Controllers\Integration\BookingController;
use App\Http\Controllers\Integration\ConnectionController;
use App\Http\Controllers\Integration\EventController;
use App\Http\Controllers\Integration\ProviderController;
use App\Http\Controllers\Integration\TokenController;
use App\Http\Middleware\Integration\IntegrationAuth as Auth;
use App\Http\Middleware\Integration\IntegrationIdempotency as Idempotent;
use Illuminate\Support\Facades\Route;

/*
| /integration/v1: the one contract every hospital deployment uses to reach the central platform (documentation/INTEGRATION_API.md).
| Registered only where the central role runs. Publication, booking and payment endpoints arrive in later delivery phases.
| Each route lists its middleware in order: authentication and scope first (it supplies the connection), then the idempotency check.
*/
Route::prefix('v1')->group(function () {
    Route::post('oauth/token', [TokenController::class, 'token']);

    Route::get('connection', [ConnectionController::class, 'show'])->middleware(Auth::class);
    Route::get('events', [EventController::class, 'index'])->middleware(Auth::class.':events:read');

    Route::post('heartbeat', [ConnectionController::class, 'heartbeat'])->middleware([Auth::class.':health:write', Idempotent::class]);
    Route::post('events/ack', [EventController::class, 'ack'])->middleware([Auth::class.':events:read', Idempotent::class]);
    Route::post('credentials/rotate', [ConnectionController::class, 'rotate'])->middleware([Auth::class.':credentials:rotate', Idempotent::class]);
    Route::post('credentials/{key_id}/retire', [ConnectionController::class, 'retire'])->middleware([Auth::class.':credentials:rotate', Idempotent::class]);

    // Bookings (delivery phase 4)
    Route::get('bookings/{booking_id}', [BookingController::class, 'show'])->middleware(Auth::class.':bookings:read');
    Route::post('bookings/{booking_id}/decision', [BookingController::class, 'decision'])->middleware([Auth::class.':bookings:write', Idempotent::class]);
    Route::post('bookings/{booking_id}/status', [BookingController::class, 'status'])->middleware([Auth::class.':bookings:write', Idempotent::class]);

    // Payment status and visitor notices (recorded and shown on the visitor's status page; nothing is collected or sent from here)
    Route::post('payments/status', [BookingController::class, 'payment'])->middleware([Auth::class.':payments:write', Idempotent::class]);
    Route::post('notifications', [BookingController::class, 'notify'])->middleware([Auth::class.':notifications:write', Idempotent::class]);

    // Publication (delivery phase 3)
    Route::put('provider/profiles/{external_id}', [ProviderController::class, 'putProfile'])->middleware([Auth::class.':profile:write', Idempotent::class]);
    Route::delete('provider/profiles/{external_id}', [ProviderController::class, 'deleteProfile'])->middleware([Auth::class.':profile:write', Idempotent::class]);
    Route::put('provider/items/{kind}/{external_id}', [ProviderController::class, 'putItem'])->middleware([Auth::class.':catalogue:write', Idempotent::class]);
    Route::delete('provider/items/{kind}/{external_id}', [ProviderController::class, 'deleteItem'])->middleware([Auth::class.':catalogue:write', Idempotent::class]);
    Route::post('provider/items:batch', [ProviderController::class, 'batch'])->middleware([Auth::class.':catalogue:write', Idempotent::class]);
    Route::put('provider/availability', [ProviderController::class, 'availability'])->middleware([Auth::class.':availability:write', Idempotent::class]);
});
