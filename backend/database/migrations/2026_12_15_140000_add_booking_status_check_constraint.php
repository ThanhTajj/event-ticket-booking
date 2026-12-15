<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $allowedStatuses = [
            'PENDING_PAYMENT',
            'CONFIRMED',
            'CANCELLED',
            'EXPIRED',
            'PAYMENT_REVIEW',
        ];

        $invalidStatuses = DB::table('bookings')
            ->select('status')
            ->distinct()
            ->get()
            ->pluck('status')
            ->filter(fn ($status): bool => ! in_array($status, $allowedStatuses, true))
            ->values();

        if ($invalidStatuses->isNotEmpty()) {
            $displayValues = $invalidStatuses
                ->map(fn ($status): string => $status === null ? '<NULL>' : (string) $status)
                ->implode(', ');

            throw new RuntimeException(
                'Cannot add the booking status constraint because invalid booking status values exist: '.
                $displayValues.'. Migrate or map these values explicitly before rerunning this migration.'
            );
        }

        DB::statement(
            "ALTER TABLE bookings
                ADD CONSTRAINT bookings_status_allowed_check CHECK (
                    status IN (
                        'PENDING_PAYMENT',
                        'CONFIRMED',
                        'CANCELLED',
                        'EXPIRED',
                        'PAYMENT_REVIEW'
                    )
                )"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bookings DROP CHECK bookings_status_allowed_check');
    }
};
