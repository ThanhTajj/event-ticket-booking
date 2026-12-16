<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('transfer_content', 100)->nullable()->after('transaction_code');
            $table->dateTime('expires_at')->nullable()->after('amount');
            $table->string('bank_code', 50)->nullable()->after('expires_at');
            $table->string('account_number', 100)->nullable()->after('bank_code');
            $table->string('account_name', 255)->nullable()->after('account_number');
            $table->string('provider_gateway', 100)->nullable()->after('provider_transaction_id');
            $table->dateTime('provider_transaction_date')->nullable()->after('provider_gateway');
            $table->string('provider_reference_code', 150)->nullable()->after('provider_transaction_date');
            $table->json('provider_payload')->nullable()->after('provider_reference_code');
            $table->unsignedBigInteger('pending_booking_id')
                ->nullable()
                ->storedAs("CASE WHEN status = 'PENDING' THEN booking_id ELSE NULL END");

            $table->unique('transfer_content', 'payments_transfer_content_unique');
            $table->unique('pending_booking_id', 'payments_pending_booking_id_unique');
            $table->index('expires_at', 'payments_expires_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_transfer_content_unique');
            $table->dropUnique('payments_pending_booking_id_unique');
            $table->dropIndex('payments_expires_at_index');
            $table->dropColumn([
                'transfer_content',
                'expires_at',
                'bank_code',
                'account_number',
                'account_name',
                'provider_gateway',
                'provider_transaction_date',
                'provider_reference_code',
                'provider_payload',
                'pending_booking_id',
            ]);
        });
    }
};
