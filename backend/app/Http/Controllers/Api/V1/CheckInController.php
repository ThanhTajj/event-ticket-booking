<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\CheckInException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CheckInTicketRequest;
use App\Http\Resources\CheckInResource;
use App\Models\CheckIn;
use App\Services\CheckInService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckInController extends Controller
{
    public function lookup(
        CheckInTicketRequest $request,
        CheckInService $checkInService
    ): JsonResponse {
        try {
            $ticket = $checkInService->lookup($request->string('ticket_code')->toString());
        } catch (CheckInException $exception) {
            return $this->error($exception);
        }

        return response()->json([
            'success' => true,
            'message' => 'Ticket retrieved successfully.',
            'data' => [
                'ticket' => CheckInResource::ticket($ticket),
            ],
        ]);
    }

    public function store(
        CheckInTicketRequest $request,
        CheckInService $checkInService
    ): JsonResponse {
        try {
            $checkIn = $checkInService->checkIn(
                $request->user(),
                $request->string('ticket_code')->toString()
            );
        } catch (CheckInException $exception) {
            return $this->error($exception);
        }

        return response()->json([
            'success' => true,
            'message' => 'Ticket checked in successfully.',
            'data' => [
                'check_in' => CheckInResource::make(
                    $checkInService->loadResult($checkIn)
                ),
            ],
        ], 201);
    }

    public function index(Request $request, CheckInService $checkInService): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['prohibited'],
            'event_id' => ['prohibited'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $checkIns = $checkInService->history(
            (int) ($validated['per_page'] ?? 15),
            (int) ($validated['page'] ?? 1)
        );

        return response()->json([
            'success' => true,
            'message' => 'Check-ins retrieved successfully.',
            'data' => [
                'check_ins' => $checkIns->getCollection()
                    ->map(fn (CheckIn $checkIn): array => CheckInResource::make($checkIn))
                    ->values(),
                'pagination' => [
                    'current_page' => $checkIns->currentPage(),
                    'last_page' => $checkIns->lastPage(),
                    'per_page' => $checkIns->perPage(),
                    'total' => $checkIns->total(),
                ],
            ],
        ]);
    }

    private function error(CheckInException $exception): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $exception->errorCode,
            'message' => $exception->getMessage(),
        ], $exception->statusCode);
    }
}
