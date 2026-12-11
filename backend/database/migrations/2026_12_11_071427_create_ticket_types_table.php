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
        Schema::create('ticket_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 15, 2);
            $table->unsignedInteger('total_quantity');
            $table->unsignedInteger('reserved_quantity')->default(0);
            $table->unsignedInteger('sold_quantity')->default(0);
            $table->dateTime('sale_start_at')->nullable();
            $table->dateTime('sale_end_at')->nullable();
            $table->string('status', 20)->default('ACTIVE');
            $table->timestamps();

            $table->index(['event_id', 'status'], 'ticket_types_event_status_index');
        });

        DB::statement(
            'ALTER TABLE ticket_types
                ADD CONSTRAINT ticket_types_price_nonnegative_check CHECK (price >= 0),
                ADD CONSTRAINT ticket_types_reserved_quantity_nonnegative_check CHECK (reserved_quantity >= 0),
                ADD CONSTRAINT ticket_types_sold_quantity_nonnegative_check CHECK (sold_quantity >= 0),
                ADD CONSTRAINT ticket_types_quantity_capacity_check CHECK (total_quantity >= reserved_quantity + sold_quantity),
                ADD CONSTRAINT ticket_types_sale_window_check CHECK (sale_end_at IS NULL OR sale_start_at IS NULL OR sale_end_at > sale_start_at)'
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ticket_types');
    }
};
