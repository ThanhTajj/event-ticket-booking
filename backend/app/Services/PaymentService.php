<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentConflictException;
use App\Exceptions\PaymentUnavailableException;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function createOrGet(User $user, string $identifier): Payment
    {
        return DB::transaction(function () use ($user, $identifier): Payment {
            /** @var Booking|null $booking */
            $booking = $this->visibleBookingQuery($user, $identifier)
                ->lockForUpdate()
                ->first();

            if ($booking === null) {
                throw new PaymentConflictException(
                    'PAYMENT_BOOKING_NOT_FOUND',
                    'The booking was not found.'
                );
            }

            $existing = $booking->payments()
                ->whereIn('status', [
                    PaymentStatus::PENDING->value,
                    PaymentStatus::SUCCEEDED->value,
                ])
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($existing?->status === PaymentStatus::SUCCEEDED) {
                return $existing;
            }

            if (
                $existing?->status === PaymentStatus::PENDING
                && $existing->expires_at !== null
                && $existing->expires_at->gt(now()->utc())
                && $booking->status === BookingStatus::PENDING_PAYMENT->value
                && $booking->expires_at !== null
                && $booking->expires_at->gt(now()->utc())
            ) {
                return $existing;
            }

            if (
                $booking->status !== BookingStatus::PENDING_PAYMENT->value
                || $booking->expires_at === null
                || $booking->expires_at->lte(now()->utc())
            ) {
                throw new PaymentConflictException(
                    'BOOKING_NOT_PAYABLE',
                    'The booking is no longer payable.'
                );
            }

            $amount = (string) $booking->total_amount;
            if (! preg_match('/^\d+\.00$/', $amount)) {
                throw new PaymentConflictException(
                    'PAYMENT_AMOUNT_NOT_SUPPORTED',
                    'The booking amount must be a whole VND amount.'
                );
            }

            $configuration = $this->configuration();

            return $this->createUniquePayment($booking, $amount, $configuration);
        }, 3);
    }

    public function latestVisibleForBooking(User $user, string $identifier): ?Payment
    {
        /** @var Booking|null $booking */
        $booking = $this->visibleBookingQuery($user, $identifier)->first();

        if ($booking === null) {
            return null;
        }

        return $booking->payments()
            ->orderByDesc('id')
            ->first();
    }

    public function findVisible(User $user, int $paymentId): ?Payment
    {
        return Payment::query()
            ->whereKey($paymentId)
            ->whereHas('booking', function ($query) use ($user): void {
                if (! $user->isAdmin()) {
                    $query->where('user_id', $user->id);
                }
            })
            ->first();
    }

    private function visibleBookingQuery(User $user, string $identifier): Builder
    {
        return Booking::query()
            ->when(
                ctype_digit($identifier),
                fn ($query) => $query->where('id', (int) $identifier),
                fn ($query) => $query->where('code', $identifier)
            )
            ->when(
                ! $user->isAdmin(),
                fn ($query) => $query->where('user_id', $user->id)
            );
    }

    private function configuration(): array
    {
        if (! (bool) config('services.sepay.enabled')) {
            throw new PaymentUnavailableException(
                'PAYMENT_UNAVAILABLE',
                'SePay payment is not enabled.'
            );
        }

        $values = [
            'bank_code' => trim((string) config('services.sepay.bank_code')),
            'gateway' => trim((string) config('services.sepay.gateway')),
            'account_number' => trim((string) config('services.sepay.account_number')),
            'account_name' => trim((string) config('services.sepay.account_name')),
            'qr_base_url' => trim((string) config('services.sepay.qr_base_url')),
        ];

        if (
            $values['bank_code'] === ''
            || $values['gateway'] === ''
            || $values['account_number'] === ''
            || $values['account_name'] === ''
            || ! preg_match('/^[A-Za-z0-9]+$/', $values['account_number'])
            || ! $this->isAllowedQrBaseUrl($values['qr_base_url'])
        ) {
            throw new PaymentUnavailableException(
                'PAYMENT_CONFIGURATION_INVALID',
                'SePay bank account configuration is incomplete or invalid.'
            );
        }

        return $values;
    }

    private function isAllowedQrBaseUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'vietqr.app'
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    private function createUniquePayment(Booking $booking, string $amount, array $configuration): Payment
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $reference = 'ETB'.strtoupper(bin2hex(random_bytes(16)));

            try {
                return $booking->payments()->forceCreate([
                    'transaction_code' => $reference,
                    'transfer_content' => $reference,
                    'provider' => 'sepay',
                    'amount' => $amount,
                    'status' => PaymentStatus::PENDING->value,
                    'expires_at' => $booking->expires_at,
                    'bank_code' => $configuration['bank_code'],
                    'account_number' => $configuration['account_number'],
                    'account_name' => $configuration['account_name'],
                ]);
            } catch (QueryException $exception) {
                if (! $this->isUniqueConstraintViolation($exception)) {
                    throw $exception;
                }
            }
        }

        throw new PaymentConflictException(
            'PAYMENT_CODE_GENERATION_FAILED',
            'A unique payment reference could not be generated.'
        );
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $errorInfo = $exception->errorInfo;

        return (int) ($errorInfo[1] ?? 0) === 1062
            || (string) ($errorInfo[0] ?? '') === '23000';
    }
}
