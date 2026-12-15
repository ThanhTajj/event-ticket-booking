<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BookingConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Services\BookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BookingController extends Controller
{
    public function index(Request $request, BookingService $bookingService): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['prohibited'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $bookings = $bookingService->listForUser(
            $request->user(),
            (int) ($validated['per_page'] ?? 15),
            (int) ($validated['page'] ?? 1)
        );

        return response()->json([
            'success' => true,
            'message' => 'Bookings retrieved successfully.',
            'data' => [
                'bookings' => $bookings->getCollection()
                    ->map(fn (Booking $booking): array => BookingResource::summary($booking))
                    ->values(),
                'pagination' => [
                    'current_page' => $bookings->currentPage(),
                    'last_page' => $bookings->lastPage(),
                    'per_page' => $bookings->perPage(),
                    'total' => $bookings->total(),
                ],
            ],
        ]);
    }

    public function show(Request $request, string $booking, BookingService $bookingService): JsonResponse
    {
        $bookingModel = $bookingService->findVisible($request->user(), $booking);

        abort_if($bookingModel === null, 404);

        return response()->json([
            'success' => true,
            'message' => 'Booking retrieved successfully.',
            'data' => [
                'booking' => BookingResource::detail($bookingModel),
            ],
        ]);
    }

    public function store(StoreBookingRequest $request, BookingService $bookingService): JsonResponse
    {
        $idempotencyKey = $request->header('Idempotency-Key');

        if (! is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['The Idempotency-Key header is required.'],
            ]);
        }

        $idempotencyKey = trim($idempotencyKey);

        if (strlen($idempotencyKey) > 255) {
            throw ValidationException::withMessages([
                'Idempotency-Key' => ['The Idempotency-Key header may not be greater than 255 characters.'],
            ]);
        }

        $validated = $request->validated();

        try {
            $response = $bookingService->create(
                $request->user(),
                [
                    'event_id' => (int) $validated['event_id'],
                    'items' => $validated['items'],
                ],
                $idempotencyKey
            );
        } catch (BookingConflictException $exception) {
            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => $response['reused']
                ? 'Existing booking returned successfully.'
                : 'Booking created successfully.',
            'data' => [
                'booking' => $response['booking'],
            ],
        ], $response['reused'] ? 200 : 201);
    }

    public function cancel(Request $request, string $booking, BookingService $bookingService): JsonResponse
    {
        $request->validate([
            'user_id' => ['prohibited'],
        ]);

        try {
            $cancelled = $bookingService->cancel($request->user(), $booking);
        } catch (BookingConflictException $exception) {
            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], 409);
        }

        abort_if($cancelled === null, 404);

        return response()->json([
            'success' => true,
            'message' => 'Booking cancelled successfully.',
            'data' => [
                'booking' => BookingResource::detail($cancelled),
            ],
        ]);
    }
}
