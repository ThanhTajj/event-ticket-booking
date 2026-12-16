<?php

namespace App\Http\Resources;

use App\Models\Payment;

class PaymentResource
{
    public static function make(Payment $payment): array
    {
        return [
            'id' => $payment->id,
            'booking_id' => $payment->booking_id,
            'payment_code' => $payment->transaction_code,
            'provider' => $payment->provider,
            'amount' => number_format((float) $payment->amount, 2, '.', ''),
            'status' => $payment->status?->value ?? (string) $payment->status,
            'transfer_content' => $payment->transfer_content,
            'expires_at' => $payment->expires_at?->toISOString(),
            'paid_at' => $payment->paid_at?->toISOString(),
            'created_at' => $payment->created_at?->toISOString(),
            'bank' => [
                'code' => $payment->bank_code,
                'account_number' => $payment->account_number,
                'account_name' => $payment->account_name,
            ],
            'vietqr_url' => self::vietQrUrl($payment),
        ];
    }

    private static function vietQrUrl(Payment $payment): ?string
    {
        if (
            ! is_string($payment->bank_code)
            || ! is_string($payment->account_number)
            || ! is_string($payment->transfer_content)
        ) {
            return null;
        }

        $amount = (float) $payment->amount;
        $baseUrl = (string) config('services.sepay.qr_base_url', 'https://vietqr.app/img');
        $baseUrlParts = parse_url($baseUrl);

        if (
            ! is_array($baseUrlParts)
            || ($baseUrlParts['scheme'] ?? null) !== 'https'
            || strtolower((string) ($baseUrlParts['host'] ?? '')) !== 'vietqr.app'
            || isset($baseUrlParts['user'])
            || isset($baseUrlParts['pass'])
        ) {
            return null;
        }

        return rtrim($baseUrl, '?').'?'.http_build_query([
            'acc' => $payment->account_number,
            'bank' => $payment->bank_code,
            'amount' => number_format($amount, 0, '.', ''),
            'des' => $payment->transfer_content,
            'template' => 'compact',
            'showinfo' => 'true',
            'fullacc' => 'true',
            'holder' => $payment->account_name,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
