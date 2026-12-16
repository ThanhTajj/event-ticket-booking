<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\PaymentConflictException;
use App\Exceptions\PaymentUnavailableException;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function store(
        Request $request,
        string $booking,
        PaymentService $paymentService
    ): JsonResponse {
        $request->validate([
            'booking_id' => ['prohibited'],
            'amount' => ['prohibited'],
            'status' => ['prohibited'],
        ]);

        try {
            $payment = $paymentService->createOrGet($request->user(), $booking);
        } catch (PaymentConflictException $exception) {
            $status = $exception->errorCode === 'PAYMENT_BOOKING_NOT_FOUND' ? 404 : 409;

            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $status);
        } catch (PaymentUnavailableException $exception) {
            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], 503);
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment retrieved or created successfully.',
            'data' => [
                'payment' => PaymentResource::make($payment),
            ],
        ]);
    }

    public function bookingPayment(
        Request $request,
        string $booking,
        PaymentService $paymentService
    ): JsonResponse {
        $payment = $paymentService->latestVisibleForBooking($request->user(), $booking);

        abort_if($payment === null, 404);

        return $this->paymentResponse($payment);
    }

    public function show(
        Request $request,
        int $payment,
        PaymentService $paymentService
    ): JsonResponse {
        $paymentModel = $paymentService->findVisible($request->user(), $payment);

        abort_if($paymentModel === null, 404);

        return $this->paymentResponse($paymentModel);
    }

    private function paymentResponse(Payment $payment): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Payment retrieved successfully.',
            'data' => [
                'payment' => PaymentResource::make($payment),
            ],
        ]);
    }
}
