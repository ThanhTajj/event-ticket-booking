<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class TicketManagementTest extends TestCase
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

    public function test_guest_cannot_access_ticket_endpoints(): void
    {
        $this->getJson('/api/v1/tickets')->assertUnauthorized();
        $this->getJson('/api/v1/tickets/1')->assertUnauthorized();
    }

    public function test_owner_only_lists_confirmed_own_tickets(): void
    {
        [$owner, $other, $event, $ticketType] = $this->baseFixture();
        $ownerTicket = $this->createTicket($owner, $event, $ticketType);
        $this->createTicket($owner, $event, $ticketType, 'PENDING_PAYMENT');
        $this->createTicket($other, $event, $ticketType);

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/tickets?user_id='.$other->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $response = $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $ownerTicket->id)
            ->assertJsonPath('data.tickets.0.ticket_code', $ownerTicket->ticket_code)
            ->assertJsonPath('data.tickets.0.booking.status', 'CONFIRMED')
            ->assertJsonPath('data.tickets.0.ticket_type.id', $ticketType->id)
            ->assertJsonPath('data.tickets.0.event.id', $event->id)
            ->assertJsonPath('data.pagination.total', 1);

        $response->assertJsonMissingPath('data.tickets.0.user_id');
        $response->assertJsonMissingPath('data.tickets.0.payment');
        $response->assertJsonMissingPath('data.tickets.0.event.description');
    }

    public function test_owner_can_view_detail_but_other_user_and_missing_ticket_receive_not_found(): void
    {
        [$owner, $other, $event, $ticketType] = $this->baseFixture();
        $ticket = $this->createTicket($owner, $event, $ticketType);

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/tickets/'.$ticket->id)
            ->assertOk()
            ->assertJsonPath('data.ticket.id', $ticket->id)
            ->assertJsonPath('data.ticket.ticket_code', $ticket->ticket_code)
            ->assertJsonPath('data.ticket.booking.code', $ticket->booking->code)
            ->assertJsonMissingPath('data.ticket.booking.id');

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/tickets/'.$ticket->id)
            ->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/tickets/999999999')
            ->assertNotFound();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/tickets/not-a-ticket')
            ->assertNotFound();
    }

    public function test_ticket_from_unconfirmed_booking_is_not_visible_to_owner_or_admin(): void
    {
        [$owner, $other, $event, $ticketType, $admin] = $this->baseFixture();
        $ticket = $this->createTicket($owner, $event, $ticketType, 'PENDING_PAYMENT');

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/tickets/'.$ticket->id)
            ->assertNotFound();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/tickets/'.$ticket->id)
            ->assertNotFound();
    }

    public function test_admin_list_is_own_only_but_admin_can_view_other_confirmed_ticket_detail(): void
    {
        [$owner, $other, $event, $ticketType, $admin] = $this->baseFixture();
        $ownerTicket = $this->createTicket($owner, $event, $ticketType);
        $adminTicket = $this->createTicket($admin, $event, $ticketType);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/tickets')
            ->assertOk()
            ->assertJsonCount(1, 'data.tickets')
            ->assertJsonPath('data.tickets.0.id', $adminTicket->id)
            ->assertJsonMissing(['id' => $ownerTicket->id]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/tickets/'.$ownerTicket->id)
            ->assertOk()
            ->assertJsonPath('data.ticket.id', $ownerTicket->id);
    }

    public function test_owner_ticket_list_has_safe_stable_pagination(): void
    {
        [$owner, $other, $event, $ticketType] = $this->baseFixture();
        $first = $this->createTicket($owner, $event, $ticketType);
        $second = $this->createTicket($owner, $event, $ticketType);
        $this->createTicket($other, $event, $ticketType);

        $this->actingAs($owner, 'sanctum');
        $pageOne = $this->getJson('/api/v1/tickets?per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.from', 1)
            ->assertJsonPath('data.pagination.to', 1)
            ->json('data.tickets.0.id');
        $pageTwo = $this->getJson('/api/v1/tickets?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2)
            ->json('data.tickets.0.id');

        $this->assertNotSame($pageOne, $pageTwo);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], [$pageOne, $pageTwo]);

        foreach ([
            ['page' => 0],
            ['page' => 'invalid'],
            ['per_page' => 0],
            ['per_page' => 101],
        ] as $query) {
            $this->getJson('/api/v1/tickets?'.http_build_query($query))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_keys($query));
        }
    }

    private function baseFixture(): array
    {
        $admin = $this->createUser('admin');
        $owner = $this->createUser('user');
        $other = $this->createUser('user');
        $event = Event::forceCreate([
            'name' => 'Ticket Management Event',
            'slug' => 'ticket-management-'.$this->runIdentifier,
            'description' => 'Sensitive detail that is not needed by ticket responses.',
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
            'name' => 'Vé thường',
            'description' => 'Standard ticket',
            'price' => '1000.00',
            'total_quantity' => 100,
            'reserved_quantity' => 0,
            'sold_quantity' => 10,
            'sale_start_at' => null,
            'sale_end_at' => null,
            'status' => 'ACTIVE',
        ]);

        return [$owner, $other, $event, $ticketType, $admin];
    }

    private function createUser(string $role): User
    {
        return User::forceCreate([
            'name' => 'Ticket User '.strtoupper(bin2hex(random_bytes(3))),
            'email' => bin2hex(random_bytes(8)).'@example.test',
            'password' => 'test-password',
            'role' => $role,
        ]);
    }

    private function createTicket(
        User $owner,
        Event $event,
        TicketType $ticketType,
        string $bookingStatus = 'CONFIRMED'
    ): Ticket {
        $booking = Booking::forceCreate([
            'code' => 'BK-TICKET-'.strtoupper(bin2hex(random_bytes(8))),
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'status' => $bookingStatus,
            'total_amount' => '1000.00',
            'expires_at' => now()->addMinutes(15),
            'confirmed_at' => $bookingStatus === 'CONFIRMED' ? now() : null,
            'cancelled_at' => null,
        ]);
        $item = BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 1,
            'unit_price' => '1000.00',
            'subtotal' => '1000.00',
        ]);

        return Ticket::forceCreate([
            'booking_id' => $booking->id,
            'booking_item_id' => $item->id,
            'ticket_code' => 'TK-'.strtoupper(bin2hex(random_bytes(10))),
            'status' => 'VALID',
            'issued_at' => now(),
        ]);
    }
}
