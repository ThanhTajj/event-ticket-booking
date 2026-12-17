<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class TicketService
{
    public function listForUser(User $user, int $perPage, int $page): LengthAwarePaginator
    {
        return $this->withDisplayRelations(
            Ticket::query()
                ->whereHas('booking', function (Builder $query) use ($user): void {
                    $query
                        ->where('user_id', $user->id)
                        ->where('status', BookingStatus::CONFIRMED->value);
                })
                ->orderByDesc('issued_at')
                ->orderByDesc('id')
        )
            ->paginate(
                $perPage,
                ['id', 'booking_id', 'booking_item_id', 'ticket_code', 'status', 'issued_at'],
                'page',
                $page
            );
    }

    public function findVisible(User $user, int $ticketId): ?Ticket
    {
        return $this->withDisplayRelations(
            Ticket::query()
                ->whereKey($ticketId)
                ->whereHas('booking', function (Builder $query) use ($user): void {
                    $query->where('status', BookingStatus::CONFIRMED->value);

                    if (! $user->isAdmin()) {
                        $query->where('user_id', $user->id);
                    }
                })
        )->first();
    }

    private function withDisplayRelations(Builder $query): Builder
    {
        return $query->with([
            'booking:id,user_id,event_id,code,status',
            'booking.event:id,name,slug,location,start_at,end_at',
            'bookingItem:id,booking_id,ticket_type_id',
            'bookingItem.ticketType:id,name',
        ]);
    }
}
