<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminPaymentStatisticsRequest;
use App\Services\AdminPaymentStatisticsService;
use Illuminate\Http\JsonResponse;

class AdminPaymentStatisticsController extends Controller
{
    public function __invoke(
        AdminPaymentStatisticsRequest $request,
        AdminPaymentStatisticsService $statisticsService
    ): JsonResponse {
        $statistics = $statisticsService->getStatistics($request->resolvedFilters());

        return response()->json([
            'success' => true,
            'message' => 'Payment statistics retrieved successfully.',
            'data' => $statistics,
        ]);
    }
}
