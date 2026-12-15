<?php

namespace App\Http\Resources;

use App\Models\Booking;

class BookingResource
{
    public static function summary(Booking $booking): array
    {
        $booking->loadMissing(['event', 'bookingItems.ticketType']);

        return [
            'id' => $booking->id,
            'code' => $booking->code,
            'event' => [
                'id' => $booking->event->id,
                'name' => $booking->event->name,
                'slug' => $booking->event->slug,
                'location' => $booking->event->location,
                'start_at' => $booking->event->start_at?->toISOString(),
                'end_at' => $booking->event->end_at?->toISOString(),
            ],
            'status' => $booking->status,
            'total_amount' => number_format((float) $booking->total_amount, 2, '.', ''),
            'expires_at' => $booking->expires_at?->toISOString(),
            'created_at' => $booking->created_at?->toISOString(),
            'booking_items' => $booking->bookingItems
                ->map(fn ($item): array => [
                    'ticket_type_id' => $item->ticket_type_id,
                    'ticket_type_name' => $item->ticketType->name,
                    'quantity' => $item->quantity,
                    'unit_price_snapshot' => number_format((float) $item->unit_price, 2, '.', ''),
                    'subtotal' => number_format((float) $item->subtotal, 2, '.', ''),
                ])
                ->sortBy('ticket_type_id')
                ->values()
                ->all(),
        ];
    }

    public static function detail(Booking $booking): array
    {
        $booking->loadMissing([
            'event',
            'bookingItems.ticketType',
            'payments',
            'statusHistories',
            'tickets',
        ]);

        return [
            'id' => $booking->id,
            'code' => $booking->code,
            'status' => $booking->status,
            'total_amount' => number_format((float) $booking->total_amount, 2, '.', ''),
            'event' => [
                'id' => $booking->event->id,
                'name' => $booking->event->name,
                'slug' => $booking->event->slug,
                'description' => $booking->event->description,
                'location' => $booking->event->location,
                'start_at' => $booking->event->start_at?->toISOString(),
                'end_at' => $booking->event->end_at?->toISOString(),
                'status' => $booking->event->status instanceof \BackedEnum
                    ? $booking->event->status->value
                    : (string) $booking->event->status,
            ],
            'booking_items' => $booking->bookingItems
                ->map(fn ($item): array => [
                    'id' => $item->id,
                    'ticket_type_id' => $item->ticket_type_id,
                    'ticket_type_name' => $item->ticketType->name,
                    'quantity' => $item->quantity,
                    'unit_price_snapshot' => number_format((float) $item->unit_price, 2, '.', ''),
                    'subtotal' => number_format((float) $item->subtotal, 2, '.', ''),
                ])
                ->sortBy('ticket_type_id')
                ->values()
                ->all(),
            'expires_at' => $booking->expires_at?->toISOString(),
            'confirmed_at' => $booking->confirmed_at?->toISOString(),
            'cancelled_at' => $booking->cancelled_at?->toISOString(),
            'created_at' => $booking->created_at?->toISOString(),
            'payments' => $booking->payments
                ->sortByDesc('created_at')
                ->values()
                ->map(fn ($payment): array => [
                    'id' => $payment->id,
                    'provider' => $payment->provider,
                    'amount' => number_format((float) $payment->amount, 2, '.', ''),
                    'status' => $payment->status,
                    'paid_at' => $payment->paid_at?->toISOString(),
                    'created_at' => $payment->created_at?->toISOString(),
                ])
                ->all(),
            'status_history' => $booking->statusHistories
                ->sortBy('created_at')
                ->values()
                ->map(fn ($history): array => [
                    'from_status' => $history->from_status,
                    'to_status' => $history->to_status,
                    'reason' => $history->reason,
                    'created_at' => $history->created_at?->toISOString(),
                ])
                ->all(),
            'tickets' => $booking->tickets
                ->sortBy('id')
                ->values()
                ->map(fn ($ticket): array => [
                    'id' => $ticket->id,
                    'booking_item_id' => $ticket->booking_item_id,
                    'ticket_code' => $ticket->ticket_code,
                    'status' => $ticket->status,
                    'issued_at' => $ticket->issued_at?->toISOString(),
                ])
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function make(Booking $booking): array
    {
        $booking->loadMissing('bookingItems.ticketType');

        return [
            'code' => $booking->code,
            'status' => $booking->status,
            'total_amount' => number_format((float) $booking->total_amount, 2, '.', ''),
            'expires_at' => $booking->expires_at?->toISOString(),
            'booking_items' => $booking->bookingItems
                ->map(fn ($item): array => [
                    'ticket_type_id' => $item->ticket_type_id,
                    'ticket_type_name' => $item->ticketType->name,
                    'quantity' => $item->quantity,
                    'unit_price_snapshot' => number_format((float) $item->unit_price, 2, '.', ''),
                    'unit_price' => number_format((float) $item->unit_price, 2, '.', ''),
                    'subtotal' => number_format((float) $item->subtotal, 2, '.', ''),
                ])
                ->sortBy('ticket_type_id')
                ->values()
                ->all(),
        ];
    }
}
