<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\EventStatus;
use App\Exceptions\CheckInException;
use App\Models\CheckIn;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class CheckInService
{
    public function lookup(string $ticketCode): Ticket
    {
        $ticket = $this->ticketQuery()->where('ticket_code', $ticketCode)->first();

        if ($ticket === null) {
            throw new CheckInException(
                'TICKET_NOT_FOUND',
                404,
                'The ticket was not found.'
            );
        }

        return $ticket;
    }

    public function checkIn(User $admin, string $ticketCode): CheckIn
    {
        if (! $admin->isAdmin()) {
            throw new CheckInException(
                'FORBIDDEN',
                403,
                'You are not allowed to check in tickets.'
            );
        }

        return DB::transaction(function () use ($admin, $ticketCode): CheckIn {
            /** @var Ticket|null $ticket */
            $ticket = Ticket::query()
                ->where('ticket_code', $ticketCode)
                ->lockForUpdate()
                ->first();

            if ($ticket === null) {
                throw new CheckInException(
                    'TICKET_NOT_FOUND',
                    404,
                    'The ticket was not found.'
                );
            }

            if ($ticket->status === 'USED' || $ticket->checkIn()->exists()) {
                throw new CheckInException(
                    'TICKET_ALREADY_USED',
                    409,
                    'The ticket has already been checked in.'
                );
            }

            if ($ticket->status !== 'VALID') {
                throw new CheckInException(
                    'TICKET_NOT_VALID',
                    409,
                    'The ticket is not valid for check-in.'
                );
            }

            $booking = $ticket->booking()
                ->with('event:id,name,slug,location,start_at,end_at,status')
                ->first();

            if (
                $booking === null
                || $booking->status !== BookingStatus::CONFIRMED->value
                || $booking->event === null
                || $booking->event->status !== EventStatus::PUBLISHED
            ) {
                throw new CheckInException(
                    'TICKET_NOT_VALID',
                    409,
                    'The ticket booking is not valid for check-in.'
                );
            }

            $event = $booking->event;
            $now = now()->utc();

            if ($now->lt($event->start_at)) {
                throw new CheckInException(
                    'EVENT_NOT_STARTED',
                    409,
                    'The event has not started yet.'
                );
            }

            if ($now->gt($event->end_at)) {
                throw new CheckInException(
                    'EVENT_ALREADY_ENDED',
                    409,
                    'The event has already ended.'
                );
            }

            $ticket->forceFill(['status' => 'USED'])->save();

            return $ticket->checkIn()->forceCreate([
                'checked_in_by' => $admin->id,
                'checked_in_at' => $now,
            ]);
        }, 3);
    }

    public function history(int $perPage, int $page): LengthAwarePaginator
    {
        return CheckIn::query()
            ->with([
                'user:id,name',
                'ticket:id,ticket_code,status,issued_at,booking_id,booking_item_id',
                'ticket.checkIn:id,ticket_id,checked_in_by,checked_in_at',
                'ticket.checkIn.user:id,name',
                'ticket.booking:id,code,status,event_id',
                'ticket.booking.event:id,name,slug,location,start_at,end_at',
                'ticket.bookingItem:id,ticket_type_id',
                'ticket.bookingItem.ticketType:id,name',
            ])
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function loadResult(CheckIn $checkIn): CheckIn
    {
        return $checkIn->loadMissing([
            'user:id,name',
            'ticket:id,ticket_code,status,issued_at,booking_id,booking_item_id',
            'ticket.checkIn:id,ticket_id,checked_in_by,checked_in_at',
            'ticket.checkIn.user:id,name',
            'ticket.booking:id,code,status,event_id',
            'ticket.booking.event:id,name,slug,location,start_at,end_at',
            'ticket.bookingItem:id,ticket_type_id',
            'ticket.bookingItem.ticketType:id,name',
        ]);
    }

    private function ticketQuery()
    {
        return Ticket::query()
            ->with([
                'checkIn:id,ticket_id,checked_in_by,checked_in_at',
                'checkIn.user:id,name',
                'booking:id,code,status,event_id',
                'booking.event:id,name,slug,location,start_at,end_at',
                'bookingItem:id,ticket_type_id',
                'bookingItem.ticketType:id,name',
            ]);
    }
}
