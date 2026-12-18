<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\TicketType;
use App\Models\WebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SepayWebhookService
{
    private const RETRYABLE_OUTCOMES = [
        'ACCOUNT_MISMATCH',
    ];

    public function __construct(
        private readonly BookingService $bookingService,
        private readonly ?TicketService $ticketService = null
    ) {}

    public function process(array $payload): void
    {
        $providerEventId = (string) $payload['id'];

        DB::transaction(function () use ($payload, $providerEventId): void {
            $now = Carbon::now('UTC');
            $transactionAt = Carbon::createFromFormat(
                'Y-m-d H:i:s',
                $payload['transactionDate'],
                'Asia/Ho_Chi_Minh'
            )->utc();

            DB::table('webhook_events')->insertOrIgnore([
                'payment_id' => null,
                'provider' => 'sepay',
                'provider_event_id' => $providerEventId,
                'event_type' => 'transaction.'.$payload['transferType'],
                'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'signature_valid' => true,
                'processing_status' => 'RECEIVED',
                'processed_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $event = WebhookEvent::query()
                ->where('provider', 'sepay')
                ->where('provider_event_id', $providerEventId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($event->processing_status === 'PROCESSED') {
                if (
                    ! in_array($event->processing_outcome, self::RETRYABLE_OUTCOMES, true)
                    || $event->payload != $payload
                ) {
                    return;
                }
            }

            $event->forceFill([
                'processing_status' => 'PROCESSING',
                'processing_outcome' => null,
                'processing_message' => null,
                'processed_at' => null,
            ])->save();

            if ($payload['transferType'] !== 'in') {
                $this->completeEvent(
                    $event,
                    'IGNORED_OUTGOING',
                    'Outgoing transfer was recorded but not applied to a booking.'
                );

                return;
            }

            $reference = $this->findReference($payload);
            $paymentCandidate = $reference === null
                ? null
                : Payment::query()->where('transfer_content', $reference)->first(['id', 'booking_id']);

            if ($paymentCandidate === null) {
                $this->completeEvent(
                    $event,
                    'PAYMENT_NOT_FOUND',
                    $reference === null
                        ? 'No supported payment reference was found in the transfer.'
                        : 'No payment matched the transfer content.'
                );

                return;
            }

            /** @var Booking|null $booking */
            $booking = Booking::query()
                ->lockForUpdate()
                ->find($paymentCandidate->booking_id);

            /** @var Payment|null $payment */
            $payment = Payment::query()
                ->whereKey($paymentCandidate->id)
                ->lockForUpdate()
                ->first();

            if ($booking === null || $payment === null || (int) $payment->booking_id !== $booking->id) {
                throw new RuntimeException('The payment no longer references its booking.');
            }

            $event->forceFill(['payment_id' => $payment->id])->save();

            $transactionAlreadyUsed = Payment::query()
                ->where('provider', 'sepay')
                ->where('provider_transaction_id', (string) $payload['id'])
                ->whereKeyNot($payment->id)
                ->exists();

            if ($transactionAlreadyUsed) {
                $this->completeEvent(
                    $event,
                    'TRANSACTION_ALREADY_USED',
                    'The SePay transaction ID is already linked to another payment.'
                );

                return;
            }

            if ($payment->status === PaymentStatus::SUCCEEDED) {
                $this->completeEvent(
                    $event,
                    'PAYMENT_ALREADY_SUCCEEDED',
                    'The payment was already successful.'
                );

                return;
            }

            if (in_array($payment->status, [
                PaymentStatus::REFUND_PENDING,
                PaymentStatus::REFUNDED,
            ], true)) {
                $this->completeEvent(
                    $event,
                    'PAYMENT_ALREADY_SETTLED',
                    'The payment is already in a refund state.'
                );

                return;
            }

            if (! $this->accountMatches($payment, $payload)) {
                $this->completeEvent(
                    $event,
                    'ACCOUNT_MISMATCH',
                    'The receiving bank or account does not match the payment snapshot.'
                );

                return;
            }

            if (! $this->amountMatches($payment, (int) $payload['transferAmount'])) {
                $this->completeEvent(
                    $event,
                    'AMOUNT_MISMATCH',
                    'The transferred amount does not match the required payment amount.'
                );

                return;
            }

            if (! $this->contentMatches($payment, $payload)) {
                $this->completeEvent(
                    $event,
                    'CONTENT_MISMATCH',
                    'The transfer content does not match the payment reference.'
                );

                return;
            }

            $this->recordTransaction($payment, $payload, $transactionAt);

            if (
                $payment->expires_at !== null
                && $payment->expires_at->lte($transactionAt)
                && $booking->status === BookingStatus::PENDING_PAYMENT->value
                && $booking->expires_at !== null
                && $booking->expires_at->gt($now)
            ) {
                $this->completeEvent(
                    $event,
                    'PAYMENT_EXPIRED',
                    'The payment deadline passed while the booking remains pending.'
                );

                return;
            }

            if ($booking->status === BookingStatus::CONFIRMED->value) {
                $this->completeEvent(
                    $event,
                    'BOOKING_ALREADY_CONFIRMED',
                    'The booking was already confirmed by another payment.'
                );

                return;
            }

            $this->succeedPayment($payment, $payload, $transactionAt);

            if (
                $booking->status === BookingStatus::PENDING_PAYMENT->value
                && $booking->expires_at !== null
                && $booking->expires_at->lte($transactionAt)
            ) {
                if (! $this->bookingService->expireExpiredBooking((int) $booking->id, $now)) {
                    throw new RuntimeException('The expired booking could not be transitioned safely.');
                }

                $booking->refresh();
            }

            if (in_array($booking->status, [
                BookingStatus::EXPIRED->value,
                BookingStatus::CANCELLED->value,
                BookingStatus::PAYMENT_REVIEW->value,
            ], true)) {
                $this->moveToPaymentReview($booking, $now);
                $this->completeEvent(
                    $event,
                    'LATE_PAYMENT_REVIEW',
                    'Payment was received after the booking could be confirmed.'
                );

                return;
            }

            if ($booking->status !== BookingStatus::PENDING_PAYMENT->value) {
                throw new RuntimeException('The booking status cannot be processed safely.');
            }

            $this->confirmBooking($booking, $now);
            $this->completeEvent(
                $event,
                'PAYMENT_CONFIRMED',
                'Payment confirmed and tickets were issued.'
            );
        }, 3);
    }

    private function findReference(array $payload): ?string
    {
        if (
            preg_match_all('/\bETB[A-F0-9]{32}\b/i', (string) $payload['content'], $matches) === 1
        ) {
            return strtoupper($matches[0][0]);
        }

        return null;
    }

    private function recordTransaction(
        Payment $payment,
        array $payload,
        Carbon $transactionAt
    ): void
    {
        $payment->forceFill([
            'provider' => 'sepay',
            'provider_transaction_id' => (string) $payload['id'],
            'provider_gateway' => $payload['gateway'],
            'provider_transaction_date' => $transactionAt,
            'provider_reference_code' => $payload['referenceCode'] ?: null,
            'provider_payload' => $payload,
        ])->save();
    }

    private function amountMatches(Payment $payment, int $received): bool
    {
        return number_format((float) $payment->amount, 2, '.', '')
            === number_format((float) $received, 2, '.', '');
    }

    private function accountMatches(Payment $payment, array $payload): bool
    {
        $configuredBankCode = trim((string) config('services.sepay.bank_code'));
        $configuredGateway = trim((string) config('services.sepay.gateway'));

        return $configuredBankCode !== ''
            && $configuredGateway !== ''
            && (string) $payment->bank_code === $configuredBankCode
            && (string) $payload['gateway'] === $configuredGateway
            && (string) $payment->account_number === (string) $payload['accountNumber'];
    }

    private function contentMatches(Payment $payment, array $payload): bool
    {
        $reference = strtoupper((string) $payment->transfer_content);
        $code = is_string($payload['code']) ? strtoupper(trim($payload['code'])) : '';
        $content = strtoupper((string) $payload['content']);

        if (preg_match('/\b'.preg_quote($reference, '/').'\b/', $content) !== 1) {
            return false;
        }

        if (
            preg_match('/^ETB[A-F0-9]{32}$/i', $code) === 1
            && $code !== $reference
        ) {
            return false;
        }

        return true;
    }

    private function succeedPayment(
        Payment $payment,
        array $payload,
        Carbon $transactionAt
    ): void
    {
        $payment->forceFill([
            'status' => PaymentStatus::SUCCEEDED->value,
            'paid_at' => $transactionAt,
            'provider_transaction_id' => (string) $payload['id'],
        ])->save();
    }

    private function moveToPaymentReview(Booking $booking, Carbon $now): void
    {
        if ($booking->status === BookingStatus::PAYMENT_REVIEW->value) {
            return;
        }

        $fromStatus = $booking->status;
        $booking->forceFill([
            'status' => BookingStatus::PAYMENT_REVIEW->value,
        ])->save();

        $this->recordBookingHistory(
            $booking,
            $fromStatus,
            BookingStatus::PAYMENT_REVIEW->value,
            'Payment received after the booking could be confirmed.',
            $now
        );
    }

    private function confirmBooking(Booking $booking, Carbon $now): void
    {
        $items = $booking->bookingItems()
            ->get(['id', 'booking_id', 'ticket_type_id', 'quantity']);

        $quantities = [];
        foreach ($items as $item) {
            $ticketTypeId = (int) $item->ticket_type_id;
            $quantities[$ticketTypeId] = ($quantities[$ticketTypeId] ?? 0) + (int) $item->quantity;
        }
        ksort($quantities);

        $ticketTypes = TicketType::query()
            ->whereIn('id', array_keys($quantities))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($quantities as $ticketTypeId => $quantity) {
            $ticketType = $ticketTypes->get($ticketTypeId);
            if (
                $ticketType === null
                || (int) $ticketType->reserved_quantity < $quantity
                || (int) $ticketType->total_quantity < (int) $ticketType->reserved_quantity
                    + (int) $ticketType->sold_quantity
            ) {
                throw new RuntimeException('Reserved inventory is inconsistent for payment confirmation.');
            }
        }

        foreach ($quantities as $ticketTypeId => $quantity) {
            $ticketType = $ticketTypes->get($ticketTypeId);
            $ticketType->forceFill([
                'reserved_quantity' => (int) $ticketType->reserved_quantity - $quantity,
                'sold_quantity' => (int) $ticketType->sold_quantity + $quantity,
            ])->save();
        }

        $booking->forceFill([
            'status' => BookingStatus::CONFIRMED->value,
            'confirmed_at' => $now,
        ])->save();

        $this->recordBookingHistory(
            $booking,
            BookingStatus::PENDING_PAYMENT->value,
            BookingStatus::CONFIRMED->value,
            'SePay payment confirmed.',
            $now
        );

        ($this->ticketService ?? app(TicketService::class))->issueForBooking($booking, $items, $now);
    }

    protected function recordBookingHistory(
        Booking $booking,
        string $fromStatus,
        string $toStatus,
        string $reason,
        Carbon $now
    ): void {
        $booking->statusHistories()->forceCreate([
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'created_at' => $now,
        ]);
    }

    private function completeEvent(
        WebhookEvent $event,
        string $outcome,
        string $message
    ): void {
        $event->forceFill([
            'processing_status' => 'PROCESSED',
            'processing_outcome' => $outcome,
            'processing_message' => $message,
            'processed_at' => Carbon::now('UTC'),
        ])->save();
    }
}
