<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use RuntimeException;

class TicketService
{
    /**
     * Issue tickets once for an already-locked confirmed booking inside a DB transaction.
     *
     * @param  EloquentCollection<int, BookingItem>|null  $items
     * @return EloquentCollection<int, Ticket>
     */
    public function issueForBooking(
        Booking $booking,
        ?EloquentCollection $items = null,
        ?Carbon $issuedAt = null
    ): EloquentCollection {
        if (Ticket::query()->where('booking_id', $booking->id)->lockForUpdate()->exists()) {
            throw new RuntimeException('Tickets have already been issued for this booking.');
        }

        $issuedAt ??= now()->utc();
        $items ??= $booking->bookingItems()
            ->orderBy('id')
            ->get(['id', 'booking_id', 'ticket_type_id', 'quantity']);

        $issued = new EloquentCollection;

        foreach ($items as $item) {
            for ($ticket = 0; $ticket < (int) $item->quantity; $ticket++) {
                $issued->push($item->tickets()->forceCreate([
                    'booking_id' => $booking->id,
                    'ticket_code' => 'TK-'.strtoupper(bin2hex(random_bytes(16))),
                    'status' => 'VALID',
                    'issued_at' => $issuedAt,
                ]));
            }
        }

        return $issued;
    }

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
