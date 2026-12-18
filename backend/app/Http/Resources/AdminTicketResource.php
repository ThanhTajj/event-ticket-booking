<?php

namespace App\Http\Resources;

use App\Enums\PaymentStatus;
use App\Models\CheckIn;
use App\Models\Payment;
use App\Models\Ticket;

class AdminTicketResource
{
    /**
     * @return array<string, mixed>
     */
    public static function summary(Ticket $ticket): array
    {
        $ticket->loadMissing([
            'booking.user',
            'booking.event',
            'bookingItem.ticketType',
            'checkIn.user',
        ]);

        return self::base($ticket);
    }

    /**
     * @return array<string, mixed>
     */
    public static function detail(Ticket $ticket): array
    {
        $ticket->loadMissing([
            'booking.user',
            'booking.event',
            'booking.payments',
            'bookingItem.ticketType',
            'checkIn.user',
        ]);

        $checkInData = self::checkInData($ticket->checkIn);

        return [
            ...self::base($ticket),
            'qr_payload' => $ticket->ticket_code,
            'booking' => [
                'id' => $ticket->booking->id,
                'code' => $ticket->booking->code,
                'status' => $ticket->booking->status,
                'total_amount' => number_format((float) $ticket->booking->total_amount, 2, '.', ''),
                'confirmed_at' => $ticket->booking->confirmed_at?->toISOString(),
                'created_at' => $ticket->booking->created_at?->toISOString(),
            ],
            'payment' => self::paymentData($ticket),
            'check_in_history' => $checkInData !== null ? [$checkInData] : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function base(Ticket $ticket): array
    {
        $checkInData = self::checkInData($ticket->checkIn);

        return [
            'id' => $ticket->id,
            'ticket_code' => $ticket->ticket_code,
            'status' => $ticket->status,
            'issued_at' => $ticket->issued_at?->toISOString(),
            'is_checked_in' => $checkInData !== null,
            'check_in' => $checkInData,
            'owner' => [
                'id' => $ticket->booking->user->id,
                'name' => $ticket->booking->user->name,
                'email' => $ticket->booking->user->email,
            ],
            'booking' => [
                'code' => $ticket->booking->code,
                'status' => $ticket->booking->status,
            ],
            'ticket_type' => [
                'id' => $ticket->bookingItem->ticket_type_id,
                'name' => $ticket->bookingItem->ticketType->name,
                'price' => number_format((float) $ticket->bookingItem->ticketType->price, 2, '.', ''),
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

    /**
     * @return array<string, mixed>|null
     */
    private static function checkInData(?CheckIn $checkIn): ?array
    {
        if ($checkIn === null) {
            return null;
        }

        return [
            'id' => $checkIn->id,
            'checked_in_at' => $checkIn->checked_in_at?->toISOString(),
            'checked_in_by' => $checkIn->user ? [
                'id' => $checkIn->user->id,
                'name' => $checkIn->user->name,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function paymentData(Ticket $ticket): ?array
    {
        $payments = $ticket->booking->payments;

        if ($payments->isEmpty()) {
            return null;
        }

        /** @var Payment|null $payment */
        $payment = $payments
            ->sortByDesc(function (Payment $item): array {
                $status = $item->status instanceof \BackedEnum
                    ? $item->status->value
                    : (string) $item->status;

                return [
                    $status === PaymentStatus::SUCCEEDED->value ? 1 : 0,
                    $item->paid_at?->getTimestamp() ?? 0,
                    $item->id,
                ];
            })
            ->first();

        if ($payment === null) {
            return null;
        }

        return [
            'id' => $payment->id,
            'payment_code' => $payment->transaction_code,
            'provider' => $payment->provider,
            'amount' => number_format((float) $payment->amount, 2, '.', ''),
            'status' => $payment->status instanceof \BackedEnum
                ? $payment->status->value
                : (string) $payment->status,
            'paid_at' => $payment->paid_at?->toISOString(),
            'created_at' => $payment->created_at?->toISOString(),
        ];
    }
}
