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
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('status', 30)->default('PENDING_PAYMENT');
            $table->decimal('total_amount', 15, 2);
            $table->dateTime('expires_at');
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique('code', 'bookings_code_unique');
            $table->index(['user_id', 'created_at'], 'bookings_user_created_at_index');
            $table->index(['status', 'expires_at'], 'bookings_status_expires_at_index');
            $table->index('event_id', 'bookings_event_id_index');
        });

        DB::statement(
            'ALTER TABLE bookings
                ADD CONSTRAINT bookings_total_amount_nonnegative_check CHECK (total_amount >= 0)'
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
