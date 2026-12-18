<?php

use App\Http\Controllers\Api\V1\AdminPaymentReviewController;
use App\Http\Controllers\Api\V1\AdminPaymentStatisticsController;
use App\Http\Controllers\Api\V1\AdminTicketController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\CheckInController;
use App\Http\Controllers\Api\V1\EventController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\SepayWebhookController;
use App\Http\Controllers\Api\V1\TicketController;
use App\Http\Controllers\Api\V1\TicketTypeController;
use App\Http\Middleware\AuthenticateSepayWebhook;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::get('/events', [EventController::class, 'index']);
    Route::get('/events/{event:slug}', [EventController::class, 'show']);
    Route::post('/webhooks/sepay', SepayWebhookController::class)
        ->middleware(AuthenticateSepayWebhook::class);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/bookings', [BookingController::class, 'index']);
        Route::get('/bookings/{booking}', [BookingController::class, 'show']);
        Route::post('/bookings', [BookingController::class, 'store']);
        Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel']);
        Route::post('/bookings/{booking}/payment', [PaymentController::class, 'store']);
        Route::get('/bookings/{booking}/payment', [PaymentController::class, 'bookingPayment']);
        Route::get('/payments/{payment}', [PaymentController::class, 'show']);
        Route::get('/tickets', [TicketController::class, 'index']);
        Route::get('/tickets/{ticket}', [TicketController::class, 'show']);

        Route::middleware('admin')->prefix('admin')->group(function () {
            Route::get('/payment-statistics', AdminPaymentStatisticsController::class);
            Route::get('/payment-reviews', [AdminPaymentReviewController::class, 'index']);
            Route::get('/payment-reviews/{booking}', [AdminPaymentReviewController::class, 'show']);
            Route::post('/payment-reviews/{booking}/confirm', [AdminPaymentReviewController::class, 'confirm']);
            Route::post('/payment-reviews/{booking}/reject', [AdminPaymentReviewController::class, 'reject']);
            Route::post('/payment-reviews/{booking}/complete-refund', [AdminPaymentReviewController::class, 'completeRefund']);
            Route::get('/tickets', [AdminTicketController::class, 'index']);
            Route::get('/tickets/{ticket}', [AdminTicketController::class, 'show']);
            Route::post('/check-ins/lookup', [CheckInController::class, 'lookup']);
            Route::post('/check-ins', [CheckInController::class, 'store']);
            Route::get('/check-ins', [CheckInController::class, 'index']);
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
