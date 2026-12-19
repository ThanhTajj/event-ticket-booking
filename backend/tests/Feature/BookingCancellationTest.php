<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Payment;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class BookingCancellationTest extends TestCase
{
    private const TEST_DATABASE = 'event_ticket_booking_relationship_test';

    private bool $testTransactionStarted = false;

    private string $previousDefaultConnection;

    private string $runIdentifier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runIdentifier = bin2hex(random_bytes(6));
        $this->previousDefaultConnection = config('database.default');

        $host = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_HOST');
        $port = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_PORT');
        $database = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_DATABASE');

        if ($host !== '127.0.0.1' || $database !== self::TEST_DATABASE || ! ctype_digit($port)) {
            throw new RuntimeException('Booking cancellation tests require the isolated local test database.');
        }

        $connection = config('database.connections.mysql');
        $connection['url'] = null;
        $connection['host'] = $host;
        $connection['port'] = $port;
        $connection['database'] = $database;
        $connection['username'] = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_USERNAME');
        $connection['password'] = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_PASSWORD');

        Config::set('database.connections.mysql', $connection);
        Config::set('database.default', 'mysql');
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');

        if (DB::connection()->getDriverName() !== 'mysql') {
            throw new RuntimeException('Booking cancellation tests must use the MySQL driver.');
        }

        DB::beginTransaction();
        $this->testTransactionStarted = true;
    }

    protected function tearDown(): void
    {
        if ($this->testTransactionStarted) {
            DB::rollBack();
        }

        DB::setDefaultConnection($this->previousDefaultConnection);
        Config::set('database.default', $this->previousDefaultConnection);
        parent::tearDown();
    }

    public function test_guest_cannot_cancel_booking(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();
        $booking = $this->createBooking($owner, $event);

        $this->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
            ->assertUnauthorized();
    }

    public function test_owner_can_cancel_pending_booking_and_release_one_ticket_type(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, [
            'total_quantity' => 10,
            'reserved_quantity' => 3,
            'sold_quantity' => 2,
        ]);
        $booking = $this->createBooking($owner, $event);
        $this->createItem($booking, $ticketType, 2);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/cancel')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.booking.id', $booking->id)
            ->assertJsonPath('data.booking.code', $booking->code)
            ->assertJsonPath('data.booking.status', 'CANCELLED')
            ->assertJsonPath('data.booking.total_amount', '20.00');

        $this->assertSame(1, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(10, $ticketType->fresh()->total_quantity);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'status' => 'CANCELLED',
        ]);
        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'from_status' => 'PENDING_PAYMENT',
            'to_status' => 'CANCELLED',
        ]);
    }

    public function test_other_user_and_admin_cannot_cancel_booking_owned_by_another_user(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $admin = $this->createUser(['role' => 'admin']);
        $event = $this->createEvent();
        $booking = $this->createBooking($owner, $event);

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
            ->assertNotFound();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/cancel')
            ->assertNotFound();
    }

    public function test_missing_booking_returns_not_found_and_user_id_is_rejected(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/bookings/missing/cancel')
            ->assertNotFound();

        $event = $this->createEvent();
        $booking = $this->createBooking($user, $event);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->id.'/cancel', ['user_id' => 999])
            ->assertUnprocessable();
    }

    public function test_non_pending_statuses_return_conflict(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();

        foreach (['CONFIRMED', 'EXPIRED', 'CANCELLED', 'PAYMENT_REVIEW'] as $status) {
            $booking = $this->createBooking($owner, $event, ['status' => $status]);

            $this->actingAs($owner, 'sanctum')
                ->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
                ->assertStatus(409)
                ->assertJsonPath('code', 'BOOKING_NOT_CANCELLABLE');
        }
    }

    public function test_multiple_ticket_types_release_their_own_quantities(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();
        $general = $this->createTicketType($event, ['reserved_quantity' => 5, 'sold_quantity' => 1]);
        $vip = $this->createTicketType($event, ['reserved_quantity' => 3, 'sold_quantity' => 2]);
        $booking = $this->createBooking($owner, $event);
        $this->createItem($booking, $general, 2);
        $this->createItem($booking, $vip, 1);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
            ->assertOk();

        $this->assertSame(3, $general->fresh()->reserved_quantity);
        $this->assertSame(1, $general->fresh()->sold_quantity);
        $this->assertSame(2, $vip->fresh()->reserved_quantity);
        $this->assertSame(2, $vip->fresh()->sold_quantity);
    }

    public function test_insufficient_reserved_inventory_rolls_back_booking(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 1]);
        $booking = $this->createBooking($owner, $event);
        $this->createItem($booking, $ticketType, 2);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_TICKETS');

        $this->assertSame('PENDING_PAYMENT', $booking->fresh()->status);
        $this->assertNull($booking->fresh()->cancelled_at);
        $this->assertSame(1, $ticketType->fresh()->reserved_quantity);
        $this->assertDatabaseCount('booking_status_histories', 0);
    }

    public function test_second_cancel_returns_conflict_without_releasing_twice(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 2]);
        $booking = $this->createBooking($owner, $event);
        $this->createItem($booking, $ticketType, 2);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
            ->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('code', 'BOOKING_NOT_CANCELLABLE');

        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
        $this->assertDatabaseCount('booking_status_histories', 1);
    }

    public function test_cancelling_booking_marks_only_pending_payments_as_failed(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 2]);
        $booking = $this->createBooking($owner, $event);
        $this->createItem($booking, $ticketType, 2);

        $pending = $this->createPayment($booking, PaymentStatus::PENDING->value);
        $succeeded = $this->createPayment($booking, PaymentStatus::SUCCEEDED->value);
        $refundPending = $this->createPayment($booking, PaymentStatus::REFUND_PENDING->value);
        $refunded = $this->createPayment($booking, PaymentStatus::REFUNDED->value);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.booking.status', 'CANCELLED');

        $this->assertSame(PaymentStatus::FAILED, $pending->fresh()->status);
        $this->assertSame(PaymentStatus::SUCCEEDED, $succeeded->fresh()->status);
        $this->assertSame(PaymentStatus::REFUND_PENDING, $refundPending->fresh()->status);
        $this->assertSame(PaymentStatus::REFUNDED, $refunded->fresh()->status);
    }

    public function test_insufficient_reserved_inventory_keeps_pending_payment_unchanged(): void
    {
        $owner = $this->createUser();
        $event = $this->createEvent();
        $ticketType = $this->createTicketType($event, ['reserved_quantity' => 1]);
        $booking = $this->createBooking($owner, $event);
        $this->createItem($booking, $ticketType, 2);
        $pending = $this->createPayment($booking, PaymentStatus::PENDING->value);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->id.'/cancel')
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_TICKETS');

        $this->assertSame(PaymentStatus::PENDING, $pending->fresh()->status);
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

    private function createUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => 'Cancellation User',
            'email' => 'cancel-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ], $overrides));
    }

    private function createEvent(): Event
    {
        $admin = $this->createUser(['role' => 'admin']);

        return Event::forceCreate([
            'name' => 'Cancellation Event',
            'slug' => 'cancel-event-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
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

    private function createBooking(User $user, Event $event, array $overrides = []): Booking
    {
        return Booking::forceCreate(array_merge([
            'code' => 'BK-CANCEL-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => 'PENDING_PAYMENT',
            'total_amount' => '20.00',
            'expires_at' => now()->addMinutes(15),
            'confirmed_at' => null,
            'cancelled_at' => null,
        ], $overrides));
    }

    private function createItem(Booking $booking, TicketType $ticketType, int $quantity): BookingItem
    {
        return BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => $quantity,
            'unit_price' => $ticketType->price,
            'subtotal' => number_format((float) $ticketType->price * $quantity, 2, '.', ''),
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
