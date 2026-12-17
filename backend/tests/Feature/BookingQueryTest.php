<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class BookingQueryTest extends TestCase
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
            throw new RuntimeException('Booking query tests require the isolated local test database.');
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
            throw new RuntimeException('Booking query tests must use the MySQL driver.');
        }

        $actualDatabase = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;
        if ($actualDatabase !== self::TEST_DATABASE) {
            throw new RuntimeException('Booking query tests connected to an unexpected database.');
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

    public function test_guest_cannot_access_list_or_detail(): void
    {
        $this->getJson('/api/v1/bookings')->assertUnauthorized();
        $this->getJson('/api/v1/bookings/missing')->assertUnauthorized();
    }

    public function test_list_is_scoped_to_owner_and_supports_pagination(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $event = $this->createEvent();

        $older = $this->createBooking($user, $event, 'BK-OLDER-'.$this->runIdentifier, now()->subHour());
        $newer = $this->createBooking($user, $event, 'BK-NEWER-'.$this->runIdentifier, now());
        $this->createBooking($other, $event, 'BK-OTHER-'.$this->runIdentifier, now()->addHour());

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.from', 1)
            ->assertJsonPath('data.pagination.to', 1)
            ->assertJsonPath('data.bookings.0.id', $newer->id)
            ->assertJsonMissing(['code' => $older->code])
            ->assertJsonMissing(['code' => 'BK-OTHER-'.$this->runIdentifier]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.bookings.0.id', $older->id);
    }

    public function test_empty_list_and_invalid_pagination(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings')
            ->assertOk()
            ->assertJsonCount(0, 'data.bookings')
            ->assertJsonPath('data.pagination.total', 0);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings?page=0')
            ->assertUnprocessable();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings?per_page=101')
            ->assertUnprocessable();

        $this->getJson('/api/v1/bookings?page=invalid')->assertUnprocessable();
        $this->getJson('/api/v1/bookings?per_page=-1')->assertUnprocessable();
    }

    public function test_user_id_client_input_is_not_accepted(): void
    {
        $user = $this->createUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings?user_id=999')
            ->assertUnprocessable();
    }

    public function test_owner_can_view_detail_with_items_history_and_safe_payment(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent();
        $booking = $this->createBooking($user, $event, 'BK-DETAIL-'.$this->runIdentifier, now(), [
            'status' => 'CONFIRMED',
            'total_amount' => '55.50',
        ]);

        $ticketType = TicketType::forceCreate([
            'event_id' => $event->id,
            'name' => 'VIP',
            'description' => 'VIP entry',
            'price' => 19.99,
            'total_quantity' => 20,
            'reserved_quantity' => 0,
            'sold_quantity' => 2,
            'sale_start_at' => null,
            'sale_end_at' => null,
            'status' => 'ACTIVE',
        ]);
        $item = BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 2,
            'unit_price' => '19.99',
            'subtotal' => '39.98',
        ]);
        $booking->statusHistories()->forceCreate([
            'from_status' => null,
            'to_status' => 'PENDING_PAYMENT',
            'reason' => 'Booking created.',
            'created_at' => now()->subMinute(),
        ]);
        $booking->statusHistories()->forceCreate([
            'from_status' => 'PENDING_PAYMENT',
            'to_status' => 'CONFIRMED',
            'reason' => 'Payment succeeded.',
            'created_at' => now(),
        ]);

        Payment::forceCreate([
            'booking_id' => $booking->id,
            'transaction_code' => 'TX-'.$this->runIdentifier,
            'provider' => 'MOCK',
            'provider_transaction_id' => 'SECRET-'.$this->runIdentifier,
            'amount' => '55.50',
            'status' => 'SUCCEEDED',
            'paid_at' => now(),
        ]);
        Ticket::forceCreate([
            'booking_id' => $booking->id,
            'booking_item_id' => $item->id,
            'ticket_code' => 'TICKET-'.$this->runIdentifier,
            'status' => 'ISSUED',
            'issued_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/bookings/'.$booking->code)
            ->assertOk()
            ->assertJsonPath('data.booking.code', $booking->code)
            ->assertJsonPath('data.booking.event.id', $event->id)
            ->assertJsonPath('data.booking.total_amount', '55.50')
            ->assertJsonPath('data.booking.booking_items.0.ticket_type_name', 'VIP')
            ->assertJsonPath('data.booking.booking_items.0.unit_price_snapshot', '19.99')
            ->assertJsonPath('data.booking.booking_items.0.subtotal', '39.98')
            ->assertJsonCount(2, 'data.booking.status_history')
            ->assertJsonCount(1, 'data.booking.tickets')
            ->assertJsonCount(1, 'data.booking.payments')
            ->assertJsonMissingPath('data.booking.payments.0.transaction_code')
            ->assertJsonMissingPath('data.booking.payments.0.provider_transaction_id');
    }

    public function test_user_cannot_view_other_user_booking_and_admin_can(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $admin = $this->createUser(['role' => 'admin']);
        $event = $this->createEvent();
        $booking = $this->createBooking($owner, $event, 'BK-AUTH-'.$this->runIdentifier, now());

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/bookings/'.$booking->id)
            ->assertNotFound();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bookings/'.$booking->id)
            ->assertOk()
            ->assertJsonPath('data.booking.id', $booking->id);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/bookings/not-found')
            ->assertNotFound();
    }

    private function createUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'name' => 'Booking Query User',
            'email' => bin2hex(random_bytes(8)).'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ], $overrides));
    }

    private function createEvent(): Event
    {
        $admin = $this->createUser(['role' => 'admin']);

        return Event::forceCreate([
            'name' => 'Query Event',
            'slug' => 'query-event-'.$this->runIdentifier,
            'description' => 'Query test event.',
            'location' => 'Test venue',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(11),
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
            'status' => 'PUBLISHED',
            'created_by' => $admin->id,
        ]);
    }

    private function createBooking(User $user, Event $event, string $code, $createdAt, array $overrides = []): Booking
    {
        $booking = Booking::forceCreate(array_merge([
            'code' => $code,
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => 'PENDING_PAYMENT',
            'total_amount' => '10.00',
            'expires_at' => now()->addMinutes(15),
            'confirmed_at' => null,
            'cancelled_at' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ], $overrides));

        return $booking;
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
