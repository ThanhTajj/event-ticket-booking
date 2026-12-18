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

    /**
     * List genuinely issued (sold) tickets for admin management.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listSoldForAdmin(array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $keyword = isset($filters['keyword']) ? trim((string) $filters['keyword']) : '';
        $eventId = isset($filters['event_id']) ? (int) $filters['event_id'] : null;
        $ticketTypeId = isset($filters['ticket_type_id']) ? (int) $filters['ticket_type_id'] : null;
        $status = isset($filters['status']) ? (string) $filters['status'] : null;
        $checkInStatus = isset($filters['check_in_status']) ? (string) $filters['check_in_status'] : null;

        return $this->soldTicketsForAdminQuery()
            ->when($keyword !== '', function (Builder $query) use ($keyword): void {
                $like = "%{$keyword}%";

                $query->where(function (Builder $query) use ($like): void {
                    $query->where('ticket_code', 'like', $like)
                        ->orWhereHas('booking.user', function (Builder $userQuery) use ($like): void {
                            $userQuery->where('name', 'like', $like)
                                ->orWhere('email', 'like', $like);
                        });
                });
            })
            ->when($eventId !== null, function (Builder $query) use ($eventId): void {
                $query->whereHas('booking', function (Builder $bookingQuery) use ($eventId): void {
                    $bookingQuery->where('event_id', $eventId);
                });
            })
            ->when($ticketTypeId !== null, function (Builder $query) use ($ticketTypeId): void {
                $query->whereHas('bookingItem', function (Builder $itemQuery) use ($ticketTypeId): void {
                    $itemQuery->where('ticket_type_id', $ticketTypeId);
                });
            })
            ->when($status !== null && $status !== '', function (Builder $query) use ($status): void {
                $query->where('status', $status);
            })
            ->when($checkInStatus === 'CHECKED_IN', function (Builder $query): void {
                $query->whereHas('checkIn');
            })
            ->when($checkInStatus === 'NOT_CHECKED_IN', function (Builder $query): void {
                $query->whereDoesntHave('checkIn');
            })
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(
                $perPage,
                ['id', 'booking_id', 'booking_item_id', 'ticket_code', 'status', 'issued_at'],
                'page',
                $page
            );
    }

    /**
     * Find a single genuinely issued (sold) ticket for admin detail view.
     */
    public function findSoldForAdmin(int $ticketId): ?Ticket
    {
        return $this->soldTicketsForAdminQuery()
            ->with([
                'booking.payments:id,booking_id,transaction_code,provider,amount,status,paid_at,created_at',
            ])
            ->whereKey($ticketId)
            ->first();
    }

    private function soldTicketsForAdminQuery(): Builder
    {
        return Ticket::query()
            ->whereNotNull('issued_at')
            ->whereHas('booking', function (Builder $query): void {
                $query->where('status', BookingStatus::CONFIRMED->value);
            })
            ->with([
                'booking:id,user_id,event_id,code,status,total_amount,confirmed_at,created_at',
                'booking.user:id,name,email',
                'booking.event:id,name,slug,location,start_at,end_at',
                'bookingItem:id,booking_id,ticket_type_id',
                'bookingItem.ticketType:id,name,price',
                'checkIn:id,ticket_id,checked_in_by,checked_in_at',
                'checkIn.user:id,name',
            ]);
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
