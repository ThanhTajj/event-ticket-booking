<?php

namespace App\Http\Resources;

use App\Models\Ticket;

class TicketResource
{
    public static function make(Ticket $ticket): array
    {
        $ticket->loadMissing([
            'booking.event',
            'bookingItem.ticketType',
        ]);

        return [
            'id' => $ticket->id,
            'ticket_code' => $ticket->ticket_code,
            'status' => $ticket->status,
            'issued_at' => $ticket->issued_at?->toISOString(),
            'booking' => [
                'code' => $ticket->booking->code,
                'status' => $ticket->booking->status,
            ],
            'ticket_type' => [
                'id' => $ticket->bookingItem->ticket_type_id,
                'name' => $ticket->bookingItem->ticketType->name,
            ],
            'event' => [
                'id' => $ticket->booking->event->id,
                'name' => $ticket->booking->event->name,
                'slug' => $ticket->booking->event->slug,
                'location' => $ticket->booking->event->location,
                'start_at' => $ticket->booking->event->start_at?->toISOString(),
                'end_at' => $ticket->booking->event->end_at?->toISOString(),
            ],
        ];
    }
}
