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
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->foreignId('booking_item_id');
            $table->string('ticket_code', 100);
            $table->string('status', 20);
            $table->dateTime('issued_at');
            $table->timestamps();

            $table->unique('ticket_code', 'tickets_ticket_code_unique');
            $table->foreign(
                ['booking_item_id', 'booking_id'],
                'tickets_booking_item_booking_foreign'
            )->references(['id', 'booking_id'])
                ->on('booking_items')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }
};
