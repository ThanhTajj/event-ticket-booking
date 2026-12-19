<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class ReconcileLegacyPendingPaymentsTest extends TestCase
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

    public function test_reconciles_expired_and_cancelled_pending_payments_without_touching_bookings_or_inventory(): void
    {
        [$expiredBooking, $expiredTicketType] = $this->createBookingWithItem(BookingStatus::EXPIRED->value, 2);
        $expiredPayment = $this->createPayment($expiredBooking, PaymentStatus::PENDING->value);

        [$cancelledBooking, $cancelledTicketType] = $this->createBookingWithItem(BookingStatus::CANCELLED->value, 3);
        $cancelledPayment = $this->createPayment($cancelledBooking, PaymentStatus::PENDING->value);

        $this->artisan('payments:reconcile-legacy-pending', ['--chunk' => 1])
            ->expectsOutputToContain('scanned=2, eligible=2, updated=2, skipped=0')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::FAILED, $expiredPayment->fresh()->status);
        $this->assertSame(PaymentStatus::FAILED, $cancelledPayment->fresh()->status);

        // Bookings, inventory, items, and status histories must remain untouched
        $this->assertSame(BookingStatus::EXPIRED->value, $expiredBooking->fresh()->status);
        $this->assertSame(BookingStatus::CANCELLED->value, $cancelledBooking->fresh()->status);
        $this->assertSame(2, $expiredTicketType->fresh()->reserved_quantity);
        $this->assertSame(0, $expiredTicketType->fresh()->sold_quantity);
        $this->assertSame(3, $cancelledTicketType->fresh()->reserved_quantity);
        $this->assertSame(0, $cancelledTicketType->fresh()->sold_quantity);
        $this->assertSame(1, $expiredBooking->bookingItems()->count());
        $this->assertSame(1, $cancelledBooking->bookingItems()->count());
        $this->assertSame(0, $expiredBooking->statusHistories()->count());
        $this->assertSame(0, $cancelledBooking->statusHistories()->count());
    }

    public function test_does_not_modify_non_pending_or_active_pending_payments(): void
    {
        [$expiredSucceededBooking] = $this->createBookingWithItem(BookingStatus::EXPIRED->value, 1);
        $succeededPayment = $this->createPayment($expiredSucceededBooking, PaymentStatus::SUCCEEDED->value);

        [$cancelledRefundPendingBooking] = $this->createBookingWithItem(BookingStatus::CANCELLED->value, 1);
        $refundPendingPayment = $this->createPayment($cancelledRefundPendingBooking, PaymentStatus::REFUND_PENDING->value);

        [$cancelledRefundedBooking] = $this->createBookingWithItem(BookingStatus::CANCELLED->value, 1);
        $refundedPayment = $this->createPayment($cancelledRefundedBooking, PaymentStatus::REFUNDED->value);

        [$activeBooking] = $this->createBookingWithItem(BookingStatus::PENDING_PAYMENT->value, 1);
        $activePendingPayment = $this->createPayment($activeBooking, PaymentStatus::PENDING->value);

        $this->artisan('payments:reconcile-legacy-pending')
            ->expectsOutputToContain('scanned=0, eligible=0, updated=0, skipped=0')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::SUCCEEDED, $succeededPayment->fresh()->status);
        $this->assertSame(PaymentStatus::REFUND_PENDING, $refundPendingPayment->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, $refundedPayment->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $activePendingPayment->fresh()->status);
    }

    public function test_dry_run_previews_eligible_records_without_modifying_them(): void
    {
        [$expiredBooking] = $this->createBookingWithItem(BookingStatus::EXPIRED->value, 1);
        $expiredPayment = $this->createPayment($expiredBooking, PaymentStatus::PENDING->value);

        [$cancelledBooking] = $this->createBookingWithItem(BookingStatus::CANCELLED->value, 1);
        $cancelledPayment = $this->createPayment($cancelledBooking, PaymentStatus::PENDING->value);

        $this->artisan('payments:reconcile-legacy-pending', ['--dry-run' => true])
            ->expectsOutputToContain("Payment #{$expiredPayment->id} / Booking #{$expiredBooking->id}")
            ->expectsOutputToContain("Payment #{$cancelledPayment->id} / Booking #{$cancelledBooking->id}")
            ->expectsOutputToContain('scanned=2, eligible=2, updated=0, skipped=0')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::PENDING, $expiredPayment->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $cancelledPayment->fresh()->status);
    }

    public function test_rerunning_command_is_idempotent(): void
    {
        [$expiredBooking] = $this->createBookingWithItem(BookingStatus::EXPIRED->value, 1);
        $expiredPayment = $this->createPayment($expiredBooking, PaymentStatus::PENDING->value);

        $this->artisan('payments:reconcile-legacy-pending')
            ->expectsOutputToContain('scanned=1, eligible=1, updated=1, skipped=0')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::FAILED, $expiredPayment->fresh()->status);

        $this->artisan('payments:reconcile-legacy-pending')
            ->expectsOutputToContain('scanned=0, eligible=0, updated=0, skipped=0')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::FAILED, $expiredPayment->fresh()->status);
    }

    public function test_limit_and_invalid_options(): void
    {
        [$b1] = $this->createBookingWithItem(BookingStatus::EXPIRED->value, 1);
        $p1 = $this->createPayment($b1, PaymentStatus::PENDING->value);
        [$b2] = $this->createBookingWithItem(BookingStatus::EXPIRED->value, 1);
        $p2 = $this->createPayment($b2, PaymentStatus::PENDING->value);

        $this->artisan('payments:reconcile-legacy-pending', ['--chunk' => 0])
            ->assertFailed();

        $this->artisan('payments:reconcile-legacy-pending', ['--limit' => 0])
            ->assertFailed();

        $this->artisan('payments:reconcile-legacy-pending', ['--chunk' => 1, '--limit' => 1])
            ->expectsOutputToContain('scanned=1, eligible=1, updated=1, skipped=0')
            ->assertSuccessful();

        $this->assertSame(PaymentStatus::FAILED, $p1->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $p2->fresh()->status);
    }

    public function test_concurrent_reconciliation_and_sepay_webhook_never_overwrite_succeeded_payment(): void
    {
        DB::commit();
        $this->testTransactionStarted = false;

        [$booking, $ticketType] = $this->createBookingWithItem(BookingStatus::EXPIRED->value, 0, [
            'total_amount' => '200000.00',
            'expires_at' => Carbon::now('UTC')->subMinute(),
        ]);
        $payment = $this->createPayment($booking, PaymentStatus::PENDING->value, [
            'amount' => '200000.00',
        ]);
        $payload = [
            'id' => 910001,
            'gateway' => 'Vietcombank',
            'transactionDate' => now('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'),
            'accountNumber' => '1234567890',
            'subAccount' => '',
            'code' => $payment->transfer_content,
            'content' => $payment->transfer_content.' thanh toan ve tre',
            'transferType' => 'in',
            'description' => 'EVENT BOOKING PAYMENT',
            'transferAmount' => 200000,
            'accumulated' => 5000000,
            'referenceCode' => 'FT910001',
        ];

        try {
            $encodedPayload = base64_encode(json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ));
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

            $commands = [
                [
                    PHP_BINARY,
                    base_path('tests/Concurrency/reconcile_legacy_pending_worker.php'),
                    (string) $payment->id,
                    (string) $booking->id,
                ],
                [
                    PHP_BINARY,
                    base_path('tests/Concurrency/sepay_webhook_worker.php'),
                    $encodedPayload,
                ],
            ];

            $processes = [];
            foreach ($commands as $command) {
                $pipes = [];
                $process = proc_open($command, [
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path(), $environment);
                $this->assertIsResource($process);
                $processes[] = [$process, $pipes];
            }

            foreach ($processes as [$process, $pipes]) {
                stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exitCode = proc_close($process);
                $this->assertSame(0, $exitCode, $stderr);
            }

            // Regardless of which worker acquired the booking lock first:
            // - If reconcile won first: Payment FAILED -> webhook still sets SUCCEEDED + Booking PAYMENT_REVIEW.
            // - If webhook won first: Payment SUCCEEDED + Booking PAYMENT_REVIEW -> reconcile skips.
            $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
            $this->assertSame(BookingStatus::PAYMENT_REVIEW->value, $booking->fresh()->status);
            $this->assertSame(0, $ticketType->fresh()->sold_quantity);
            $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
        } finally {
            DB::transaction(function () use ($booking, $payment): void {
                $eventId = $booking->event_id;
                $userId = $booking->user_id;
                $adminId = Event::query()->whereKey($eventId)->value('created_by');

                Ticket::query()->where('booking_id', $booking->id)->delete();
                WebhookEvent::query()->where('payment_id', $payment->id)->delete();
                Payment::query()->whereKey($payment->id)->delete();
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
    }

    /**
     * @return array{0: Booking, 1: TicketType}
     */
    private function createBookingWithItem(
        string $status,
        int $reservedQuantity,
        array $bookingOverrides = []
    ): array {
        $owner = User::forceCreate([
            'name' => 'Reconcile User',
            'email' => 'reconcile-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ]);
        $admin = User::forceCreate([
            'name' => 'Reconcile Admin',
            'email' => 'reconcile-admin-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'admin',
        ]);
        $event = Event::forceCreate([
            'name' => 'Reconcile Event',
            'slug' => 'reconcile-event-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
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
            'reserved_quantity' => $reservedQuantity,
            'sold_quantity' => 0,
            'status' => 'ACTIVE',
        ]);
        $booking = Booking::forceCreate(array_replace([
            'code' => 'BK-REC-'.strtoupper(bin2hex(random_bytes(6))),
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'status' => $status,
            'total_amount' => '100000.00',
            'expires_at' => $status === BookingStatus::EXPIRED->value
                ? Carbon::now('UTC')->subMinute()
                : Carbon::now('UTC')->addMinutes(15),
            'confirmed_at' => null,
            'cancelled_at' => $status === BookingStatus::CANCELLED->value
                ? Carbon::now('UTC')->subMinute()
                : null,
        ], $bookingOverrides));
        BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 1,
            'unit_price' => '100000.00',
            'subtotal' => '100000.00',
        ]);

        return [$booking, $ticketType];
    }

    private function createPayment(Booking $booking, string $status, array $overrides = []): Payment
    {
        $reference = 'ETB'.strtoupper(bin2hex(random_bytes(16)));

        return Payment::forceCreate(array_replace([
            'booking_id' => $booking->id,
            'transaction_code' => $reference,
            'transfer_content' => $reference,
            'provider' => 'sepay',
            'amount' => $booking->total_amount,
            'status' => $status,
            'expires_at' => $booking->expires_at,
            'bank_code' => 'Vietcombank',
            'account_number' => '1234567890',
            'account_name' => 'EVENT TICKET BOOKING',
        ], $overrides));
    }
}
