<?php

namespace App\Http\Resources;

use App\Models\CheckIn;
use App\Models\Ticket;

class CheckInResource
{
    public static function ticket(Ticket $ticket): array
    {
        $ticket->loadMissing([
            'checkIn.user',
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
            'check_in' => self::checkInData($ticket->checkIn),
        ];
    }

    public static function make(CheckIn $checkIn): array
    {
        $checkIn->loadMissing([
            'user',
            'ticket.booking.event',
            'ticket.bookingItem.ticketType',
        ]);

        return [
            'id' => $checkIn->id,
            'checked_in_at' => $checkIn->checked_in_at?->toISOString(),
            'checked_in_by' => [
                'id' => $checkIn->user->id,
                'name' => $checkIn->user->name,
            ],
            'ticket' => self::ticketWithoutCheckIn($checkIn->ticket),
        ];
    }

    private static function ticketWithoutCheckIn(Ticket $ticket): array
    {
        $data = self::ticket($ticket);
        unset($data['check_in']);

        return $data;
    }

    private static function checkInData(?CheckIn $checkIn): ?array
    {
        if ($checkIn === null) {
            return null;
        }

        return [
            'id' => $checkIn->id,
            'checked_in_at' => $checkIn->checked_in_at?->toISOString(),
            'checked_in_by' => [
                'id' => $checkIn->user->id,
                'name' => $checkIn->user->name,
            ],
        ];
    }
}
