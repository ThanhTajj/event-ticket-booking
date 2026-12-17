<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTicketTypeRequest;
use App\Http\Requests\UpdateTicketTypeRequest;
use App\Http\Resources\TicketTypeResource;
use App\Models\Event;
use App\Models\TicketType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TicketTypeController extends Controller
{
    public function index(Request $request, Event $event): JsonResponse
    {
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $ticketTypes = $event->ticketTypes()
            ->orderBy('id')
            ->paginate(
                (int) ($validated['per_page'] ?? 15),
                [
                    'id', 'event_id', 'name', 'description', 'price', 'total_quantity',
                    'reserved_quantity', 'sold_quantity', 'status',
                ],
                'page',
                (int) ($validated['page'] ?? 1)
            )
            ->appends($request->only(['per_page']));

        return response()->json([
            'success' => true,
            'message' => 'Ticket types retrieved successfully.',
            'data' => [
                'ticket_types' => TicketTypeResource::collection($ticketTypes->getCollection())->resolve(),
                'pagination' => $this->pagination($ticketTypes),
            ],
        ]);
    }

    public function store(StoreTicketTypeRequest $request, Event $event): JsonResponse
    {
        $validated = $request->validated();
        $status = $validated['status'] ?? null;
        unset($validated['status']);

        $ticketType = DB::transaction(function () use ($event, $validated, $status): TicketType {
            $lockedEvent = Event::query()->lockForUpdate()->findOrFail($event->id);
            $ticketType = $lockedEvent->ticketTypes()->create($validated);
            if ($status !== null) {
                $ticketType->status = $status;
                $ticketType->save();
            }

            return $ticketType;
        });

        return response()->json([
            'success' => true,
            'message' => 'Ticket type created successfully.',
            'data' => [
                'ticket_type' => (new TicketTypeResource($ticketType->refresh()))->resolve(),
            ],
        ], 201);
    }

    public function update(UpdateTicketTypeRequest $request, TicketType $ticketType): JsonResponse
    {
        $validated = $request->validated();
        $status = $validated['status'] ?? null;
        unset($validated['status']);

        $ticketType = DB::transaction(function () use ($ticketType, $validated, $status): TicketType {
            $ticketType = TicketType::query()->lockForUpdate()->findOrFail($ticketType->id);

            $totalQuantity = $validated['total_quantity'] ?? $ticketType->total_quantity;
            if ($totalQuantity < $ticketType->reserved_quantity + $ticketType->sold_quantity) {
                throw ValidationException::withMessages([
                    'total_quantity' => [
                        'The total quantity cannot be less than the reserved and sold quantity.',
                    ],
                ]);
            }

            $ticketType->fill($validated)->save();
            if ($status !== null) {
                $ticketType->status = $status;
                $ticketType->save();
            }

            return $ticketType->refresh();
        });

        return response()->json([
            'success' => true,
            'message' => 'Ticket type updated successfully.',
            'data' => [
                'ticket_type' => (new TicketTypeResource($ticketType))->resolve(),
            ],
        ]);
    }

    public function destroy(TicketType $ticketType): JsonResponse
    {
        $result = DB::transaction(function () use ($ticketType) {
            $ticketType = TicketType::query()->lockForUpdate()->findOrFail($ticketType->id);

            if ($ticketType->bookingItems()->exists()) {
                return response()->json([
                    'success' => false,
                    'code' => 'TICKET_TYPE_HAS_BOOKINGS',
                    'message' => 'Ticket types with bookings cannot be deleted.',
                ], 409);
            }

            $ticketType->delete();

            return $ticketType->id;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'success' => true,
            'message' => 'Ticket type deleted successfully.',
            'data' => [
                'ticket_type_id' => $result,
            ],
        ]);
    }
}
