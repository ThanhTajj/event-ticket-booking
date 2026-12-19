<?php

namespace App\Console\Commands;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\BookingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReconcileLegacyPendingPayments extends Command
{
    protected $signature = 'payments:reconcile-legacy-pending
        {--dry-run : Preview eligible legacy pending payments without modifying any records}
        {--chunk=100 : Maximum number of candidate payments to load per chunk}
        {--limit= : Maximum total number of candidate payments to process}';

    protected $description = 'Safely transition legacy PENDING payments on EXPIRED or CANCELLED bookings to FAILED';

    public function handle(BookingService $bookingService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = (int) $this->option('chunk');
        $limitOption = $this->option('limit');
        $limit = null;

        if ($chunkSize < 1) {
            $this->error('The --chunk option must be at least 1.');

            return self::FAILURE;
        }

        if ($limitOption !== null && $limitOption !== '') {
            if (! ctype_digit((string) $limitOption) || (int) $limitOption < 1) {
                $this->error('The --limit option must be a positive integer.');

                return self::FAILURE;
            }

            $limit = (int) $limitOption;
        }

        $scanned = 0;
        $eligible = 0;
        $updated = 0;
        $skipped = 0;
        $lastPaymentId = 0;
        $now = now()->utc();

        $modeLabel = $dryRun ? 'DRY RUN' : 'EXECUTE';
        $this->info("Starting legacy pending payment reconciliation ({$modeLabel}).");

        try {
            while (true) {
                $remaining = $limit === null ? $chunkSize : $limit - $scanned;
                if ($remaining <= 0) {
                    break;
                }

                $batchSize = min($chunkSize, $remaining);

                $candidates = Payment::query()
                    ->join('bookings', 'bookings.id', '=', 'payments.booking_id')
                    ->where('payments.id', '>', $lastPaymentId)
                    ->where('payments.status', PaymentStatus::PENDING->value)
                    ->whereIn('bookings.status', [
                        BookingStatus::EXPIRED->value,
                        BookingStatus::CANCELLED->value,
                    ])
                    ->orderBy('payments.id')
                    ->limit($batchSize)
                    ->get([
                        'payments.id as payment_id',
                        'payments.booking_id as booking_id',
                        'payments.status as payment_status',
                        'payments.amount as amount',
                        'bookings.code as booking_code',
                        'bookings.status as booking_status',
                    ]);

                if ($candidates->isEmpty()) {
                    break;
                }

                foreach ($candidates as $candidate) {
                    $paymentId = (int) $candidate->payment_id;
                    $bookingId = (int) $candidate->booking_id;
                    $lastPaymentId = $paymentId;
                    $scanned++;

                    $rawPaymentStatus = $candidate->payment_status instanceof \BackedEnum
                        ? $candidate->payment_status->value
                        : (string) $candidate->payment_status;

                    $stillEligible = $rawPaymentStatus === PaymentStatus::PENDING->value
                        && in_array($candidate->booking_status, [
                            BookingStatus::EXPIRED->value,
                            BookingStatus::CANCELLED->value,
                        ], true);

                    if (! $stillEligible) {
                        $skipped++;

                        continue;
                    }

                    $eligible++;

                    if ($dryRun) {
                        $this->line(sprintf(
                            '  [dry-run] Payment #%d / Booking #%d (%s) [%s + %s -> FAILED, amount: %s]',
                            $paymentId,
                            $bookingId,
                            $candidate->booking_code,
                            $candidate->booking_status,
                            $rawPaymentStatus,
                            (string) $candidate->amount
                        ));

                        continue;
                    }

                    $result = $bookingService->reconcileLegacyPendingPayment(
                        $paymentId,
                        $bookingId,
                        $now
                    );

                    if ($result === 'updated') {
                        $updated++;
                    } else {
                        $skipped++;
                    }
                }
            }

            $summary = sprintf(
                'Legacy pending payment reconciliation (%s) complete: scanned=%d, eligible=%d, updated=%d, skipped=%d.',
                $modeLabel,
                $scanned,
                $eligible,
                $updated,
                $skipped
            );

            Log::info($summary);
            $this->info($summary);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $message = 'Failed to reconcile legacy pending payments: '.$exception->getMessage();

            Log::error($message, [
                'exception' => $exception,
            ]);
            $this->error($message);

            return self::FAILURE;
        }
    }
}
