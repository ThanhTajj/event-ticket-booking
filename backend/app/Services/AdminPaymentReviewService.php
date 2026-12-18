<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\EventStatus;
use App\Enums\PaymentStatus;
use App\Enums\TicketTypeStatus;
use App\Exceptions\BookingConflictException;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminPaymentReviewService
{
    public function __construct(
        private readonly TicketService $ticketService
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function list(array $filters, int $perPage, int $page): LengthAwarePaginator
    {
        $keyword = isset($filters['keyword']) ? trim((string) $filters['keyword']) : '';
        $eventId = isset($filters['event_id']) && $filters['event_id'] !== '' ? (int) $filters['event_id'] : null;
        $paymentStatus = isset($filters['payment_status']) && $filters['payment_status'] !== ''
            ? (string) $filters['payment_status']
            : null;
        $bookingStatus = isset($filters['booking_status']) && $filters['booking_status'] !== ''
            ? (string) $filters['booking_status']
            : null;
        $timezone = isset($filters['timezone']) && is_string($filters['timezone']) && trim($filters['timezone']) !== ''
            ? trim($filters['timezone'])
            : (string) config('app.timezone', 'UTC');
        if (! in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException('Múi giờ không hợp lệ.');
        }
        $from = $this->parseDateBoundary($filters['from'] ?? null, false, $timezone);
        $to = $this->parseDateBoundary($filters['to'] ?? null, true, $timezone);

        return Booking::query()
            ->where(function (Builder $scopeQuery): void {
                $this->applyPaymentReviewScope($scopeQuery);
            })
            ->with([
                'user:id,name,email',
                'event:id,name,slug,location,start_at,end_at,status',
                'bookingItems:id,booking_id,ticket_type_id,quantity,unit_price,subtotal',
                'bookingItems.ticketType:id,event_id,name,status,price,total_quantity,reserved_quantity,sold_quantity',
                'payments:id,booking_id,transaction_code,transfer_content,provider,provider_transaction_id,provider_gateway,provider_transaction_date,provider_reference_code,provider_payload,bank_code,amount,status,paid_at,expires_at,created_at,refund_reason,refund_requested_by,refund_requested_at,refunded_by,refunded_at,refund_reference,refund_note',
                'statusHistories:id,booking_id,actor_id,from_status,to_status,reason,created_at',
                'statusHistories.actor:id,name',
            ])
            ->when($keyword !== '', function (Builder $query) use ($keyword): void {
                $like = "%{$keyword}%";

                $query->where(function (Builder $query) use ($like): void {
                    $query->where('code', 'like', $like)
                        ->orWhereHas('user', function (Builder $userQuery) use ($like): void {
                            $userQuery->where('name', 'like', $like)
                                ->orWhere('email', 'like', $like);
                        });
                });
            })
            ->when($eventId !== null, function (Builder $query) use ($eventId): void {
                $query->where('event_id', $eventId);
            })
            ->when($paymentStatus !== null, function (Builder $query) use ($paymentStatus): void {
                $query->whereHas('payments', function (Builder $paymentQuery) use ($paymentStatus): void {
                    $paymentQuery->where('status', $paymentStatus);
                });
            })
            ->when($bookingStatus !== null, function (Builder $query) use ($bookingStatus): void {
                $query->where('status', $bookingStatus);
            })
            ->when($from !== null || $to !== null, function (Builder $query) use ($from, $to): void {
                $query->where(function (Builder $dateQuery) use ($from, $to): void {
                    $dateQuery->whereHas('payments', function (Builder $paymentQuery) use ($from, $to): void {
                        if ($from !== null) {
                            $paymentQuery->where('paid_at', '>=', $from);
                        }
                        if ($to !== null) {
                            $paymentQuery->where('paid_at', '<=', $to);
                        }
                    })->orWhere(function (Builder $fallbackQuery) use ($from, $to): void {
                        $fallbackQuery->whereDoesntHave('payments', fn (Builder $q) => $q->whereNotNull('paid_at'));
                        if ($from !== null) {
                            $fallbackQuery->where('created_at', '>=', $from);
                        }
                        if ($to !== null) {
                            $fallbackQuery->where('created_at', '<=', $to);
                        }
                    });
                });
            })
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [BookingStatus::PAYMENT_REVIEW->value])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function findForDetail(string $identifier): ?Booking
    {
        $booking = $this->findByIdentifierQuery($identifier)
            ->where(function (Builder $query): void {
                $this->applyPaymentReviewScope($query);
            })
            ->first();

        if ($booking === null) {
            return null;
        }

        return $this->loadDetailRelations($booking);
    }

    /**
     * Evaluate whether a booking is currently eligible for confirmation (informational preview).
     *
     * @return array{can_confirm: bool, reasons: array<int, string>, inventory_check: array<string, mixed>}
     */
    public function evaluateConfirmationEligibility(Booking $booking, ?Carbon $now = null): array
    {
        $now ??= now()->utc();
        $booking->loadMissing([
            'event',
            'bookingItems.ticketType',
            'payments',
            'tickets',
        ]);

        $reasons = [];

        if ($booking->status !== BookingStatus::PAYMENT_REVIEW->value) {
            $reasons[] = 'BOOKING_NOT_IN_PAYMENT_REVIEW';
        }

        if ($booking->confirmed_at !== null || $booking->tickets->isNotEmpty()) {
            $reasons[] = 'BOOKING_ALREADY_CONFIRMED';
        }

        $succeededPayment = $this->findSucceededPayment($booking->payments, (int) $booking->id);
        if ($succeededPayment === null) {
            $reasons[] = 'PAYMENT_NOT_SUCCEEDED';
        } elseif (! $this->amountsMatch($booking, $succeededPayment)) {
            $reasons[] = 'PAYMENT_AMOUNT_MISMATCH';
        }

        $event = $booking->event;
        if (
            $event === null
            || $event->status !== EventStatus::PUBLISHED
            || $event->end_at === null
            || $event->end_at->lte($now)
        ) {
            $reasons[] = 'EVENT_NOT_ELIGIBLE';
        }

        $items = $booking->bookingItems->sortBy('ticket_type_id')->values();
        if ($items->isEmpty()) {
            $reasons[] = 'BOOKING_ITEMS_MISSING';
        }

        $aggregatedQuantities = [];
        foreach ($items as $item) {
            $ticketTypeId = (int) $item->ticket_type_id;
            $aggregatedQuantities[$ticketTypeId] = ($aggregatedQuantities[$ticketTypeId] ?? 0) + (int) $item->quantity;
        }

        $itemChecks = [];
        $allSufficient = true;
        $hasInactiveTicketType = false;

        foreach ($items as $item) {
            $ticketType = $item->ticketType;
            $requiredTotal = $aggregatedQuantities[(int) $item->ticket_type_id] ?? (int) $item->quantity;
            $available = $ticketType
                ? max(0, (int) $ticketType->total_quantity - (int) $ticketType->reserved_quantity - (int) $ticketType->sold_quantity)
                : 0;

            $typeEligible = $ticketType !== null
                && (int) $ticketType->event_id === (int) $booking->event_id
                && $ticketType->status === TicketTypeStatus::ACTIVE;

            if (! $typeEligible) {
                $hasInactiveTicketType = true;
            }

            $isSufficient = $typeEligible && $available >= $requiredTotal;
            if (! $isSufficient && $typeEligible) {
                $allSufficient = false;
            }

            $itemChecks[] = [
                'booking_item_id' => $item->id,
                'ticket_type_id' => $item->ticket_type_id,
                'ticket_type_name' => $ticketType?->name ?? '—',
                'required_quantity' => (int) $item->quantity,
                'available_quantity' => $available,
                'is_sufficient' => $isSufficient,
            ];
        }

        if ($hasInactiveTicketType) {
            $reasons[] = 'TICKET_TYPE_UNAVAILABLE';
        }

        if (! $allSufficient) {
            $reasons[] = 'INSUFFICIENT_INVENTORY';
        }

        $reasons = array_values(array_unique($reasons));

        return [
            'can_confirm' => $reasons === [],
            'reasons' => $reasons,
            'inventory_check' => [
                'all_sufficient' => $allSufficient && ! $hasInactiveTicketType && $items->isNotEmpty(),
                'items' => $itemChecks,
            ],
        ];
    }

    public function confirm(User $admin, string $identifier): ?Booking
    {
        if (! $admin->isAdmin()) {
            throw new BookingConflictException('FORBIDDEN', 'Only admins can confirm payment reviews.');
        }

        $confirmed = DB::transaction(function () use ($admin, $identifier): ?Booking {
            /** @var Booking|null $booking */
            $booking = $this->findByIdentifierQuery($identifier)
                ->lockForUpdate()
                ->first();

            if ($booking === null) {
                return null;
            }

            if ($booking->status !== BookingStatus::PAYMENT_REVIEW->value) {
                throw new BookingConflictException(
                    'BOOKING_NOT_IN_PAYMENT_REVIEW',
                    'Only bookings in PAYMENT_REVIEW status can be confirmed.'
                );
            }

            if (
                $booking->confirmed_at !== null
                || Ticket::query()->where('booking_id', $booking->id)->lockForUpdate()->exists()
            ) {
                throw new BookingConflictException(
                    'BOOKING_ALREADY_CONFIRMED',
                    'This booking has already been confirmed or already has issued tickets.'
                );
            }

            $payments = $booking->payments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $payment = $this->findSucceededPayment($payments, (int) $booking->id);
            if ($payment === null) {
                throw new BookingConflictException(
                    'PAYMENT_NOT_SUCCEEDED',
                    'Cannot confirm booking because payment is not in SUCCEEDED status.'
                );
            }

            if (! $this->amountsMatch($booking, $payment)) {
                throw new BookingConflictException(
                    'PAYMENT_AMOUNT_MISMATCH',
                    'The payment amount does not match the booking total amount.'
                );
            }

            $now = now()->utc();

            /** @var Event|null $event */
            $event = Event::query()
                ->lockForUpdate()
                ->find($booking->event_id);

            if (
                $event === null
                || $event->status !== EventStatus::PUBLISHED
                || $event->end_at === null
                || $event->end_at->lte($now)
            ) {
                throw new BookingConflictException(
                    'EVENT_NOT_ELIGIBLE',
                    'The event is no longer active or has already ended.'
                );
            }

            /** @var EloquentCollection<int, BookingItem> $items */
            $items = $booking->bookingItems()
                ->orderBy('id')
                ->get(['id', 'booking_id', 'ticket_type_id', 'quantity']);

            if ($items->isEmpty()) {
                throw new BookingConflictException(
                    'BOOKING_ITEMS_MISSING',
                    'The booking has no ticket items to issue.'
                );
            }

            $quantitiesByTicketType = [];
            foreach ($items as $item) {
                $ticketTypeId = (int) $item->ticket_type_id;
                $quantitiesByTicketType[$ticketTypeId] =
                    ($quantitiesByTicketType[$ticketTypeId] ?? 0) + (int) $item->quantity;
            }
            ksort($quantitiesByTicketType);

            $ticketTypes = TicketType::query()
                ->whereIn('id', array_keys($quantitiesByTicketType))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($quantitiesByTicketType as $ticketTypeId => $quantity) {
                /** @var TicketType|null $ticketType */
                $ticketType = $ticketTypes->get($ticketTypeId);

                if (
                    $ticketType === null
                    || (int) $ticketType->event_id !== (int) $booking->event_id
                    || $ticketType->status !== TicketTypeStatus::ACTIVE
                ) {
                    throw new BookingConflictException(
                        'TICKET_TYPE_UNAVAILABLE',
                        'One or more ticket types are no longer available for confirmation.'
                    );
                }

                $available = (int) $ticketType->total_quantity
                    - (int) $ticketType->reserved_quantity
                    - (int) $ticketType->sold_quantity;

                if ($available < $quantity) {
                    throw new BookingConflictException(
                        'INSUFFICIENT_INVENTORY',
                        "Not enough remaining tickets for \"{$ticketType->name}\". Please reject and process a manual refund instead."
                    );
                }
            }

            // Expired booking reservations were already released; increment sold_quantity only.
            foreach ($quantitiesByTicketType as $ticketTypeId => $quantity) {
                /** @var TicketType $ticketType */
                $ticketType = $ticketTypes->get($ticketTypeId);
                $ticketType->sold_quantity = (int) $ticketType->sold_quantity + $quantity;
                $ticketType->save();
            }

            $booking->forceFill([
                'status' => BookingStatus::CONFIRMED->value,
                'confirmed_at' => $now,
            ])->save();

            $this->ticketService->issueForBooking($booking, $items, $now);

            $booking->statusHistories()->forceCreate([
                'actor_id' => $admin->id,
                'from_status' => BookingStatus::PAYMENT_REVIEW->value,
                'to_status' => BookingStatus::CONFIRMED->value,
                'reason' => 'Admin confirmed late payment and issued tickets.',
                'created_at' => $now,
            ]);

            return $booking;
        }, 3);

        return $confirmed ? $this->loadDetailRelations($confirmed) : null;
    }

    public function reject(User $admin, string $identifier, string $reason): ?Booking
    {
        if (! $admin->isAdmin()) {
            throw new BookingConflictException('FORBIDDEN', 'Only admins can reject payment reviews.');
        }

        $cleanReason = trim($reason);

        $rejected = DB::transaction(function () use ($admin, $identifier, $cleanReason): ?Booking {
            /** @var Booking|null $booking */
            $booking = $this->findByIdentifierQuery($identifier)
                ->lockForUpdate()
                ->first();

            if ($booking === null) {
                return null;
            }

            if ($booking->status !== BookingStatus::PAYMENT_REVIEW->value) {
                throw new BookingConflictException(
                    'BOOKING_NOT_IN_PAYMENT_REVIEW',
                    'Only bookings in PAYMENT_REVIEW status can be rejected.'
                );
            }

            if (Ticket::query()->where('booking_id', $booking->id)->lockForUpdate()->exists()) {
                throw new BookingConflictException(
                    'BOOKING_ALREADY_CONFIRMED',
                    'This booking already has issued tickets.'
                );
            }

            $payments = $booking->payments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $payment = $this->findSucceededPayment($payments, (int) $booking->id);
            if ($payment === null) {
                throw new BookingConflictException(
                    'PAYMENT_NOT_SUCCEEDED',
                    'Cannot initiate manual refund without a successful payment.'
                );
            }

            $now = now()->utc();

            $booking->forceFill([
                'status' => BookingStatus::CANCELLED->value,
                'cancelled_at' => $now,
            ])->save();

            $payment->forceFill([
                'status' => PaymentStatus::REFUND_PENDING->value,
                'refund_reason' => $cleanReason,
                'refund_requested_by' => $admin->id,
                'refund_requested_at' => $now,
            ])->save();

            $booking->statusHistories()->forceCreate([
                'actor_id' => $admin->id,
                'from_status' => BookingStatus::PAYMENT_REVIEW->value,
                'to_status' => BookingStatus::CANCELLED->value,
                'reason' => mb_substr($cleanReason, 0, 255),
                'created_at' => $now,
            ]);

            return $booking;
        }, 3);

        return $rejected ? $this->loadDetailRelations($rejected) : null;
    }

    public function completeRefund(
        User $admin,
        string $identifier,
        ?string $refundReference = null,
        ?string $refundNote = null
    ): ?Booking {
        if (! $admin->isAdmin()) {
            throw new BookingConflictException('FORBIDDEN', 'Only admins can complete manual refunds.');
        }

        $cleanRef = $refundReference !== null && trim($refundReference) !== '' ? trim($refundReference) : null;
        $cleanNote = $refundNote !== null && trim($refundNote) !== '' ? trim($refundNote) : null;

        $completed = DB::transaction(function () use ($admin, $identifier, $cleanRef, $cleanNote): ?Booking {
            /** @var Booking|null $booking */
            $booking = $this->findByIdentifierQuery($identifier)
                ->lockForUpdate()
                ->first();

            if ($booking === null) {
                return null;
            }

            if ($booking->status !== BookingStatus::CANCELLED->value) {
                throw new BookingConflictException(
                    'BOOKING_NOT_CANCELLED_FOR_REFUND',
                    'Only cancelled bookings awaiting manual refund can be marked as refunded.'
                );
            }

            $payments = $booking->payments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var Payment|null $refundPending */
            $refundPending = $payments
                ->first(fn (Payment $item): bool => $item->status === PaymentStatus::REFUND_PENDING);

            if ($refundPending === null) {
                $alreadyRefunded = $payments->contains(
                    fn (Payment $item): bool => $item->status === PaymentStatus::REFUNDED
                );

                if ($alreadyRefunded) {
                    throw new BookingConflictException(
                        'PAYMENT_ALREADY_REFUNDED',
                        'This payment has already been marked as refunded.'
                    );
                }

                throw new BookingConflictException(
                    'PAYMENT_NOT_REFUND_PENDING',
                    'No payment awaiting manual refund was found for this booking.'
                );
            }

            $now = now()->utc();

            $refundPending->forceFill([
                'status' => PaymentStatus::REFUNDED->value,
                'refunded_by' => $admin->id,
                'refunded_at' => $now,
                'refund_reference' => $cleanRef,
                'refund_note' => $cleanNote,
            ])->save();

            $historyReason = 'Manual refund completed.';
            if ($cleanRef !== null) {
                $historyReason = mb_substr("Manual refund completed (Ref: {$cleanRef}).", 0, 255);
            }

            $booking->statusHistories()->forceCreate([
                'actor_id' => $admin->id,
                'from_status' => BookingStatus::CANCELLED->value,
                'to_status' => BookingStatus::CANCELLED->value,
                'reason' => $historyReason,
                'created_at' => $now,
            ]);

            return $booking;
        }, 3);

        return $completed ? $this->loadDetailRelations($completed) : null;
    }

    private function applyPaymentReviewScope(Builder $query): void
    {
        $query->where('status', BookingStatus::PAYMENT_REVIEW->value)
            ->orWhereHas('statusHistories', function (Builder $historyQuery): void {
                $historyQuery->where('to_status', BookingStatus::PAYMENT_REVIEW->value)
                    ->orWhere('from_status', BookingStatus::PAYMENT_REVIEW->value);
            })
            ->orWhereHas('payments', function (Builder $paymentQuery): void {
                $paymentQuery->whereIn('status', [
                    PaymentStatus::REFUND_PENDING->value,
                    PaymentStatus::REFUNDED->value,
                ]);
            });
    }

    private function findByIdentifierQuery(string $identifier): Builder
    {
        return Booking::query()->when(
            ctype_digit($identifier),
            fn (Builder $query) => $query->where('id', (int) $identifier),
            fn (Builder $query) => $query->where('code', $identifier)
        );
    }

    private function loadDetailRelations(Booking $booking): Booking
    {
        return $booking->load([
            'user:id,name,email',
            'event:id,name,slug,location,start_at,end_at,status',
            'bookingItems:id,booking_id,ticket_type_id,quantity,unit_price,subtotal',
            'bookingItems.ticketType:id,event_id,name,status,price,total_quantity,reserved_quantity,sold_quantity',
            'payments:id,booking_id,transaction_code,transfer_content,provider,provider_transaction_id,provider_gateway,provider_transaction_date,provider_reference_code,provider_payload,bank_code,amount,status,paid_at,expires_at,created_at,refund_reason,refund_requested_by,refund_requested_at,refunded_by,refunded_at,refund_reference,refund_note',
            'payments.refundRequestedBy:id,name',
            'payments.refundedBy:id,name',
            'payments.webhookEvents:id,payment_id,provider,provider_event_id,event_type,signature_valid,processing_status,processing_outcome,processing_message,processed_at,created_at',
            'statusHistories:id,booking_id,actor_id,from_status,to_status,reason,created_at',
            'statusHistories.actor:id,name',
            'tickets:id,booking_id,booking_item_id,ticket_code,status,issued_at',
        ]);
    }

    /**
     * @param  EloquentCollection<int, Payment>  $payments
     */
    private function findSucceededPayment(EloquentCollection $payments, int $bookingId): ?Payment
    {
        return $payments
            ->filter(fn (Payment $payment): bool => (int) $payment->booking_id === $bookingId
                && $payment->status === PaymentStatus::SUCCEEDED)
            ->sortByDesc('id')
            ->first();
    }

    private function amountsMatch(Booking $booking, Payment $payment): bool
    {
        $bookingCents = $this->decimalToCents((string) $booking->total_amount);
        $paymentCents = $this->decimalToCents((string) $payment->amount);

        if ($bookingCents <= 0 || $paymentCents !== $bookingCents) {
            return false;
        }

        $payload = $payment->provider_payload;
        if (is_array($payload) && array_key_exists('transferAmount', $payload)) {
            if (! is_numeric($payload['transferAmount'])) {
                return false;
            }

            $receivedCents = $this->decimalToCents((string) $payload['transferAmount']);
            if ($receivedCents !== $bookingCents) {
                return false;
            }
        }

        return true;
    }

    private function decimalToCents(string $decimal): int
    {
        $trimmed = trim($decimal);
        $negative = str_starts_with($trimmed, '-');
        $clean = ltrim($trimmed, '+-');
        $parts = explode('.', $clean, 2);
        $whole = (int) ($parts[0] ?: '0');
        $fraction = isset($parts[1]) ? str_pad(substr($parts[1], 0, 2), 2, '0') : '00';
        $cents = $whole * 100 + (int) $fraction;

        return $negative ? -$cents : $cents;
    }

    private function parseDateBoundary(mixed $value, bool $endOfDay, ?string $timezone = null): ?Carbon
    {
        $timezone ??= (string) config('app.timezone', 'UTC');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            $date = Carbon::createFromFormat('!Y-m-d', $trimmed, $timezone);

            return ($endOfDay ? $date->endOfDay() : $date->startOfDay())->utc();
        }

        return Carbon::parse($trimmed, $timezone)->utc();
    }
}
