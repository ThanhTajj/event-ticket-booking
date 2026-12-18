<?php

namespace App\Http\Resources;

use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BookingStatusHistory;
use App\Models\Payment;
use App\Models\WebhookEvent;

class AdminPaymentReviewResource
{
    /**
     * @return array<string, mixed>
     */
    public static function summary(Booking $booking): array
    {
        $booking->loadMissing([
            'user',
            'event',
            'bookingItems.ticketType',
            'payments',
            'statusHistories.actor',
        ]);

        $primaryPayment = self::selectPrimaryPayment($booking);
        $reviewHistory = self::latestPaymentReviewHistory($booking);

        return [
            'id' => $booking->id,
            'code' => $booking->code,
            'status' => $booking->status,
            'total_amount' => number_format((float) $booking->total_amount, 2, '.', ''),
            'expires_at' => $booking->expires_at?->toISOString(),
            'created_at' => $booking->created_at?->toISOString(),
            'event' => [
                'id' => $booking->event->id,
                'name' => $booking->event->name,
                'slug' => $booking->event->slug,
                'location' => $booking->event->location,
                'start_at' => $booking->event->start_at?->toISOString(),
                'end_at' => $booking->event->end_at?->toISOString(),
                'status' => $booking->event->status instanceof \BackedEnum
                    ? $booking->event->status->value
                    : (string) $booking->event->status,
            ],
            'customer' => [
                'id' => $booking->user->id,
                'name' => $booking->user->name,
                'email' => $booking->user->email,
            ],
            'ticket_items' => $booking->bookingItems
                ->sortBy('ticket_type_id')
                ->values()
                ->map(fn (BookingItem $item): array => [
                    'id' => $item->id,
                    'ticket_type_id' => $item->ticket_type_id,
                    'ticket_type_name' => $item->ticketType?->name ?? '—',
                    'quantity' => $item->quantity,
                    'unit_price_snapshot' => number_format((float) $item->unit_price, 2, '.', ''),
                    'subtotal' => number_format((float) $item->subtotal, 2, '.', ''),
                ])
                ->all(),
            'payment' => $primaryPayment ? self::safePaymentSummary($primaryPayment) : null,
            'paid_at' => $primaryPayment?->paid_at?->toISOString(),
            'review_reason' => $reviewHistory?->reason,
            'reviewed_at' => $reviewHistory?->created_at?->toISOString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $eligibility
     * @return array<string, mixed>
     */
    public static function detail(Booking $booking, array $eligibility): array
    {
        $booking->loadMissing([
            'user',
            'event',
            'bookingItems.ticketType',
            'payments.refundRequestedBy',
            'payments.refundedBy',
            'payments.webhookEvents',
            'statusHistories.actor',
            'tickets',
        ]);

        $summary = self::summary($booking);
        $primaryPayment = self::selectPrimaryPayment($booking);

        $inventoryByItemId = [];
        foreach ($eligibility['inventory_check']['items'] ?? [] as $itemCheck) {
            $inventoryByItemId[$itemCheck['booking_item_id']] = $itemCheck;
        }

        $webhookEvents = $booking->payments
            ->flatMap(fn (Payment $payment) => $payment->webhookEvents)
            ->sortBy([
                ['created_at', 'asc'],
                ['id', 'asc'],
            ])
            ->values()
            ->map(fn (WebhookEvent $event): array => [
                'id' => $event->id,
                'payment_id' => $event->payment_id,
                'provider' => $event->provider,
                'provider_event_id' => $event->provider_event_id,
                'event_type' => $event->event_type,
                'signature_valid' => (bool) $event->signature_valid,
                'processing_status' => $event->processing_status,
                'processing_outcome' => $event->processing_outcome,
                'processing_message' => $event->processing_message,
                'processed_at' => $event->processed_at?->toISOString(),
                'created_at' => $event->created_at?->toISOString(),
            ])
            ->all();

        return [
            ...$summary,
            'confirmed_at' => $booking->confirmed_at?->toISOString(),
            'cancelled_at' => $booking->cancelled_at?->toISOString(),
            'booking_items' => $booking->bookingItems
                ->sortBy('ticket_type_id')
                ->values()
                ->map(function (BookingItem $item) use ($inventoryByItemId): array {
                    $ticketType = $item->ticketType;
                    $check = $inventoryByItemId[$item->id] ?? null;
                    $available = $ticketType
                        ? max(0, (int) $ticketType->total_quantity - (int) $ticketType->reserved_quantity - (int) $ticketType->sold_quantity)
                        : 0;

                    return [
                        'id' => $item->id,
                        'ticket_type_id' => $item->ticket_type_id,
                        'ticket_type_name' => $ticketType?->name ?? '—',
                        'quantity' => $item->quantity,
                        'unit_price_snapshot' => number_format((float) $item->unit_price, 2, '.', ''),
                        'subtotal' => number_format((float) $item->subtotal, 2, '.', ''),
                        'is_sufficient' => (bool) ($check['is_sufficient'] ?? false),
                        'ticket_type' => $ticketType ? [
                            'id' => $ticketType->id,
                            'name' => $ticketType->name,
                            'status' => $ticketType->status instanceof \BackedEnum
                                ? $ticketType->status->value
                                : (string) $ticketType->status,
                            'price' => number_format((float) $ticketType->price, 2, '.', ''),
                            'total_quantity' => (int) $ticketType->total_quantity,
                            'reserved_quantity' => (int) $ticketType->reserved_quantity,
                            'sold_quantity' => (int) $ticketType->sold_quantity,
                            'available_quantity' => $available,
                        ] : null,
                    ];
                })
                ->all(),
            'payment' => $primaryPayment ? self::safePaymentDetail($primaryPayment) : null,
            'payments' => $booking->payments
                ->sortByDesc('id')
                ->values()
                ->map(fn (Payment $payment): array => self::safePaymentDetail($payment))
                ->all(),
            'status_history' => $booking->statusHistories
                ->sortBy([
                    ['created_at', 'asc'],
                    ['id', 'asc'],
                ])
                ->values()
                ->map(fn (BookingStatusHistory $history): array => [
                    'id' => $history->id,
                    'from_status' => $history->from_status,
                    'to_status' => $history->to_status,
                    'reason' => $history->reason,
                    'actor' => $history->actor ? [
                        'id' => $history->actor->id,
                        'name' => $history->actor->name,
                    ] : null,
                    'created_at' => $history->created_at?->toISOString(),
                ])
                ->all(),
            'webhook_events' => $webhookEvents,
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
            'inventory_check' => $eligibility['inventory_check'],
            'confirmation_eligibility' => [
                'can_confirm' => $eligibility['can_confirm'],
                'reasons' => $eligibility['reasons'],
            ],
        ];
    }

    public static function selectPrimaryPayment(Booking $booking): ?Payment
    {
        if ($booking->payments->isEmpty()) {
            return null;
        }

        return $booking->payments
            ->sortByDesc(function (Payment $payment): array {
                $status = $payment->status instanceof \BackedEnum
                    ? $payment->status->value
                    : (string) $payment->status;

                $priority = match ($status) {
                    PaymentStatus::SUCCEEDED->value => 4,
                    PaymentStatus::REFUND_PENDING->value => 3,
                    PaymentStatus::REFUNDED->value => 2,
                    PaymentStatus::PENDING->value => 1,
                    default => 0,
                };

                return [
                    $priority,
                    $payment->paid_at?->getTimestamp() ?? 0,
                    $payment->id,
                ];
            })
            ->first();
    }

    private static function latestPaymentReviewHistory(Booking $booking): ?BookingStatusHistory
    {
        return $booking->statusHistories
            ->where('to_status', 'PAYMENT_REVIEW')
            ->sortByDesc('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private static function safePaymentSummary(Payment $payment): array
    {
        $status = $payment->status instanceof \BackedEnum
            ? $payment->status->value
            : (string) $payment->status;

        return [
            'id' => $payment->id,
            'payment_code' => $payment->transaction_code,
            'provider' => $payment->provider,
            'status' => $status,
            'amount' => number_format((float) $payment->amount, 2, '.', ''),
            'amount_received' => self::extractAmountReceived($payment, $status),
            'transfer_content' => $payment->transfer_content,
            'transaction_reference' => $payment->provider_reference_code ?: $payment->provider_transaction_id,
            'provider_transaction_id' => $payment->provider_transaction_id,
            'provider_reference_code' => $payment->provider_reference_code,
            'paid_at' => $payment->paid_at?->toISOString(),
            'expires_at' => $payment->expires_at?->toISOString(),
            'created_at' => $payment->created_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function safePaymentDetail(Payment $payment): array
    {
        $payload = is_array($payment->provider_payload) ? $payment->provider_payload : [];
        $transactionContent = isset($payload['content']) && is_string($payload['content'])
            ? $payload['content']
            : $payment->transfer_content;

        return [
            ...self::safePaymentSummary($payment),
            'provider_gateway' => $payment->provider_gateway,
            'provider_transaction_date' => $payment->provider_transaction_date?->toISOString(),
            'bank_code' => $payment->bank_code,
            'transaction_content' => $transactionContent,
            'refund_reason' => $payment->refund_reason,
            'refund_requested_at' => $payment->refund_requested_at?->toISOString(),
            'refund_requested_by' => $payment->refundRequestedBy ? [
                'id' => $payment->refundRequestedBy->id,
                'name' => $payment->refundRequestedBy->name,
            ] : null,
            'refunded_at' => $payment->refunded_at?->toISOString(),
            'refunded_by' => $payment->refundedBy ? [
                'id' => $payment->refundedBy->id,
                'name' => $payment->refundedBy->name,
            ] : null,
            'refund_reference' => $payment->refund_reference,
            'refund_note' => $payment->refund_note,
        ];
    }

    private static function extractAmountReceived(Payment $payment, string $status): ?string
    {
        $payload = is_array($payment->provider_payload) ? $payment->provider_payload : [];

        if (
            array_key_exists('transferAmount', $payload)
            && is_numeric($payload['transferAmount'])
        ) {
            return number_format((float) $payload['transferAmount'], 2, '.', '');
        }

        if (in_array($status, [
            PaymentStatus::SUCCEEDED->value,
            PaymentStatus::REFUND_PENDING->value,
            PaymentStatus::REFUNDED->value,
        ], true)) {
            return number_format((float) $payment->amount, 2, '.', '');
        }

        return null;
    }
}
