<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TicketResource;
use App\Models\Ticket;
use App\Services\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TicketController extends Controller
{
    public function index(Request $request, TicketService $ticketService): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['prohibited'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $tickets = $ticketService->listForUser(
            $request->user(),
            (int) ($validated['per_page'] ?? 15),
            (int) ($validated['page'] ?? 1)
        );

        return response()->json([
            'success' => true,
            'message' => 'Tickets retrieved successfully.',
            'data' => [
                'tickets' => $tickets->getCollection()
                    ->map(fn (Ticket $ticket): array => TicketResource::make($ticket))
                    ->values(),
                'pagination' => [
                    'current_page' => $tickets->currentPage(),
                    'last_page' => $tickets->lastPage(),
                    'per_page' => $tickets->perPage(),
                    'total' => $tickets->total(),
                ],
            ],
        ]);
    }

    public function show(
        Request $request,
        string $ticket,
        TicketService $ticketService
    ): JsonResponse {
        $ticketId = filter_var($ticket, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        abort_if($ticketId === false, 404);

        $ticketModel = $ticketService->findVisible($request->user(), (int) $ticketId);

        abort_if($ticketModel === null, 404);

        return response()->json([
            'success' => true,
            'message' => 'Ticket retrieved successfully.',
            'data' => [
                'ticket' => TicketResource::make($ticketModel),
            ],
        ]);
    }
}
