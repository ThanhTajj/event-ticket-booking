<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class AdminSoldTicketManagementTest extends TestCase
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

    public function test_guest_and_non_admin_cannot_access_admin_sold_ticket_endpoints(): void
    {
        $this->getJson('/api/v1/admin/tickets')->assertUnauthorized();
        $this->getJson('/api/v1/admin/tickets/1')->assertUnauthorized();

        $user = $this->createUser('user');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/tickets')
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/tickets/1')
            ->assertForbidden();
    }

    public function test_admin_list_returns_only_genuinely_issued_tickets_without_creating_records(): void
    {
        $admin = $this->createUser('admin');
        $owner = $this->createUser('user', 'Nguyen Van An', 'an.nguyen@example.test');
        [$event, $ticketType] = $this->createEventWithType($admin, 'Music Night');

        $issuedTicket = $this->createTicketFixture($owner, $event, $ticketType, [
            'booking_status' => BookingStatus::CONFIRMED->value,
            'ticket_status' => 'VALID',
        ]);
        $this->createTicketFixture($owner, $event, $ticketType, [
            'booking_status' => BookingStatus::PENDING_PAYMENT->value,
        ]);
        $this->createTicketFixture($owner, $event, $ticketType, [
            'booking_status' => BookingStatus::CANCELLED->value,
        ]);
        $this->createTicketFixture($owner, $event, $ticketType, [
            'booking_status' => BookingStatus::EXPIRED->value,
        ]);
        $this->createTicketFixture($owner, $event, $ticketType, [
            'booking_status' => BookingStatus::PAYMENT_REVIEW->value,
        ]);

        // Booking without any issued ticket rows
        $emptyBooking = Booking::forceCreate([
            'code' => 'BK-EMPTY-'.strtoupper(bin2hex(random_bytes(6))),
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'status' => BookingStatus::PENDING_PAYMENT->value,
            'total_amount' => '250000.00',
            'expires_at' => now()->addMinutes(15),
        ]);
        BookingItem::forceCreate([
            'booking_id' => $emptyBooking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 1,
            'unit_price' => '250000.00',
            'subtotal' => '250000.00',
        ]);

        $ticketCountBefore = Ticket::query()->count();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/tickets')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $issuedTicket->id)
            ->assertJsonPath('data.tickets.0.ticket_code', $issuedTicket->ticket_code)
            ->assertJsonPath('data.tickets.0.status', 'VALID')
            ->assertJsonPath('data.tickets.0.is_checked_in', false)
            ->assertJsonPath('data.tickets.0.owner.id', $owner->id)
            ->assertJsonPath('data.tickets.0.owner.name', 'Nguyen Van An')
            ->assertJsonPath('data.tickets.0.owner.email', 'an.nguyen@example.test')
            ->assertJsonPath('data.tickets.0.event.id', $event->id)
            ->assertJsonPath('data.tickets.0.event.name', 'Music Night')
            ->assertJsonPath('data.tickets.0.ticket_type.id', $ticketType->id)
            ->assertJsonPath('data.tickets.0.ticket_type.name', $ticketType->name)
            ->assertJsonPath('data.pagination.total', 1);

        $response->assertJsonMissingPath('data.tickets.0.owner.password');
        $response->assertJsonMissingPath('data.tickets.0.owner.remember_token');
        $response->assertJsonMissingPath('data.tickets.0.owner.role');
        $response->assertJsonMissingPath('data.tickets.0.event.description');

        $this->assertSame($ticketCountBefore, Ticket::query()->count());
    }

    public function test_admin_list_supports_keyword_search_and_filters(): void
    {
        $admin = $this->createUser('admin');
        $alice = $this->createUser('user', 'Tran Minh Anh', 'anh.tran@example.test');
        $bob = $this->createUser('user', 'Le Quoc Bao', 'bao.le@example.test');

        [$eventOne, $vipType] = $this->createEventWithType($admin, 'Tech Summit', 'VIP');
        $stdType = $this->createTicketType($eventOne, 'Standard', '150000.00');
        [$eventTwo, $otherType] = $this->createEventWithType($admin, 'Jazz Festival', 'Early Bird');

        $ticketOne = $this->createTicketFixture($alice, $eventOne, $vipType, [
            'ticket_code' => 'TK-SEARCH-ALPHA-001',
            'ticket_status' => 'USED',
            'checked_in_by' => $admin,
        ]);
        $ticketTwo = $this->createTicketFixture($bob, $eventOne, $stdType, [
            'ticket_code' => 'TK-SEARCH-BETA-002',
            'ticket_status' => 'VALID',
        ]);
        $ticketThree = $this->createTicketFixture($bob, $eventTwo, $otherType, [
            'ticket_code' => 'TK-SEARCH-GAMMA-003',
            'ticket_status' => 'VOID',
        ]);

        $this->actingAs($admin, 'sanctum');

        // Keyword by ticket code
        $this->getJson('/api/v1/admin/tickets?keyword=ALPHA-001')
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ticketOne->id);

        // Keyword by owner name
        $this->getJson('/api/v1/admin/tickets?keyword=Quoc Bao')
            ->assertOk()
            ->assertJsonCount(2, 'data.tickets');

        // Keyword by owner email
        $this->getJson('/api/v1/admin/tickets?keyword=anh.tran@example.test')
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ticketOne->id);

        // Filter by event_id
        $this->getJson('/api/v1/admin/tickets?event_id='.$eventTwo->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ticketThree->id);

        // Filter by ticket_type_id
        $this->getJson('/api/v1/admin/tickets?ticket_type_id='.$stdType->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ticketTwo->id);

        // Filter by ticket status
        $this->getJson('/api/v1/admin/tickets?status=VOID')
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ticketThree->id);

        // Filter by check_in_status
        $this->getJson('/api/v1/admin/tickets?check_in_status=CHECKED_IN')
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ticketOne->id)
            ->assertJsonPath('data.tickets.0.is_checked_in', true)
            ->assertJsonPath('data.tickets.0.check_in.checked_in_by.id', $admin->id);

        $this->getJson('/api/v1/admin/tickets?check_in_status=NOT_CHECKED_IN')
            ->assertOk()
            ->assertJsonCount(2, 'data.tickets');

        // Combined filters
        $this->getJson('/api/v1/admin/tickets?event_id='.$eventOne->id.'&check_in_status=NOT_CHECKED_IN&status=VALID')
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ticketTwo->id);
    }

    public function test_admin_list_pagination_and_query_validation(): void
    {
        $admin = $this->createUser('admin');
        $owner = $this->createUser('user');
        [$event, $ticketType] = $this->createEventWithType($admin, 'Pagination Event');

        $first = $this->createTicketFixture($owner, $event, $ticketType, [
            'issued_at' => now()->subMinutes(2),
        ]);
        $second = $this->createTicketFixture($owner, $event, $ticketType, [
            'issued_at' => now()->subMinute(),
        ]);

        $this->actingAs($admin, 'sanctum');

        $pageOne = $this->getJson('/api/v1/admin/tickets?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.from', 1)
            ->assertJsonPath('data.pagination.to', 1)
            ->json('data.tickets.0.id');

        $pageTwo = $this->getJson('/api/v1/admin/tickets?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2)
            ->json('data.tickets.0.id');

        $this->assertSame($second->id, $pageOne);
        $this->assertSame($first->id, $pageTwo);

        foreach ([
            ['user_id' => $owner->id],
            ['page' => 0],
            ['page' => 'abc'],
            ['per_page' => 0],
            ['per_page' => 101],
            ['event_id' => 'invalid'],
            ['event_id' => 0],
            ['ticket_type_id' => 'invalid'],
            ['ticket_type_id' => 0],
            ['status' => 'UNKNOWN'],
            ['check_in_status' => 'INVALID'],
        ] as $invalidQuery) {
            $this->getJson('/api/v1/admin/tickets?'.http_build_query($invalidQuery))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_keys($invalidQuery));
        }
    }

    public function test_admin_detail_returns_complete_safe_ticket_data_and_rejects_unissued_or_missing(): void
    {
        $admin = $this->createUser('admin', 'CheckIn Admin', 'admin.operator@example.test');
        $owner = $this->createUser('user', 'Pham Thi Hoa', 'hoa.pham@example.test');
        [$event, $ticketType] = $this->createEventWithType($admin, 'Detail Concert');

        $ticket = $this->createTicketFixture($owner, $event, $ticketType, [
            'ticket_status' => 'USED',
            'checked_in_by' => $admin,
            'with_payment' => true,
        ]);

        $unconfirmedTicket = $this->createTicketFixture($owner, $event, $ticketType, [
            'booking_status' => BookingStatus::PENDING_PAYMENT->value,
        ]);

        $this->actingAs($admin, 'sanctum');

        $response = $this->getJson('/api/v1/admin/tickets/'.$ticket->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.ticket.id', $ticket->id)
            ->assertJsonPath('data.ticket.ticket_code', $ticket->ticket_code)
            ->assertJsonPath('data.ticket.qr_payload', $ticket->ticket_code)
            ->assertJsonPath('data.ticket.status', 'USED')
            ->assertJsonPath('data.ticket.is_checked_in', true)
            ->assertJsonPath('data.ticket.owner.id', $owner->id)
            ->assertJsonPath('data.ticket.owner.name', 'Pham Thi Hoa')
            ->assertJsonPath('data.ticket.owner.email', 'hoa.pham@example.test')
            ->assertJsonPath('data.ticket.event.id', $event->id)
            ->assertJsonPath('data.ticket.ticket_type.id', $ticketType->id)
            ->assertJsonPath('data.ticket.booking.code', $ticket->booking->code)
            ->assertJsonPath('data.ticket.booking.status', BookingStatus::CONFIRMED->value)
            ->assertJsonPath('data.ticket.payment.provider', 'sepay')
            ->assertJsonPath('data.ticket.payment.status', PaymentStatus::SUCCEEDED->value)
            ->assertJsonCount(1, 'data.ticket.check_in_history')
            ->assertJsonPath('data.ticket.check_in_history.0.checked_in_by.id', $admin->id)
            ->assertJsonPath('data.ticket.check_in_history.0.checked_in_by.name', 'CheckIn Admin');

        $response->assertJsonMissingPath('data.ticket.owner.password');
        $response->assertJsonMissingPath('data.ticket.owner.remember_token');
        $response->assertJsonMissingPath('data.ticket.payment.provider_payload');
        $response->assertJsonMissingPath('data.ticket.payment.account_number');
        $response->assertJsonMissingPath('data.ticket.payment.provider_transaction_id');
        $response->assertJsonMissingPath('data.ticket.check_in_history.0.checked_in_by.email');

        // Unconfirmed booking ticket and invalid IDs return 404
        $this->getJson('/api/v1/admin/tickets/'.$unconfirmedTicket->id)->assertNotFound();
        $this->getJson('/api/v1/admin/tickets/999999999')->assertNotFound();
        $this->getJson('/api/v1/admin/tickets/not-an-id')->assertNotFound();

        // Direct mutation or deletion is not allowed
        $this->deleteJson('/api/v1/admin/tickets/'.$ticket->id)->assertMethodNotAllowed();
        $this->patchJson('/api/v1/admin/tickets/'.$ticket->id, ['user_id' => $admin->id])
            ->assertMethodNotAllowed();
    }

    public function test_admin_list_avoids_n_plus_one_queries(): void
    {
        $admin = $this->createUser('admin');
        [$event, $ticketType] = $this->createEventWithType($admin, 'Query Budget Event');

        for ($i = 0; $i < 2; $i++) {
            $user = $this->createUser('user');
            $this->createTicketFixture($user, $event, $ticketType, [
                'checked_in_by' => $i === 0 ? $admin : null,
                'ticket_status' => $i === 0 ? 'USED' : 'VALID',
            ]);
        }

        $this->actingAs($admin, 'sanctum');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/admin/tickets?per_page=15')->assertOk()->assertJsonCount(2, 'data.tickets');
        $queriesForTwo = count(DB::getQueryLog());
        DB::disableQueryLog();

        for ($i = 0; $i < 8; $i++) {
            $user = $this->createUser('user');
            $this->createTicketFixture($user, $event, $ticketType, [
                'checked_in_by' => $i % 2 === 0 ? $admin : null,
                'ticket_status' => $i % 2 === 0 ? 'USED' : 'VALID',
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/v1/admin/tickets?per_page=15')->assertOk()->assertJsonCount(10, 'data.tickets');
        $queriesForTen = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($queriesForTwo, $queriesForTen);
        $this->assertLessThanOrEqual(12, $queriesForTen);
    }

    private function createUser(string $role, ?string $name = null, ?string $email = null): User
    {
        return User::forceCreate([
            'name' => $name ?? 'Admin Ticket User '.strtoupper(bin2hex(random_bytes(3))),
            'email' => $email ?? 'sold-'.bin2hex(random_bytes(8)).'@example.test',
            'password' => 'test-password',
            'role' => $role,
        ]);
    }

    private function createEventWithType(
        User $admin,
        string $eventName,
        string $typeName = 'Standard'
    ): array {
        $event = Event::forceCreate([
            'name' => $eventName,
            'slug' => 'event-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'description' => 'Internal event description',
            'location' => 'Hanoi Opera House',
            'start_at' => now()->addDays(5),
            'end_at' => now()->addDays(6),
            'sale_start_at' => now()->subDay(),
            'sale_end_at' => now()->addDay(),
            'status' => 'PUBLISHED',
            'created_by' => $admin->id,
        ]);

        $ticketType = $this->createTicketType($event, $typeName, '250000.00');

        return [$event, $ticketType];
    }

    private function createTicketType(Event $event, string $name, string $price): TicketType
    {
        return TicketType::forceCreate([
            'event_id' => $event->id,
            'name' => $name,
            'description' => null,
            'price' => $price,
            'total_quantity' => 100,
            'reserved_quantity' => 0,
            'sold_quantity' => 10,
            'sale_start_at' => null,
            'sale_end_at' => null,
            'status' => 'ACTIVE',
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function createTicketFixture(
        User $owner,
        Event $event,
        TicketType $ticketType,
        array $options = []
    ): Ticket {
        $bookingStatus = $options['booking_status'] ?? BookingStatus::CONFIRMED->value;
        $ticketStatus = $options['ticket_status'] ?? 'VALID';
        $issuedAt = $options['issued_at'] ?? now();
        $checkedInBy = $options['checked_in_by'] ?? null;
        $withPayment = $options['with_payment'] ?? false;

        $booking = Booking::forceCreate([
            'code' => 'BK-SOLD-'.strtoupper(bin2hex(random_bytes(8))),
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'status' => $bookingStatus,
            'total_amount' => $ticketType->price,
            'expires_at' => now()->addMinutes(15),
            'confirmed_at' => $bookingStatus === BookingStatus::CONFIRMED->value ? now() : null,
            'cancelled_at' => $bookingStatus === BookingStatus::CANCELLED->value ? now() : null,
        ]);

        $item = BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 1,
            'unit_price' => $ticketType->price,
            'subtotal' => $ticketType->price,
        ]);

        if ($withPayment) {
            Payment::forceCreate([
                'booking_id' => $booking->id,
                'transaction_code' => 'PAY-SOLD-'.strtoupper(bin2hex(random_bytes(6))),
                'transfer_content' => 'SEVQR '.strtoupper(bin2hex(random_bytes(6))),
                'provider' => 'sepay',
                'provider_transaction_id' => 'SEPAY-TX-'.bin2hex(random_bytes(6)),
                'amount' => $ticketType->price,
                'status' => PaymentStatus::SUCCEEDED->value,
                'bank_code' => 'MB',
                'account_number' => '000012345678',
                'account_name' => 'SECRET ACCOUNT',
                'provider_payload' => ['raw_secret' => 'should-not-leak'],
                'paid_at' => now()->subMinutes(5),
            ]);
        }

        $ticket = Ticket::forceCreate([
            'booking_id' => $booking->id,
            'booking_item_id' => $item->id,
            'ticket_code' => $options['ticket_code'] ?? ('TK-'.strtoupper(bin2hex(random_bytes(16)))),
            'status' => $ticketStatus,
            'issued_at' => $issuedAt,
        ]);

        if ($checkedInBy instanceof User) {
            CheckIn::forceCreate([
                'ticket_id' => $ticket->id,
                'checked_in_by' => $checkedInBy->id,
                'checked_in_at' => now(),
            ]);
        }

        return $ticket;
    }
}
