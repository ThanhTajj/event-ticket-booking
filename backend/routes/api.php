<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\TicketTypeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::get('/events', [EventController::class, 'index']);
    Route::get('/events/{event:slug}', [EventController::class, 'show']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/bookings', [BookingController::class, 'index']);
        Route::get('/bookings/{booking}', [BookingController::class, 'show']);
        Route::post('/bookings', [BookingController::class, 'store']);
        Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel']);

        Route::middleware('admin')->prefix('admin')->group(function () {
            Route::get('/events', [EventController::class, 'adminIndex']);
            Route::get('/events/{event}', [EventController::class, 'adminShow']);
            Route::post('/events', [EventController::class, 'store']);
            Route::patch('/events/{event}', [EventController::class, 'update']);
            Route::post('/events/{event}/publish', [EventController::class, 'publish']);
            Route::post('/events/{event}/cancel', [EventController::class, 'cancel']);
            Route::post('/events/{event}/ticket-types', [TicketTypeController::class, 'store']);
            Route::get('/events/{event}/ticket-types', [TicketTypeController::class, 'index']);
            Route::patch('/ticket-types/{ticketType}', [TicketTypeController::class, 'update']);
            Route::delete('/ticket-types/{ticketType}', [TicketTypeController::class, 'destroy']);
        });
    });
});
