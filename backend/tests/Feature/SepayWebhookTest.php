<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\BookingService;
use App\Services\SepayWebhookService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class SepayWebhookTest extends TestCase
{
    private bool $testTransactionStarted = false;

    private string $previousDefaultConnection;

    private ?array $previousMysqlConnection;

    private string $runIdentifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runIdentifier = bin2hex(random_bytes(6));
        $this->previousDefaultConnection = config('database.default');
        $this->previousMysqlConnection = config('database.connections.mysql');

        IsolatedTestDatabase::configureLaravel();
        Config::set('services.sepay', [
            'enabled' => true,
            'api_key' => 'sepay-production-test-key',
            'bank_code' => 'Vietcombank',
            'gateway' => 'Vietcombank',
            'account_number' => '1234567890',
            'account_name' => 'EVENT TICKET BOOKING',
            'webhook_url' => 'https://example.test/api/v1/webhooks/sepay',
            'qr_base_url' => 'https://vietqr.app/img',
        ]);

        DB::beginTransaction();
        $this->testTransactionStarted = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->testTransactionStarted) {
                DB::rollBack();
                $this->testTransactionStarted = false;
            }
        } finally {
            DB::purge('mysql');
            Config::set('database.connections.mysql', $this->previousMysqlConnection);
            Config::set('database.default', $this->previousDefaultConnection);
            DB::setDefaultConnection($this->previousDefaultConnection);
            parent::tearDown();
        }
    }

    public function test_valid_webhook_confirms_booking_and_issues_tickets(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment))
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame('CONFIRMED', $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->confirmed_at);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'from_status' => 'PENDING_PAYMENT',
            'to_status' => 'CONFIRMED',
            'reason' => 'SePay payment confirmed.',
        ]);
        $this->assertDatabaseHas('webhook_events', [
            'provider' => 'sepay',
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_status' => 'PROCESSED',
            'processing_outcome' => 'PAYMENT_CONFIRMED',
        ]);
        $storedPayment = $payment->fresh();
        $this->assertSame('900001', $storedPayment->provider_transaction_id);
        $this->assertSame('Vietcombank', $storedPayment->provider_gateway);
        $this->assertSame('FT900001', $storedPayment->provider_reference_code);
        $this->assertSame('in', $storedPayment->provider_payload['transferType']);
    }

    public function test_vietqr_bank_code_and_sepay_gateway_are_matched_separately(): void
    {
        Config::set('services.sepay.bank_code', 'MB');
        Config::set('services.sepay.gateway', 'MBBank');
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payment->forceFill(['bank_code' => 'MB'])->save();

        $this->postWebhook($this->payload($payment, [
            'gateway' => 'MBBank',
        ]))->assertOk();

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame('CONFIRMED', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'PAYMENT_CONFIRMED',
        ]);
    }

    public function test_shortened_code_does_not_override_full_reference_in_content(): void
    {
        [$payment, $booking] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment, [
            'code' => 'ETB'.substr((string) $payment->transfer_content, 3, 8),
        ]))->assertOk();

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame('CONFIRMED', $booking->fresh()->status);
    }

    public function test_webhook_without_code_uses_full_reference_from_content(): void
    {
        [$payment, $booking] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment, [
            'code' => null,
        ]))->assertOk();

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame('CONFIRMED', $booking->fresh()->status);
    }

    public function test_api_key_is_checked_before_payload_validation(): void
    {
        $response = $this->postJson('/api/v1/webhooks/sepay', [
            'id' => 'not-an-id',
        ], [
            'Authorization' => 'Apikey wrong-key',
        ]);

        $response->assertUnauthorized()
            ->assertJsonPath('success', false);
        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_missing_api_key_configuration_returns_service_unavailable(): void
    {
        Config::set('services.sepay.api_key', '');

        $this->postJson('/api/v1/webhooks/sepay', $this->payload())
            ->assertServiceUnavailable()
            ->assertJsonPath('success', false);

        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_duplicate_webhook_only_confirms_once(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payload = $this->payload($payment);

        $this->postWebhook($payload)->assertOk();
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(1, WebhookEvent::query()
            ->where('provider_event_id', '900001')
            ->count());
        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(1, $booking->fresh()->statusHistories()
            ->where('to_status', 'CONFIRMED')
            ->count());
    }

    public function test_new_webhook_for_an_already_paid_booking_does_not_sell_again(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment))->assertOk();
        $this->postWebhook($this->payload($payment, [
            'id' => 900004,
            'referenceCode' => 'FT900004',
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900004',
            'payment_id' => $payment->id,
            'processing_outcome' => 'PAYMENT_ALREADY_SUCCEEDED',
        ]);
        $this->assertSame('900001', $payment->fresh()->provider_transaction_id);
        $this->assertSame('FT900001', $payment->fresh()->provider_reference_code);
        $this->assertSame(900001, $payment->fresh()->provider_payload['id']);
        $this->assertSame('CONFIRMED', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
    }

    public function test_wrong_amount_is_recorded_without_confirming_payment(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payload = $this->payload($payment, ['transferAmount' => 99999]);

        $this->postWebhook($payload)
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_status' => 'PROCESSED',
            'processing_outcome' => 'AMOUNT_MISMATCH',
        ]);
        $this->assertNull($payment->fresh()->provider_transaction_id);
        $this->assertNull($payment->fresh()->provider_payload);
    }

    public function test_wrong_account_and_wrong_code_are_retained_for_reconciliation(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment, [
            'id' => 900002,
            'accountNumber' => '9999999999',
            'referenceCode' => 'FT900002',
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900002',
            'payment_id' => $payment->id,
            'processing_outcome' => 'ACCOUNT_MISMATCH',
        ]);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertNull($payment->fresh()->provider_transaction_id);
        $this->assertNull($payment->fresh()->provider_payload);

        $this->postWebhook($this->payload($payment, [
            'id' => 900003,
            'code' => 'ETB'.str_repeat('F', 32),
            'content' => 'ETB'.str_repeat('F', 32).' chuyen tien',
            'referenceCode' => 'FT900003',
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900003',
            'payment_id' => null,
            'processing_outcome' => 'PAYMENT_NOT_FOUND',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
    }

    public function test_wrong_gateway_is_recorded_without_confirming_payment(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment, [
            'gateway' => 'BIDV',
        ]))
            ->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'ACCOUNT_MISMATCH',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertNull($payment->fresh()->provider_transaction_id);
        $this->assertNull($payment->fresh()->provider_payload);
    }

    public function test_payment_bank_snapshot_must_match_the_configured_vietqr_bank_code(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payment->forceFill(['bank_code' => 'MB'])->save();

        $this->postWebhook($this->payload($payment))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'ACCOUNT_MISMATCH',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
    }

    public function test_account_mismatch_event_can_be_reconciled_after_gateway_configuration_is_corrected(): void
    {
        Config::set('services.sepay.bank_code', 'MB');
        Config::set('services.sepay.gateway', 'IncorrectGateway');
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payment->forceFill(['bank_code' => 'MB'])->save();
        $payload = $this->payload($payment, ['gateway' => 'MBBank']);

        $this->postWebhook($payload)->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'ACCOUNT_MISMATCH',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);

        Config::set('services.sepay.gateway', 'MBBank');
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(1, WebhookEvent::query()
            ->where('provider_event_id', '900001')
            ->count());
        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'PAYMENT_CONFIRMED',
        ]);
        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame('CONFIRMED', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
    }

    public function test_account_mismatch_event_cannot_be_replayed_with_changed_payload(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payload = $this->payload($payment, ['gateway' => 'BIDV']);

        $this->postWebhook($payload)->assertOk();

        $this->postWebhook(array_replace($payload, [
            'gateway' => 'Vietcombank',
            'transferAmount' => 999999,
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'ACCOUNT_MISMATCH',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
    }

    public function test_invalid_webhook_does_not_overwrite_existing_payment_transaction_data(): void
    {
        [$payment, $booking] = $this->createPayableBooking();
        $verifiedPayload = [
            'id' => 899999,
            'gateway' => 'Vietcombank',
            'referenceCode' => 'FT899999',
        ];
        $payment->forceFill([
            'provider_transaction_id' => '899999',
            'provider_gateway' => 'Vietcombank',
            'provider_reference_code' => 'FT899999',
            'provider_payload' => $verifiedPayload,
        ])->save();

        $this->postWebhook($this->payload($payment, [
            'transferAmount' => 199999,
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'AMOUNT_MISMATCH',
        ]);
        $storedPayment = $payment->fresh();
        $this->assertSame(PaymentStatus::PENDING, $storedPayment->status);
        $this->assertSame('899999', $storedPayment->provider_transaction_id);
        $this->assertSame('Vietcombank', $storedPayment->provider_gateway);
        $this->assertSame('FT899999', $storedPayment->provider_reference_code);
        $this->assertSame($verifiedPayload, $storedPayment->provider_payload);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
    }

    public function test_full_code_for_another_payment_is_rejected_even_when_content_matches(): void
    {
        [$payment, $booking] = $this->createPayableBooking();
        [$otherPayment, $otherBooking] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment, [
            'code' => $otherPayment->transfer_content,
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'CONTENT_MISMATCH',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $otherPayment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $otherBooking->fresh()->status);
    }

    public function test_content_reference_for_another_payment_cannot_confirm_either_payment(): void
    {
        [$payment, $booking] = $this->createPayableBooking();
        [$otherPayment, $otherBooking] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment, [
            'code' => $payment->transfer_content,
            'content' => $otherPayment->transfer_content.' thanh toan ve',
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $otherPayment->id,
            'processing_outcome' => 'CONTENT_MISMATCH',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $otherPayment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $otherBooking->fresh()->status);
    }

    public function test_content_without_payment_reference_is_retained_without_payment_mutation(): void
    {
        [$payment, $booking] = $this->createPayableBooking();

        $this->postWebhook($this->payload($payment, [
            'code' => $payment->transfer_content,
            'content' => 'thanh toan ve khong co ma don hang',
        ]))->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => null,
            'processing_outcome' => 'PAYMENT_NOT_FOUND',
        ]);
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertNull($payment->fresh()->provider_transaction_id);
        $this->assertNull($payment->fresh()->provider_payload);
    }

    public function test_late_payment_marks_booking_for_review_without_reselling_tickets(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking([
            'expires_at' => now()->subMinute(),
        ]);

        $this->postWebhook($this->payload($payment))->assertOk();

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame('PAYMENT_REVIEW', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'to_status' => 'EXPIRED',
        ]);
        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'from_status' => 'EXPIRED',
            'to_status' => 'PAYMENT_REVIEW',
        ]);
        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'LATE_PAYMENT_REVIEW',
        ]);
    }

    public function test_late_webhook_after_booking_expiration_recovers_failed_payment_to_succeeded_and_review(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking([
            'expires_at' => now()->subMinute(),
        ]);

        $this->assertSame(1, app(BookingService::class)->expireExpiredBookings());
        $this->assertSame('EXPIRED', $booking->fresh()->status);
        $this->assertSame(PaymentStatus::FAILED, $payment->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);

        $this->postWebhook($this->payload($payment))->assertOk();

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame('PAYMENT_REVIEW', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'from_status' => 'EXPIRED',
            'to_status' => 'PAYMENT_REVIEW',
        ]);
        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'LATE_PAYMENT_REVIEW',
        ]);
    }

    public function test_late_webhook_keeps_other_pending_payment_failed_when_booking_expires(): void
    {
        [$payment, $booking] = $this->createPayableBooking([
            'expires_at' => now()->subMinute(),
        ]);
        $payment->forceFill(['status' => PaymentStatus::FAILED->value])->save();
        $stalePending = Payment::forceCreate([
            'booking_id' => $booking->id,
            'transaction_code' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'transfer_content' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'provider' => 'sepay',
            'amount' => '200000.00',
            'status' => PaymentStatus::PENDING->value,
            'expires_at' => $booking->expires_at,
            'bank_code' => 'Vietcombank',
            'account_number' => '1234567890',
            'account_name' => 'EVENT TICKET BOOKING',
        ]);

        $this->postWebhook($this->payload($payment))->assertOk();

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame(PaymentStatus::FAILED, $stalePending->fresh()->status);
        $this->assertSame('PAYMENT_REVIEW', $booking->fresh()->status);
    }

    public function test_delayed_webhook_uses_bank_transaction_time_for_confirmation(): void
    {
        $expiresAt = now()->utc()->subMinute();
        [$payment, $booking, $ticketType] = $this->createPayableBooking([
            'expires_at' => $expiresAt,
        ]);
        $payment->expires_at = $expiresAt;
        $payment->save();
        $transactionAt = $expiresAt->copy()->subMinute()->startOfSecond();

        $this->postWebhook($this->payload($payment, [
            'transactionDate' => $transactionAt->timezone('Asia/Ho_Chi_Minh')
                ->format('Y-m-d H:i:s'),
        ]))->assertOk();

        $storedPayment = $payment->fresh();
        $this->assertSame(PaymentStatus::SUCCEEDED, $storedPayment->status);
        $this->assertTrue($storedPayment->paid_at->equalTo($transactionAt));
        $this->assertTrue($storedPayment->provider_transaction_date->equalTo($transactionAt));
        $this->assertSame('CONFIRMED', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'PAYMENT_CONFIRMED',
        ]);
    }

    public function test_expired_payment_attempt_is_recorded_without_confirming_booking(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payment->expires_at = now()->subMinute();
        $payment->save();

        $this->postWebhook($this->payload($payment))->assertOk();

        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => $payment->id,
            'processing_outcome' => 'PAYMENT_EXPIRED',
        ]);
    }

    public function test_outgoing_transfer_is_recorded_but_ignored(): void
    {
        $payload = $this->payload(null, [
            'transferType' => 'out',
            'content' => 'Chi phi van hanh',
        ]);

        $this->postWebhook($payload)->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'provider_event_id' => '900001',
            'payment_id' => null,
            'event_type' => 'transaction.out',
            'processing_outcome' => 'IGNORED_OUTGOING',
        ]);
    }

    public function test_processing_failure_rolls_back_payment_booking_inventory_and_tickets(): void
    {
        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $failingService = new class(app(BookingService::class)) extends SepayWebhookService
        {
            protected function recordBookingHistory(
                Booking $booking,
                string $fromStatus,
                string $toStatus,
                string $reason,
                Carbon $now
            ): void {
                throw new RuntimeException('Forced webhook history failure.');
            }
        };
        app()->instance(SepayWebhookService::class, $failingService);

        $response = null;
        try {
            $response = $this->postWebhook($this->payload($payment));
        } catch (RuntimeException) {
        }

        $this->assertTrue($response === null || $response->isServerError());
        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(0, WebhookEvent::query()
            ->where('provider_event_id', '900001')
            ->count());
    }

    public function test_concurrent_webhooks_confirm_and_issue_tickets_once(): void
    {
        DB::commit();
        $this->testTransactionStarted = false;

        [$payment, $booking, $ticketType] = $this->createPayableBooking();
        $payload = $this->payload($payment);

        try {
            [$firstOutput, $secondOutput] = $this->runConcurrentWorkers($payload);

            $this->assertSame("ok\n", $firstOutput);
            $this->assertSame("ok\n", $secondOutput);
            $this->assertSame(1, WebhookEvent::query()
                ->where('provider_event_id', (string) $payload['id'])
                ->count());
            $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
            $this->assertSame('CONFIRMED', $booking->fresh()->status);
            $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
            $this->assertSame(2, $ticketType->fresh()->sold_quantity);
            $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
            $this->assertSame(1, $booking->statusHistories()
                ->where('to_status', 'CONFIRMED')
                ->count());
        } finally {
            $this->deleteWebhookFixture($booking->id, $payment->id);
        }
    }

    private function postWebhook(array $payload)
    {
        return $this->postJson('/api/v1/webhooks/sepay', $payload, [
            'Authorization' => 'Apikey sepay-production-test-key',
        ]);
    }

    private function payload(?Payment $payment = null, array $overrides = []): array
    {
        $reference = $payment?->transfer_content ?? 'ETB'.strtoupper(str_repeat('A', 32));

        return array_replace([
            'id' => 900001,
            'gateway' => 'Vietcombank',
            'transactionDate' => now('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'),
            'accountNumber' => '1234567890',
            'subAccount' => '',
            'code' => $reference,
            'content' => $reference.' thanh toan ve',
            'transferType' => 'in',
            'description' => 'EVENT BOOKING PAYMENT',
            'transferAmount' => 200000,
            'accumulated' => 5000000,
            'referenceCode' => 'FT900001',
        ], $overrides);
    }

    private function runConcurrentWorkers(array $payload): array
    {
        $encoded = base64_encode(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ));
        $command = [
            PHP_BINARY,
            base_path('tests/Concurrency/sepay_webhook_worker.php'),
            $encoded,
        ];
        $environment = array_merge(
            IsolatedTestDatabase::environmentForWorkers(),
            [
                'SEPAY_ENABLED' => 'true',
                'SEPAY_BANK_CODE' => (string) config('services.sepay.bank_code'),
                'SEPAY_GATEWAY' => (string) config('services.sepay.gateway'),
                'SEPAY_ACCOUNT_NUMBER' => (string) config('services.sepay.account_number'),
                'SEPAY_ACCOUNT_NAME' => (string) config('services.sepay.account_name'),
            ]
        );
        $processes = [];

        for ($worker = 0; $worker < 2; $worker++) {
            $pipes = [];
            $process = proc_open($command, [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path(), $environment);

            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $outputs = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame(0, $exitCode, $stderr);
            $outputs[] = $stdout;
        }

        return $outputs;
    }

    private function deleteWebhookFixture(int $bookingId, int $paymentId): void
    {
        DB::transaction(function () use ($bookingId, $paymentId): void {
            $booking = Booking::query()->find($bookingId);
            if ($booking === null) {
                return;
            }

            $eventId = $booking->event_id;
            $userId = $booking->user_id;
            $adminId = Event::query()->whereKey($eventId)->value('created_by');

            Ticket::query()->where('booking_id', $bookingId)->delete();
            WebhookEvent::query()->where('payment_id', $paymentId)->delete();
            Payment::query()->whereKey($paymentId)->delete();
            $booking->statusHistories()->delete();
            $booking->bookingItems()->delete();
            $booking->delete();
            TicketType::query()->where('event_id', $eventId)->delete();
            Event::query()->whereKey($eventId)->delete();
            User::query()->whereKey($userId)->delete();
            if ($adminId !== null && $adminId !== $userId) {
                User::query()->whereKey($adminId)->delete();
            }
        });
    }

    private function createPayableBooking(array $bookingOverrides = []): array
    {
        $owner = User::forceCreate([
            'name' => 'Webhook User',
            'email' => 'webhook-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ]);
        $admin = User::forceCreate([
            'name' => 'Webhook Admin',
            'email' => 'webhook-admin-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'admin',
        ]);
        $event = Event::forceCreate([
            'name' => 'Webhook Event',
            'slug' => 'webhook-event-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'location' => 'Test venue',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(11),
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
            'status' => 'PUBLISHED',
            'created_by' => $admin->id,
        ]);
        $ticketType = TicketType::forceCreate([
            'event_id' => $event->id,
            'name' => 'General',
            'price' => '100000.00',
            'total_quantity' => 10,
            'reserved_quantity' => 2,
            'sold_quantity' => 0,
            'status' => 'ACTIVE',
        ]);
        $booking = Booking::forceCreate(array_replace([
            'code' => 'BK-WEBHOOK-'.strtoupper(bin2hex(random_bytes(8))),
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'status' => 'PENDING_PAYMENT',
            'total_amount' => '200000.00',
            'expires_at' => Carbon::now('UTC')->addMinutes(15),
            'confirmed_at' => null,
            'cancelled_at' => null,
        ], $bookingOverrides));
        BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 2,
            'unit_price' => '100000.00',
            'subtotal' => '200000.00',
        ]);
        $payment = Payment::forceCreate([
            'booking_id' => $booking->id,
            'transaction_code' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'transfer_content' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'provider' => 'sepay',
            'amount' => '200000.00',
            'status' => PaymentStatus::PENDING->value,
            'expires_at' => $booking->expires_at,
            'bank_code' => 'Vietcombank',
            'account_number' => '1234567890',
            'account_name' => 'EVENT TICKET BOOKING',
        ]);

        return [$payment, $booking, $ticketType];
    }
}
