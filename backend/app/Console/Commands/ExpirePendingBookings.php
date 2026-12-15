<?php

namespace App\Console\Commands;

use App\Services\BookingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExpirePendingBookings extends Command
{
    protected $signature = 'bookings:expire {--limit=100 : Maximum number of bookings to process}';

    protected $description = 'Expire overdue pending-payment bookings and restore ticket inventory';

    public function handle(BookingService $bookingService): int
    {
        $limit = (int) $this->option('limit');

        if ($limit < 1) {
            $this->error('The --limit option must be at least 1.');

            return self::FAILURE;
        }

        try {
            $expired = $bookingService->expireExpiredBookings($limit);
            $message = "Processed expired bookings batch: {$expired} booking(s) expired.";

            Log::info($message);
            $this->info($message);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $message = 'Failed to process expired bookings: '.$exception->getMessage();

            Log::error($message, [
                'exception' => $exception,
            ]);
            $this->error($message);

            return self::FAILURE;
        }
    }
}
