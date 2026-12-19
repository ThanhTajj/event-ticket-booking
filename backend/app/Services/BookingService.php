<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\TicketTypeStatus;
use App\Exceptions\BookingConflictException;
use App\Http\Resources\BookingResource;
use App\Models\Booking;
use App\Models\Event;
use App\Models\IdempotencyKey;
use App\Models\Payment;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BookingService
{
    private const EXPIRATION_BATCH_LIMIT = 100;

    public function cancel(User $user, string $identifier): ?Booking
    {
        $cancelled = DB::transaction(function () use ($user, $identifier): ?Booking {
            $booking = Booking::query()
                ->when(
                    ctype_digit($identifier),
                    fn ($query) => $query->where('id', (int) $identifier),
                    fn ($query) => $query->where('code', $identifier)
                )
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($booking === null) {
                return null;
            }

            $now = now()->utc();

            if (
                $booking->status === BookingStatus::PENDING_PAYMENT->value
                && $booking->expires_at->lte($now)
            ) {
                $this->expireLockedBooking($booking, $now);
                $booking->loadMissing([
                    'event',
                    'bookingItems.ticketType',
                    'payments',
                    'statusHistories',
                    'tickets',
                ]);

                return $booking;
            }

            if ($booking->status !== BookingStatus::PENDING_PAYMENT->value) {
                throw new BookingConflictException(
                    'BOOKING_NOT_CANCELLABLE',
                    'The booking is not cancellable.'
                );
            }

            $pendingPaymentIds = $this->lockPendingPaymentIds($booking);

            $items = $booking->bookingItems()
                ->get(['id', 'ticket_type_id', 'quantity']);

            $quantitiesByTicketType = [];
            foreach ($items as $item) {
                $ticketTypeId = (int) $item->ticket_type_id;
                $quantitiesByTicketType[$ticketTypeId] =
                    ($quantitiesByTicketType[$ticketTypeId] ?? 0) + (int) $item->quantity;
            }
            ksort($quantitiesByTicketType);

            $ticketTypeIds = array_keys($quantitiesByTicketType);
            $ticketTypes = TicketType::query()
                ->whereIn('id', $ticketTypeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($ticketTypeIds as $ticketTypeId) {
                $ticketType = $ticketTypes->get($ticketTypeId);
                $quantity = $quantitiesByTicketType[$ticketTypeId];

                if ($ticketType === null) {
                    throw new BookingConflictException(
                        'TICKET_TYPE_UNAVAILABLE',
                        'One or more ticket types are unavailable.'
                    );
                }

                if ((int) $ticketType->reserved_quantity < $quantity) {
                    throw new BookingConflictException(
                        'INSUFFICIENT_TICKETS',
                        'There is not enough reserved inventory to release.'
                    );
                }
            }

            foreach ($ticketTypeIds as $ticketTypeId) {
                $ticketType = $ticketTypes->get($ticketTypeId);
                $quantity = $quantitiesByTicketType[$ticketTypeId];
                $ticketType->reserved_quantity = (int) $ticketType->reserved_quantity - $quantity;
                $ticketType->save();
            }

            $booking->status = 'CANCELLED';
            $booking->cancelled_at = $now;
            $booking->save();

            $this->failLockedPendingPayments($pendingPaymentIds, $now);

            $booking->statusHistories()->forceCreate([
                'from_status' => 'PENDING_PAYMENT',
                'to_status' => 'CANCELLED',
                'reason' => 'Booking cancelled by owner.',
                'created_at' => $now,
            ]);

            $booking->loadMissing([
                'event',
                'bookingItems.ticketType',
                'payments',
                'statusHistories',
                'tickets',
            ]);

            return $booking;
        }, 3);

        if ($cancelled?->status === BookingStatus::EXPIRED->value) {
            throw new BookingConflictException(
                'BOOKING_NOT_CANCELLABLE',
                'The booking has expired.'
            );
        }

        return $cancelled;
    }

    public function expireExpiredBookings(int $limit = self::EXPIRATION_BATCH_LIMIT): int
    {
        $limit = max(1, min($limit, self::EXPIRATION_BATCH_LIMIT));
        $now = now()->utc();

        $ids = Booking::query()
            ->where('status', BookingStatus::PENDING_PAYMENT->value)
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        $expired = 0;

        foreach ($ids as $id) {
            if ($this->expireExpiredBooking((int) $id, $now)) {
                $expired++;
            }
        }

        return $expired;
    }

    public function expireExpiredBooking(int $bookingId, ?Carbon $now = null): bool
    {
        $now ??= now()->utc();

        return DB::transaction(function () use ($bookingId, $now): bool {
            $booking = Booking::query()
                ->lockForUpdate()
                ->find($bookingId);

            if (
                $booking === null
                || $booking->status !== BookingStatus::PENDING_PAYMENT->value
                || $booking->expires_at === null
                || $booking->expires_at->gt($now)
            ) {
                return false;
            }

            $this->expireLockedBooking($booking, $now);

            return true;
        }, 3);
    }

    private function expireLockedBooking(Booking $booking, Carbon $now): void
    {
        if (
            $booking->status !== BookingStatus::PENDING_PAYMENT->value
            || $booking->expires_at === null
            || $booking->expires_at->gt($now)
        ) {
            return;
        }

        $pendingPaymentIds = $this->lockPendingPaymentIds($booking);

        $items = $booking->bookingItems()
            ->get(['id', 'ticket_type_id', 'quantity']);

        $quantitiesByTicketType = [];
        foreach ($items as $item) {
            $ticketTypeId = (int) $item->ticket_type_id;
            $quantitiesByTicketType[$ticketTypeId] =
                ($quantitiesByTicketType[$ticketTypeId] ?? 0) + (int) $item->quantity;
        }
        ksort($quantitiesByTicketType);

        $ticketTypeIds = array_keys($quantitiesByTicketType);
        $ticketTypes = collect();

        if ($ticketTypeIds !== []) {
            $ticketTypes = TicketType::query()
                ->whereIn('id', $ticketTypeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
        }

        foreach ($ticketTypeIds as $ticketTypeId) {
            $ticketType = $ticketTypes->get($ticketTypeId);
            $quantity = $quantitiesByTicketType[$ticketTypeId];

            if ($ticketType === null) {
                throw new BookingConflictException(
                    'INVENTORY_INCONSISTENT',
                    'A ticket type reserved by the booking no longer exists.'
                );
            }

            if ((int) $ticketType->reserved_quantity < $quantity) {
                throw new BookingConflictException(
                    'INVENTORY_INCONSISTENT',
                    'Reserved inventory is lower than the quantity held by the booking.'
                );
            }
        }

        foreach ($ticketTypeIds as $ticketTypeId) {
            $ticketType = $ticketTypes->get($ticketTypeId);
            $ticketType->reserved_quantity =
                (int) $ticketType->reserved_quantity - $quantitiesByTicketType[$ticketTypeId];
            $ticketType->save();
        }

        $booking->status = BookingStatus::EXPIRED->value;
        $booking->save();

        $this->failLockedPendingPayments($pendingPaymentIds, $now);

        $this->recordStatusHistory($booking, [
            'from_status' => BookingStatus::PENDING_PAYMENT->value,
            'to_status' => BookingStatus::EXPIRED->value,
            'reason' => 'Booking expired after the payment deadline.',
            'created_at' => $now,
        ]);
    }

    /**
     * Safely reconcile a single legacy PENDING payment belonging to an EXPIRED or CANCELLED booking.
     *
     * Lock ordering matches cancel(), expireLockedBooking(), and SepayWebhookService:
     * bookings -> payments.
     *
     * @return 'updated'|'skipped'
     */
    public function reconcileLegacyPendingPayment(
        int $paymentId,
        int $bookingId,
        ?Carbon $now = null
    ): string {
        $now ??= now()->utc();

        return DB::transaction(function () use ($paymentId, $bookingId, $now): string {
            /** @var Booking|null $booking */
            $booking = Booking::query()
                ->lockForUpdate()
                ->find($bookingId);

            if (
                $booking === null
                || ! in_array($booking->status, [
                    BookingStatus::EXPIRED->value,
                    BookingStatus::CANCELLED->value,
                ], true)
            ) {
                return 'skipped';
            }

            /** @var Payment|null $payment */
            $payment = Payment::query()
                ->whereKey($paymentId)
                ->where('booking_id', $booking->id)
                ->lockForUpdate()
                ->first();

            if ($payment === null || $payment->status !== PaymentStatus::PENDING) {
                return 'skipped';
            }

            $this->failLockedPendingPayments([$payment->id], $now);

            return 'updated';
        }, 3);
    }

    /**
     * Lock PENDING payment IDs in ascending ID order after the booking lock
     * and before ticket type locks to match SepayWebhookService lock ordering.
     *
     * @return array<int, int>
     */
    private function lockPendingPaymentIds(Booking $booking): array
    {
        return Payment::query()
            ->where('booking_id', $booking->id)
            ->where('status', PaymentStatus::PENDING->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Transition locked PENDING payments to FAILED without touching
     * SUCCEEDED, REFUND_PENDING, or REFUNDED payments.
     *
     * @param  array<int, int>  $paymentIds
     */
    private function failLockedPendingPayments(array $paymentIds, Carbon $now): void
    {
        if ($paymentIds === []) {
            return;
        }

        Payment::query()
            ->whereIn('id', $paymentIds)
            ->where('status', PaymentStatus::PENDING->value)
            ->update([
                'status' => PaymentStatus::FAILED->value,
                'updated_at' => $now,
            ]);
    }

    protected function recordStatusHistory(Booking $booking, array $attributes): void
    {
        $booking->statusHistories()->forceCreate($attributes);
    }

    public function listForUser(User $user, int $perPage, int $page): LengthAwarePaginator
    {
        return Booking::query()
            ->where('user_id', $user->id)
            ->with([
                'event:id,name,slug,location,start_at,end_at,status',
                'bookingItems:id,booking_id,ticket_type_id,quantity,unit_price,subtotal',
                'bookingItems.ticketType:id,name',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(
                $perPage,
                ['id', 'code', 'user_id', 'event_id', 'status', 'total_amount', 'expires_at', 'created_at'],
                'page',
                $page
            );
    }

    public function findVisible(User $user, string $identifier): ?Booking
    {
        $query = Booking::query()
            ->with([
                'event:id,name,slug,description,location,start_at,end_at,status',
                'bookingItems:id,booking_id,ticket_type_id,quantity,unit_price,subtotal',
                'bookingItems.ticketType:id,name',
                'payments:id,booking_id,provider,amount,status,paid_at,created_at',
                'statusHistories:id,booking_id,from_status,to_status,reason,created_at',
                'tickets:id,booking_id,booking_item_id,ticket_code,status,issued_at',
            ])
            ->when(
                ctype_digit($identifier),
                fn ($query) => $query->where('id', (int) $identifier),
                fn ($query) => $query->where('code', $identifier)
            );

        if (! $user->isAdmin()) {
            $query->where('user_id', $user->id);
        }

        return $query->first();
    }

    /**
     * @param  array{event_id: int, items: array<int, array{ticket_type_id: int, quantity: int}>}  $payload
     * @return array<string, mixed>
     */
    public function create(User $user, array $payload, string $idempotencyKey): array
    {
        $normalized = $this->normalizePayload($payload);
        $requestHash = hash('sha256', json_encode(
            $normalized,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));

        return DB::transaction(function () use ($user, $normalized, $requestHash, $idempotencyKey): array {
            [$idempotency, $isNewIdempotencyRecord] = $this->lockOrCreateIdempotencyRecord(
                $user,
                $idempotencyKey,
                $requestHash
            );

            if ($idempotency->status === 'COMPLETED') {
                if ($idempotency->resource_type !== 'Booking') {
                    throw new BookingConflictException(
                        'IDEMPOTENCY_RESOURCE_MISSING',
                        'The completed idempotency record does not reference a valid booking resource.'
                    );
                }

                $existingBooking = Booking::query()
                    ->whereKey($idempotency->resource_id)
                    ->where('user_id', $user->id)
                    ->with([
                        'event',
                        'bookingItems.ticketType',
                        'payments',
                        'statusHistories',
                        'tickets',
                    ])
                    ->first();

                if ($existingBooking !== null) {
                    $response = ['booking' => BookingResource::make($existingBooking)];
                    $idempotency->forceFill(['response_data' => $response]);
                    $idempotency->save();

                    return [
                        'booking' => $response['booking'],
                        'reused' => true,
                    ];
                }

                throw new BookingConflictException(
                    'IDEMPOTENCY_RESOURCE_MISSING',
                    'The booking referenced by this completed idempotency key no longer exists.'
                );
            }

            if (! $isNewIdempotencyRecord && $idempotency->status === 'PROCESSING') {
                throw new BookingConflictException(
                    'IDEMPOTENCY_REQUEST_PROCESSING',
                    'The booking request with this Idempotency-Key is still processing.'
                );
            }

            if ($idempotency->status === 'FAILED') {
                $idempotency->forceFill([
                    'status' => 'PROCESSING',
                    'resource_type' => null,
                    'resource_id' => null,
                    'response_data' => null,
                ]);
                $idempotency->save();
            }

            $event = Event::query()
                ->lockForUpdate()
                ->findOrFail($normalized['event_id']);

            $now = now()->utc();

            if (! $event->isPubliclyAvailable($now)) {
                throw new BookingConflictException(
                    'EVENT_NOT_ON_SALE',
                    'The event is not published or not available for booking.'
                );
            }

            $ticketTypeIds = array_keys($normalized['items']);
            $ticketTypes = TicketType::query()
                ->whereIn('id', $ticketTypeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($ticketTypes->count() !== count($ticketTypeIds)) {
                throw new BookingConflictException(
                    'TICKET_TYPE_UNAVAILABLE',
                    'One or more ticket types are unavailable.'
                );
            }

            $totalCents = 0;
            $itemsToCreate = [];

            foreach ($ticketTypeIds as $ticketTypeId) {
                $ticketType = $ticketTypes->get($ticketTypeId);
                $quantity = $normalized['items'][$ticketTypeId];

                if (
                    $ticketType === null
                    || (int) $ticketType->event_id !== $normalized['event_id']
                    || $ticketType->status !== TicketTypeStatus::ACTIVE
                ) {
                    throw new BookingConflictException(
                        'TICKET_TYPE_UNAVAILABLE',
                        'One or more ticket types are unavailable.'
                    );
                }

                if (
                    $now->lessThan($event->sale_start_at)
                    || $now->greaterThan($event->sale_end_at)
                ) {
                    throw new BookingConflictException(
                        'TICKET_TYPE_UNAVAILABLE',
                        'The ticket type is outside its sale window.'
                    );
                }

                $available = $ticketType->total_quantity
                    - $ticketType->reserved_quantity
                    - $ticketType->sold_quantity;

                if ($available < $quantity) {
                    throw new BookingConflictException(
                        'INSUFFICIENT_TICKETS',
                        'There are not enough tickets available.'
                    );
                }

                $unitPriceCents = $this->decimalToCents((string) $ticketType->price);
                $subtotalCents = $unitPriceCents * $quantity;

                if ($subtotalCents > PHP_INT_MAX - $totalCents) {
                    throw new BookingConflictException(
                        'TICKET_TYPE_UNAVAILABLE',
                        'The booking total is too large.'
                    );
                }

                $totalCents += $subtotalCents;
                $itemsToCreate[] = [
                    'ticket_type_id' => $ticketTypeId,
                    'quantity' => $quantity,
                    'unit_price' => $this->centsToDecimal($unitPriceCents),
                    'subtotal' => $this->centsToDecimal($subtotalCents),
                ];
            }

            $booking = $this->createUniqueBooking(
                $user,
                $normalized['event_id'],
                $this->centsToDecimal($totalCents),
                $now
            );

            foreach ($itemsToCreate as $item) {
                $booking->bookingItems()->forceCreate($item);
            }

            foreach ($itemsToCreate as $item) {
                TicketType::query()
                    ->whereKey($item['ticket_type_id'])
                    ->increment('reserved_quantity', $item['quantity']);
            }

            $booking->statusHistories()->forceCreate([
                'from_status' => null,
                'to_status' => 'PENDING_PAYMENT',
                'reason' => 'Booking created.',
                'created_at' => $now,
            ]);

            $booking->loadMissing('bookingItems.ticketType');
            $response = ['booking' => BookingResource::make($booking)];

            $idempotency->forceFill([
                'status' => 'COMPLETED',
                'resource_type' => 'Booking',
                'resource_id' => $booking->id,
                'response_data' => $response,
            ]);
            $idempotency->save();

            return [
                'booking' => $response['booking'],
                'reused' => false,
            ];
        }, 3);
    }

    /**
     * @param  array{event_id: int, items: array<int, array{ticket_type_id: int, quantity: int}>}  $payload
     * @return array{event_id: int, items: array<int, int>}
     */
    private function normalizePayload(array $payload): array
    {
        $items = [];

        foreach ($payload['items'] as $item) {
            $ticketTypeId = (int) $item['ticket_type_id'];
            $items[$ticketTypeId] = ($items[$ticketTypeId] ?? 0) + (int) $item['quantity'];
        }

        ksort($items);

        return [
            'event_id' => (int) $payload['event_id'],
            'items' => $items,
        ];
    }

    private function lockOrCreateIdempotencyRecord(
        User $user,
        string $key,
        string $requestHash
    ): array {
        $record = DB::table('idempotency_keys')
            ->where('user_id', $user->id)
            ->where('key', $key)
            ->lockForUpdate()
            ->first();

        if ($record !== null) {
            $model = IdempotencyKey::query()->findOrFail($record->id);

            if (! hash_equals($model->request_hash, $requestHash)) {
                throw new BookingConflictException(
                    'IDEMPOTENCY_KEY_REUSED',
                    'The Idempotency-Key was already used with a different payload.'
                );
            }

            return [$model, false];
        }

        $now = now();
        $id = null;
        $created = false;

        try {
            $id = DB::table('idempotency_keys')->insertGetId([
                'user_id' => $user->id,
                'key' => $key,
                'request_hash' => $requestHash,
                'resource_type' => null,
                'resource_id' => null,
                'status' => 'PROCESSING',
                'response_data' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created = true;
        } catch (QueryException $exception) {
            if (! $this->isUniqueConstraintViolation($exception)) {
                throw $exception;
            }

            $record = DB::table('idempotency_keys')
                ->where('user_id', $user->id)
                ->where('key', $key)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                throw $exception;
            }

            $id = $record->id;
        }

        $model = IdempotencyKey::query()->findOrFail($id);

        if (! hash_equals($model->request_hash, $requestHash)) {
            throw new BookingConflictException(
                'IDEMPOTENCY_KEY_REUSED',
                'The Idempotency-Key was already used with a different payload.'
            );
        }

        return [$model, $created];
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $errorInfo = $exception->errorInfo;

        return (int) ($errorInfo[1] ?? 0) === 1062
            || (string) ($errorInfo[0] ?? '') === '23000';
    }

    private function createUniqueBooking(
        User $user,
        int $eventId,
        string $totalAmount,
        Carbon $now
    ): Booking {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = 'BK-'.strtoupper(bin2hex(random_bytes(10)));

            try {
                return Booking::query()->forceCreate([
                    'code' => $code,
                    'user_id' => $user->id,
                    'event_id' => $eventId,
                    'status' => 'PENDING_PAYMENT',
                    'total_amount' => $totalAmount,
                    'expires_at' => $now->copy()->addMinutes(15),
                    'confirmed_at' => null,
                    'cancelled_at' => null,
                ]);
            } catch (QueryException $exception) {
                if (! $this->isUniqueConstraintViolation($exception)) {
                    throw $exception;
                }
            }
        }

        throw new BookingConflictException(
            'TICKET_TYPE_UNAVAILABLE',
            'Could not generate a unique booking code.'
        );
    }

    private function decimalToCents(string $decimal): int
    {
        $parts = explode('.', rtrim(rtrim($decimal, '0'), '.'), 2);
        $whole = (int) ($parts[0] ?: '0');
        $fraction = isset($parts[1]) ? str_pad(substr($parts[1], 0, 2), 2, '0') : '00';

        return $whole * 100 + (int) $fraction;
    }

    private function centsToDecimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
