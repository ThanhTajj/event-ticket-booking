<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminTicketIndexRequest;
use App\Http\Resources\AdminTicketResource;
use App\Models\Ticket;
use App\Services\TicketService;
use Illuminate\Http\JsonResponse;

class AdminTicketController extends Controller
{
    public function index(AdminTicketIndexRequest $request, TicketService $ticketService): JsonResponse
    {
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);
        $page = (int) ($validated['page'] ?? 1);

        $tickets = $ticketService
            ->listSoldForAdmin($validated, $perPage, $page)
            ->appends($request->only([
                'keyword',
                'event_id',
                'ticket_type_id',
                'status',
                'check_in_status',
                'per_page',
            ]));

        return response()->json([
            'success' => true,
            'message' => 'Sold tickets retrieved successfully.',
            'data' => [
                'tickets' => $tickets->getCollection()
                    ->map(fn (Ticket $ticket): array => AdminTicketResource::summary($ticket))
                    ->values(),
                'pagination' => $this->pagination($tickets),
            ],
        ]);
    }

    public function show(string $ticket, TicketService $ticketService): JsonResponse
    {
        $ticketId = filter_var($ticket, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        abort_if($ticketId === false, 404);

        $ticketModel = $ticketService->findSoldForAdmin((int) $ticketId);

        abort_if($ticketModel === null, 404);

        return response()->json([
            'success' => true,
            'message' => 'Sold ticket retrieved successfully.',
            'data' => [
                'ticket' => AdminTicketResource::detail($ticketModel),
            ],
        ]);
    }
}
