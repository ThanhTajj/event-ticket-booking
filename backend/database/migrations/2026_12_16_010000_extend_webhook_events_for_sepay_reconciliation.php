<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE webhook_events MODIFY payment_id BIGINT UNSIGNED NULL');

        Schema::table('webhook_events', function (Blueprint $table) {
            $table->string('processing_outcome', 50)->nullable()->after('processing_status');
            $table->string('processing_message', 500)->nullable()->after('processing_outcome');
        });
    }

    public function down(): void
    {
        Schema::table('webhook_events', function (Blueprint $table) {
            $table->dropColumn([
                'processing_outcome',
                'processing_message',
            ]);
        });

        DB::statement('ALTER TABLE webhook_events MODIFY payment_id BIGINT UNSIGNED NOT NULL');
    }
};
