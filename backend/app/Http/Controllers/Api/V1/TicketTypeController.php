<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTicketTypeRequest;
use App\Http\Requests\UpdateTicketTypeRequest;
use App\Http\Resources\TicketTypeResource;
use App\Models\Event;
use App\Models\TicketType;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TicketTypeController extends Controller
{
    public function index(Event $event): JsonResponse
    {
        $ticketTypes = $event->ticketTypes()
            ->orderBy('id')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Ticket types retrieved successfully.',
            'data' => [
                'ticket_types' => TicketTypeResource::collection($ticketTypes)->resolve(),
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
            $this->validateSaleWindow($validated['sale_start_at'] ?? null, $validated['sale_end_at'] ?? null);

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

            $saleStartAt = array_key_exists('sale_start_at', $validated)
                ? $validated['sale_start_at']
                : $ticketType->sale_start_at;
            $saleEndAt = array_key_exists('sale_end_at', $validated)
                ? $validated['sale_end_at']
                : $ticketType->sale_end_at;
            $this->validateSaleWindow($saleStartAt, $saleEndAt);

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

    private function validateSaleWindow(mixed $saleStartAt, mixed $saleEndAt): void
    {
        if (
            $saleStartAt !== null
            && $saleEndAt !== null
            && Carbon::parse($saleEndAt)->lessThanOrEqualTo(Carbon::parse($saleStartAt))
        ) {
            throw ValidationException::withMessages([
                'sale_end_at' => ['The sale end at must be after the sale start at.'],
            ]);
        }
    }
}
