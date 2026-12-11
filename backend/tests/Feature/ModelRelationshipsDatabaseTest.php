<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BookingStatusHistory;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\IdempotencyKey;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class ModelRelationshipsDatabaseTest extends TestCase
{
    private const TEST_DATABASE = 'event_ticket_booking_relationship_test';

    private string $runIdentifier;
    private bool $testTransactionStarted = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runIdentifier = bin2hex(random_bytes(6));

        $host = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_HOST');
        $port = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_PORT');
        $database = $this->requiredTestSetting('RELATIONSHIP_TEST_DB_DATABASE');

        if ($host !== '127.0.0.1' || $database !== self::TEST_DATABASE || ! ctype_digit($port)) {
            throw new RuntimeException('Relationship tests require the isolated local test database.');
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
            throw new RuntimeException('Relationship tests must use the MySQL driver.');
        }

        $actualDatabase = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;

        if ($actualDatabase !== self::TEST_DATABASE) {
            throw new RuntimeException('Relationship tests connected to an unexpected database.');
        }

        DB::beginTransaction();
        $this->testTransactionStarted = true;
    }

    protected function tearDown(): void
    {
        if ($this->testTransactionStarted) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_business_relationships_resolve_records_from_the_isolated_database(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(
            self::TEST_DATABASE,
            DB::selectOne('SELECT DATABASE() AS database_name')->database_name
        );

        $user = User::forceCreate([
            'name' => 'Relationship Test User',
            'email' => "relationship-test-{$this->runIdentifier}@example.test",
            'password' => 'test-password',
        ]);

        $event = $this->createEvent($user, "relationship-event-{$this->runIdentifier}");
        $secondEvent = $this->createEvent($user, "relationship-event-two-{$this->runIdentifier}");

        $ticketType = TicketType::forceCreate([
            'event_id' => $event->id,
            'name' => 'General Admission',
            'price' => 15.00,
            'total_quantity' => 20,
        ]);
        $secondTicketType = TicketType::forceCreate([
            'event_id' => $event->id,
            'name' => 'Balcony',
            'price' => 25.00,
            'total_quantity' => 10,
        ]);

        $booking = $this->createBooking($user, $event, "REL-BOOKING-1-{$this->runIdentifier}");
        $secondBooking = $this->createBooking($user, $event, "REL-BOOKING-2-{$this->runIdentifier}");

        $bookingItem = $this->createBookingItem($booking, $ticketType, 2, 30.00);
        $secondBookingItem = $this->createBookingItem($booking, $secondTicketType, 1, 25.00);
        $otherBookingItem = $this->createBookingItem($secondBooking, $ticketType, 1, 15.00);

        $payment = $this->createPayment($booking, "REL-PAYMENT-1-{$this->runIdentifier}");
        $secondPayment = $this->createPayment($booking, "REL-PAYMENT-2-{$this->runIdentifier}");
        $webhookEvent = $this->createWebhookEvent($payment, "REL-WEBHOOK-1-{$this->runIdentifier}");
        $secondWebhookEvent = $this->createWebhookEvent($payment, "REL-WEBHOOK-2-{$this->runIdentifier}");

        $ticket = $this->createTicket($booking, $bookingItem, "REL-TICKET-1-{$this->runIdentifier}");
        $secondTicket = $this->createTicket($booking, $bookingItem, "REL-TICKET-2-{$this->runIdentifier}");
        $thirdTicket = $this->createTicket($booking, $secondBookingItem, "REL-TICKET-3-{$this->runIdentifier}");

        $checkIn = CheckIn::forceCreate([
            'ticket_id' => $ticket->id,
            'checked_in_by' => $user->id,
            'checked_in_at' => now(),
        ]);

        $idempotencyKey = IdempotencyKey::forceCreate([
            'user_id' => $user->id,
            'key' => "relationship-test-key-{$this->runIdentifier}",
            'request_hash' => str_repeat('a', 64),
            'status' => 'COMPLETED',
        ]);
        $statusHistory = BookingStatusHistory::forceCreate([
            'booking_id' => $booking->id,
            'from_status' => null,
            'to_status' => 'PENDING_PAYMENT',
            'reason' => 'Relationship integration test',
            'created_at' => now(),
        ]);

        $this->assertSame(
            [$event->id, $secondEvent->id],
            $user->createdEvents()->orderBy('id')->pluck('id')->all()
        );
        $this->assertSame(
            [$booking->id, $secondBooking->id],
            $user->bookings()->orderBy('id')->pluck('id')->all()
        );
        $this->assertSame([$checkIn->id], $user->checkIns()->pluck('id')->all());
        $this->assertSame([$idempotencyKey->id], $user->idempotencyKeys()->pluck('id')->all());

        $this->assertTrue($event->creator()->firstOrFail()->is($user));
        $this->assertSame(
            [$ticketType->id, $secondTicketType->id],
            $event->ticketTypes()->orderBy('id')->pluck('id')->all()
        );
        $this->assertSame(
            [$booking->id, $secondBooking->id],
            $event->bookings()->orderBy('id')->pluck('id')->all()
        );
        $this->assertTrue($ticketType->event()->firstOrFail()->is($event));
        $this->assertSame(
            [$bookingItem->id, $otherBookingItem->id],
            $ticketType->bookingItems()->orderBy('id')->pluck('id')->all()
        );

        $this->assertTrue($booking->user()->firstOrFail()->is($user));
        $this->assertTrue($booking->event()->firstOrFail()->is($event));
        $this->assertSame(
            [$bookingItem->id, $secondBookingItem->id],
            $booking->bookingItems()->orderBy('id')->pluck('id')->all()
        );
        $this->assertSame(
            [$payment->id, $secondPayment->id],
            $booking->payments()->orderBy('id')->pluck('id')->all()
        );
        $this->assertSame(
            [$ticket->id, $secondTicket->id, $thirdTicket->id],
            $booking->tickets()->orderBy('id')->pluck('id')->all()
        );
        $this->assertSame([$statusHistory->id], $booking->statusHistories()->pluck('id')->all());

        $this->assertTrue($bookingItem->booking()->firstOrFail()->is($booking));
        $this->assertTrue($bookingItem->ticketType()->firstOrFail()->is($ticketType));
        $this->assertSame(
            [$ticket->id, $secondTicket->id],
            $bookingItem->tickets()->orderBy('id')->pluck('id')->all()
        );
        $this->assertTrue($payment->booking()->firstOrFail()->is($booking));
        $this->assertSame(
            [$webhookEvent->id, $secondWebhookEvent->id],
            $payment->webhookEvents()->orderBy('id')->pluck('id')->all()
        );
        $this->assertTrue($webhookEvent->payment()->firstOrFail()->is($payment));

        $this->assertTrue($ticket->booking()->firstOrFail()->is($booking));
        $this->assertTrue($ticket->bookingItem()->firstOrFail()->is($bookingItem));
        $this->assertTrue($ticket->checkIn()->firstOrFail()->is($checkIn));
        $this->assertNull($secondTicket->checkIn()->first());
        $this->assertTrue($checkIn->ticket()->firstOrFail()->is($ticket));
        $this->assertTrue($checkIn->user()->firstOrFail()->is($user));
        $this->assertTrue($idempotencyKey->user()->firstOrFail()->is($user));
        $this->assertTrue($statusHistory->booking()->firstOrFail()->is($booking));
    }

    private function requiredTestSetting(string $name): string
    {
        $value = getenv($name);

        if ($value === false || $value === '') {
            throw new RuntimeException("Missing required isolated database setting: {$name}.");
        }

        return $value;
    }

    private function createEvent(User $creator, string $slug): Event
    {
        return Event::forceCreate([
            'name' => 'Relationship Test Event',
            'slug' => $slug,
            'location' => 'Test venue',
            'start_at' => now()->addDay(),
            'end_at' => now()->addDays(2),
            'sale_start_at' => now()->subDay(),
            'sale_end_at' => now()->addDay(),
            'status' => 'PUBLISHED',
            'created_by' => $creator->id,
        ]);
    }

    private function createBooking(User $user, Event $event, string $code): Booking
    {
        return Booking::forceCreate([
            'code' => $code,
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => 'PENDING_PAYMENT',
            'total_amount' => 30.00,
            'expires_at' => now()->addHour(),
        ]);
    }

    private function createBookingItem(
        Booking $booking,
        TicketType $ticketType,
        int $quantity,
        float $subtotal
    ): BookingItem {
        return BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => $quantity,
            'unit_price' => $subtotal / $quantity,
            'subtotal' => $subtotal,
        ]);
    }

    private function createPayment(Booking $booking, string $transactionCode): Payment
    {
        return Payment::forceCreate([
            'booking_id' => $booking->id,
            'transaction_code' => $transactionCode,
            'provider' => 'mock',
            'amount' => 30.00,
            'status' => 'FAILED',
        ]);
    }

    private function createWebhookEvent(Payment $payment, string $providerEventId): WebhookEvent
    {
        return WebhookEvent::forceCreate([
            'payment_id' => $payment->id,
            'provider' => 'mock',
            'provider_event_id' => $providerEventId,
            'event_type' => 'payment.failed',
            'payload' => ['test' => true],
            'signature_valid' => true,
            'processing_status' => 'PROCESSED',
        ]);
    }

    private function createTicket(Booking $booking, BookingItem $bookingItem, string $ticketCode): Ticket
    {
        return Ticket::forceCreate([
            'booking_id' => $booking->id,
            'booking_item_id' => $bookingItem->id,
            'ticket_code' => $ticketCode,
            'status' => 'VALID',
            'issued_at' => now(),
        ]);
    }
}
