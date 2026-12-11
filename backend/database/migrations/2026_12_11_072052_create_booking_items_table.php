<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('booking_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->foreignId('ticket_type_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 15, 2);
            $table->decimal('subtotal', 15, 2);
            $table->timestamps();

            $table->unique(
                ['booking_id', 'ticket_type_id'],
                'booking_items_booking_ticket_type_unique'
            );
            $table->index('ticket_type_id', 'booking_items_ticket_type_id_index');
            $table->unique(['id', 'booking_id'], 'uq_booking_item_id_booking');
        });

        DB::statement(
            'ALTER TABLE booking_items
                ADD CONSTRAINT booking_items_quantity_positive_check CHECK (quantity > 0),
                ADD CONSTRAINT booking_items_unit_price_nonnegative_check CHECK (unit_price >= 0),
                ADD CONSTRAINT booking_items_subtotal_matches_quantity_price_check CHECK (subtotal = quantity * unit_price)'
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_items');
    }
};
