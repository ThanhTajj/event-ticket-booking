<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_status_histories', function (Blueprint $table): void {
            $table->foreignId('actor_id')
                ->nullable()
                ->after('booking_id')
                ->constrained('users')
                ->nullOnDelete();
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->string('refund_reason', 500)->nullable()->after('provider_payload');
            $table->foreignId('refund_requested_by')
                ->nullable()
                ->after('refund_reason')
                ->constrained('users')
                ->nullOnDelete();
            $table->dateTime('refund_requested_at')->nullable()->after('refund_requested_by');
            $table->foreignId('refunded_by')
                ->nullable()
                ->after('refund_requested_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->dateTime('refunded_at')->nullable()->after('refunded_by');
            $table->string('refund_reference', 150)->nullable()->after('refunded_at');
            $table->string('refund_note', 500)->nullable()->after('refund_reference');

            $table->index('paid_at', 'payments_paid_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex('payments_paid_at_index');
            $table->dropConstrainedForeignId('refunded_by');
            $table->dropConstrainedForeignId('refund_requested_by');
            $table->dropColumn([
                'refund_reason',
                'refund_requested_at',
                'refunded_at',
                'refund_reference',
                'refund_note',
            ]);
        });

        Schema::table('booking_status_histories', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('actor_id');
        });
    }
};
