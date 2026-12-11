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
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->string('provider', 50);
            $table->string('provider_event_id', 150);
            $table->string('event_type', 100);
            $table->json('payload');
            $table->boolean('signature_valid');
            $table->string('processing_status', 20);
            $table->dateTime('processed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['provider', 'provider_event_id'],
                'webhook_events_provider_event_unique'
            );
            $table->index(
                ['processing_status', 'created_at'],
                'webhook_events_processing_status_created_at_index'
            );
            $table->index('payment_id', 'webhook_events_payment_id_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
