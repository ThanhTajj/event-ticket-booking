<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Exceptions\BookingConflictException;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Payment;
use App\Models\TicketType;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class BookingExpirationTest extends TestCase
{
    private const TEST_DATABASE = 'event_ticket_booking_relationship_test';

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

    public function test_pending_booking_expires_and_restores_inventory_and_history(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 3]);
        $booking = $this->createBooking($user, $event, 'PENDING_PAYMENT', now()->subMinute());
        $this->createItem($booking, $ticketType, 2);

        $expired = app(BookingService::class)->expireExpiredBookings(100);

        $this->assertSame(1, $expired);
        $this->assertSame('EXPIRED', $booking->fresh()->status);
        $this->assertSame(1, $ticketType->fresh()->reserved_quantity);
        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'from_status' => 'PENDING_PAYMENT',
            'to_status' => 'EXPIRED',
            'reason' => 'Booking expired after the payment deadline.',
        ]);
    }

    public function test_booking_at_exact_expiration_boundary_is_expired(): void
    {
        $now = Carbon::parse('2027-01-01 12:00:00.000000', 'UTC');
        $this->travelTo($now);
        $user = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 1]);
        $booking = $this->createBooking($user, $event, 'PENDING_PAYMENT', $now);
        $this->createItem($booking, $ticketType, 1);

        $expired = app(BookingService::class)->expireExpiredBookings();

        $this->assertSame(1, $expired);
        $this->assertSame('EXPIRED', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
    }

    public function test_multiple_ticket_types_restore_their_exact_quantities(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent();
        $general = $this->createTicketType($event, ['reserved_quantity' => 5]);
        $vip = $this->createTicketType($event, ['reserved_quantity' => 3]);
        $booking = $this->createBooking($user, $event, 'PENDING_PAYMENT', now()->subMinute());
        $this->createItem($booking, $general, 2);
        $this->createItem($booking, $vip, 1);

        app(BookingService::class)->expireExpiredBookings();

        $this->assertSame(3, $general->fresh()->reserved_quantity);
        $this->assertSame(2, $vip->fresh()->reserved_quantity);
    }

    public function test_confirmed_and_cancelled_bookings_are_unaffected_and_expiration_is_idempotent(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 2]);
        $confirmed = $this->createBooking($user, $event, 'CONFIRMED', now()->subMinute());
        $cancelled = $this->createBooking($user, $event, 'CANCELLED', now()->subMinute());
        $expired = $this->createBooking($user, $event, 'PENDING_PAYMENT', now()->subMinute());
        $this->createItem($expired, $ticketType, 2);

        $service = app(BookingService::class);
        $this->assertSame(1, $service->expireExpiredBookings());
        $this->assertSame(0, $service->expireExpiredBookings());
        $this->assertSame('CONFIRMED', $confirmed->fresh()->status);
        $this->assertSame('CANCELLED', $cancelled->fresh()->status);
        $this->assertSame('EXPIRED', $expired->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertDatabaseCount('booking_status_histories', 1);
    }

    public function test_expired_booking_cannot_be_cancelled(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $owner = $this->createUser();
        $event = $this->createEvent();
        $booking = $this->createBooking($owner, $event, 'PENDING_PAYMENT', now()->subMinute());
        $pending = $this->createPayment($booking, PaymentStatus::PENDING->value);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('code', 'BOOKING_NOT_CANCELLABLE');

        $this->assertSame('EXPIRED', $booking->fresh()->status);
        $this->assertSame(PaymentStatus::FAILED, $pending->fresh()->status);
    }

    public function test_expiring_booking_marks_only_pending_payments_as_failed(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 2]);
        $booking = $this->createBooking($user, $event, 'PENDING_PAYMENT', now()->subMinute());
        $this->createItem($booking, $ticketType, 2);

        $pending = $this->createPayment($booking, PaymentStatus::PENDING->value);
        $succeeded = $this->createPayment($booking, PaymentStatus::SUCCEEDED->value);
        $refundPending = $this->createPayment($booking, PaymentStatus::REFUND_PENDING->value);
        $refunded = $this->createPayment($booking, PaymentStatus::REFUNDED->value);

        $this->artisan('bookings:expire', ['--limit' => 100])
            ->assertSuccessful();

        $this->assertSame('EXPIRED', $booking->fresh()->status);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(PaymentStatus::FAILED, $pending->fresh()->status);
        $this->assertSame(PaymentStatus::SUCCEEDED, $succeeded->fresh()->status);
        $this->assertSame(PaymentStatus::REFUND_PENDING, $refundPending->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, $refunded->fresh()->status);
    }

    public function test_history_failure_rolls_back_booking_and_inventory(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 2]);
        $booking = $this->createBooking($user, $event, 'PENDING_PAYMENT', now()->subMinute());
        $this->createItem($booking, $ticketType, 2);
        $pending = $this->createPayment($booking, PaymentStatus::PENDING->value);

        $failingService = new class extends BookingService
        {
            protected function recordStatusHistory(Booking $booking, array $attributes): void
            {
                throw new QueryException(
                    'mysql',
                    'insert into booking_status_histories',
                    [],
                    new RuntimeException('Forced booking expiration history failure')
                );
            }
        };
        app()->instance(BookingService::class, $failingService);

        $failureOccurred = false;
        try {
            $failingService->expireExpiredBookings();
        } catch (QueryException $exception) {
            $failureOccurred = true;
            $this->assertStringContainsString('Forced booking expiration history', $exception->getMessage());
        }

        $this->assertTrue($failureOccurred, 'The expected database history failure did not occur.');
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(PaymentStatus::PENDING, $pending->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
        $this->assertDatabaseCount('booking_status_histories', 0);
    }

    public function test_inventory_inconsistency_is_not_silently_ignored(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 1]);
        $booking = $this->createBooking($user, $event, 'PENDING_PAYMENT', now()->subMinute());
        $this->createItem($booking, $ticketType, 2);

        $failureOccurred = false;
        try {
            app(BookingService::class)->expireExpiredBookings();
        } catch (BookingConflictException $exception) {
            $failureOccurred = true;
            $this->assertStringContainsString('Reserved inventory is lower', $exception->getMessage());
        }

        $this->assertTrue($failureOccurred, 'The inventory inconsistency was not detected.');
        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertSame(1, $ticketType->fresh()->reserved_quantity);
        $this->assertDatabaseCount('booking_status_histories', 0);
    }

    private function createUser(): User
    {
        return User::forceCreate([
            'name' => 'Expiration Test User',
            'email' => 'expiration-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ]);
    }

    private function createEvent(): Event
    {
        $admin = User::forceCreate([
            'name' => 'Expiration Admin',
            'email' => 'expiration-admin-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'admin',
        ]);

        return Event::forceCreate([
            'name' => 'Expiration Event',
            'slug' => 'expiration-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'location' => 'Test venue',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(11),
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
            'status' => 'PUBLISHED',
            'created_by' => $admin->id,
        ]);
    }

    private function createTicketType(Event $event, array $overrides = []): TicketType
    {
        return TicketType::forceCreate(array_merge([
            'event_id' => $event->id,
            'name' => 'General',
            'price' => 10,
            'total_quantity' => 10,
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
            'sale_start_at' => null,
            'sale_end_at' => null,
            'status' => 'ACTIVE',
        ], $overrides));
    }

    private function createBooking(User $user, Event $event, string $status, Carbon $expiresAt): Booking
    {
        return Booking::forceCreate([
            'code' => 'BK-EXP-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => $status,
            'total_amount' => '20.00',
            'expires_at' => $expiresAt,
            'confirmed_at' => null,
            'cancelled_at' => null,
        ]);
    }

    private function createItem(Booking $booking, TicketType $ticketType, int $quantity): BookingItem
    {
        return BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => $quantity,
            'unit_price' => '10.00',
            'subtotal' => number_format(10 * $quantity, 2, '.', ''),
        ]);
    }

    private function createPayment(Booking $booking, string $status): Payment
    {
        $reference = 'ETB'.strtoupper(bin2hex(random_bytes(16)));

        return Payment::forceCreate([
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
        ]);
    }

    private function requiredTestSetting(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new RuntimeException("Missing required isolated database setting: {$name}.");
        }

        return $value;
    }
}
