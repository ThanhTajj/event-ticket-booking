<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BookingConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminPaymentReviewIndexRequest;
use App\Http\Requests\CompleteManualRefundRequest;
use App\Http\Requests\RejectPaymentReviewRequest;
use App\Http\Resources\AdminPaymentReviewResource;
use App\Models\Booking;
use App\Services\AdminPaymentReviewService;
use Illuminate\Http\JsonResponse;

class AdminPaymentReviewController extends Controller
{
    public function index(
        AdminPaymentReviewIndexRequest $request,
        AdminPaymentReviewService $paymentReviewService
    ): JsonResponse {
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $page = (int) ($validated['page'] ?? 1);

        $bookings = $paymentReviewService
            ->list($validated, $perPage, $page)
            ->appends($request->only([
                'keyword',
                'from',
                'to',
                'payment_status',
                'booking_status',
                'event_id',
                'timezone',
                'per_page',
            ]));

        return response()->json([
            'success' => true,
            'message' => 'Payment reviews retrieved successfully.',
            'data' => [
                'payment_reviews' => $bookings->getCollection()
                    ->map(fn (Booking $booking): array => AdminPaymentReviewResource::summary($booking))
                    ->values(),
                'pagination' => $this->pagination($bookings),
            ],
        ]);
    }

    public function show(
        string $booking,
        AdminPaymentReviewService $paymentReviewService
    ): JsonResponse {
        $bookingModel = $paymentReviewService->findForDetail($booking);

        abort_if($bookingModel === null, 404);

        $eligibility = $paymentReviewService->evaluateConfirmationEligibility($bookingModel);

        return response()->json([
            'success' => true,
            'message' => 'Payment review retrieved successfully.',
            'data' => [
                'payment_review' => AdminPaymentReviewResource::detail($bookingModel, $eligibility),
            ],
        ]);
    }

    public function confirm(
        string $booking,
        AdminPaymentReviewService $paymentReviewService
    ): JsonResponse {
        try {
            $confirmed = $paymentReviewService->confirm(request()->user(), $booking);
        } catch (BookingConflictException $exception) {
            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->errorCode === 'FORBIDDEN' ? 403 : 409);
        }

        abort_if($confirmed === null, 404);

        $eligibility = $paymentReviewService->evaluateConfirmationEligibility($confirmed);

        return response()->json([
            'success' => true,
            'message' => 'Booking confirmed and tickets issued successfully.',
            'data' => [
                'payment_review' => AdminPaymentReviewResource::detail($confirmed, $eligibility),
            ],
        ]);
    }

    public function reject(
        RejectPaymentReviewRequest $request,
        string $booking,
        AdminPaymentReviewService $paymentReviewService
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $rejected = $paymentReviewService->reject(
                $request->user(),
                $booking,
                (string) $validated['reason']
            );
        } catch (BookingConflictException $exception) {
            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->errorCode === 'FORBIDDEN' ? 403 : 409);
        }

        abort_if($rejected === null, 404);

        $eligibility = $paymentReviewService->evaluateConfirmationEligibility($rejected);

        return response()->json([
            'success' => true,
            'message' => 'Booking rejected and marked for manual refund.',
            'data' => [
                'payment_review' => AdminPaymentReviewResource::detail($rejected, $eligibility),
            ],
        ]);
    }

    public function completeRefund(
        CompleteManualRefundRequest $request,
        string $booking,
        AdminPaymentReviewService $paymentReviewService
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $refunded = $paymentReviewService->completeRefund(
                $request->user(),
                $booking,
                $validated['refund_reference'] ?? null,
                $validated['refund_note'] ?? null
            );
        } catch (BookingConflictException $exception) {
            return response()->json([
                'success' => false,
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
            ], $exception->errorCode === 'FORBIDDEN' ? 403 : 409);
        }

        abort_if($refunded === null, 404);

        $eligibility = $paymentReviewService->evaluateConfirmationEligibility($refunded);

        return response()->json([
            'success' => true,
            'message' => 'Manual refund marked as completed.',
            'data' => [
                'payment_review' => AdminPaymentReviewResource::detail($refunded, $eligibility),
            ],
        ]);
    }
}
