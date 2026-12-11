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
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('location');
            $table->dateTime('start_at');
            $table->dateTime('end_at');
            $table->dateTime('sale_start_at');
            $table->dateTime('sale_end_at');
            $table->string('status', 20)->default('DRAFT');
            $table->timestamps();

            $table->index(
                ['status', 'sale_start_at', 'sale_end_at'],
                'events_status_sale_window_index'
            );
            $table->index('start_at', 'events_start_at_index');
        });

        DB::statement(
            'ALTER TABLE events
                ADD CONSTRAINT events_end_after_start_check CHECK (end_at > start_at),
                ADD CONSTRAINT events_sale_end_after_start_check CHECK (sale_end_at > sale_start_at)'
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
