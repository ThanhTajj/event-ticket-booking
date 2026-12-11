<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->string('transaction_code', 100);
            $table->string('provider', 50);
            $table->string('provider_transaction_id', 150)->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('status', 30);
            $table->unsignedBigInteger('successful_booking_id')
                ->nullable()
                ->storedAs("CASE WHEN status = 'SUCCEEDED' THEN booking_id ELSE NULL END");
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();

            $table->unique('transaction_code', 'payments_transaction_code_unique');
            $table->unique(
                ['provider', 'provider_transaction_id'],
                'payments_provider_transaction_unique'
            );
            $table->unique('successful_booking_id', 'payments_successful_booking_id_unique');
            $table->index(['booking_id', 'status'], 'payments_booking_status_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
