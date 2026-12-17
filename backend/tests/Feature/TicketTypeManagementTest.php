<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class TicketTypeManagementTest extends TestCase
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
            throw new RuntimeException('Ticket type tests require the isolated local test database.');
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
            throw new RuntimeException('Ticket type tests must use the MySQL driver.');
        }

        $actualDatabase = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;
        if ($actualDatabase !== self::TEST_DATABASE) {
            throw new RuntimeException('Ticket type tests connected to an unexpected database.');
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

    public function test_admin_can_create_ticket_type_for_the_route_event(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT');
        $otherEvent = $this->createEvent('PUBLISHED');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput())
            ->assertCreated()
            ->assertJsonPath('data.ticket_type.event_id', $event->id)
            ->assertJsonPath('data.ticket_type.status', 'ACTIVE')
            ->assertJsonPath('data.ticket_type.available_quantity', 10)
            ->assertJsonMissingPath('data.ticket_type.sale_start_at')
            ->assertJsonMissingPath('data.ticket_type.sale_end_at');

        $this->assertDatabaseHas('ticket_types', [
            'event_id' => $event->id,
            'name' => 'General Admission',
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
        ]);

        $this->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput([
            'event_id' => $otherEvent->id,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event_id']);
    }

    public function test_normal_user_cannot_manage_ticket_types_and_guest_is_unauthenticated(): void
    {
        $event = $this->createEvent('DRAFT');
        $ticketType = $this->createTicketType($event);
        $user = User::factory()->create();

        $this->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput())
            ->assertUnauthorized();
        $this->getJson("/api/v1/admin/events/{$event->id}/ticket-types")
            ->assertUnauthorized();
        $this->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", ['name' => 'Denied'])
            ->assertUnauthorized();
        $this->deleteJson("/api/v1/admin/ticket-types/{$ticketType->id}")
            ->assertUnauthorized();

        $this->actingAs($user, 'sanctum')
            ->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput())
            ->assertForbidden();
        $this->getJson("/api/v1/admin/events/{$event->id}/ticket-types")
            ->assertForbidden();
        $this->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", ['name' => 'Denied'])
            ->assertForbidden();
        $this->deleteJson("/api/v1/admin/ticket-types/{$ticketType->id}")
            ->assertForbidden();
    }

    public function test_admin_list_is_scoped_to_the_requested_event_and_includes_inventory(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT');
        $otherEvent = $this->createEvent('DRAFT');
        $ticketType = $this->createTicketType($event, [
            'total_quantity' => 8,
            'reserved_quantity' => 2,
            'sold_quantity' => 1,
        ]);
        $this->createTicketType($otherEvent, ['name' => 'Other Event Ticket']);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/events/{$event->id}/ticket-types")
            ->assertOk()
            ->assertJsonCount(1, 'data.ticket_types')
            ->assertJsonPath('data.ticket_types.0.id', $ticketType->id)
            ->assertJsonPath('data.ticket_types.0.total_quantity', 8)
            ->assertJsonPath('data.ticket_types.0.reserved_quantity', 2)
            ->assertJsonPath('data.ticket_types.0.sold_quantity', 1)
            ->assertJsonPath('data.ticket_types.0.available_quantity', 5);
    }

    public function test_admin_ticket_type_list_supports_safe_pagination(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT');
        $first = $this->createTicketType($event, ['name' => 'First type']);
        $second = $this->createTicketType($event, ['name' => 'Second type']);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/events/{$event->id}/ticket-types?per_page=1&page=1")
            ->assertOk()
            ->assertJsonPath('data.ticket_types.0.id', $first->id)
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.pagination.from', 1)
            ->assertJsonPath('data.pagination.to', 1);

        $this->getJson("/api/v1/admin/events/{$event->id}/ticket-types?per_page=1&page=2")
            ->assertOk()
            ->assertJsonPath('data.ticket_types.0.id', $second->id);

        foreach ([
            ['page' => 0],
            ['page' => 'invalid'],
            ['per_page' => 0],
            ['per_page' => 101],
        ] as $query) {
            $this->getJson(
                "/api/v1/admin/events/{$event->id}/ticket-types?".http_build_query($query)
            )
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_keys($query));
        }
    }

    public function test_admin_update_preserves_inventory_and_can_change_status(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, [
            'total_quantity' => 10,
            'reserved_quantity' => 2,
            'sold_quantity' => 3,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", [
                'name' => 'Updated Ticket',
                'price' => 18.50,
                'status' => 'INACTIVE',
            ])
            ->assertOk()
            ->assertJsonPath('data.ticket_type.name', 'Updated Ticket')
            ->assertJsonPath('data.ticket_type.status', 'INACTIVE')
            ->assertJsonPath('data.ticket_type.available_quantity', 5);

        $this->assertDatabaseHas('ticket_types', [
            'id' => $ticketType->id,
            'total_quantity' => 10,
            'reserved_quantity' => 2,
            'sold_quantity' => 3,
        ]);

        $this->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", [
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
            'event_id' => $event->id + 1,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['event_id', 'reserved_quantity', 'sold_quantity']);

        $this->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", [
            'status' => 'ACTIVE',
        ])->assertOk()->assertJsonPath('data.ticket_type.status', 'ACTIVE');
    }

    public function test_negative_price_zero_quantity_and_client_inventory_fields_are_rejected(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT');
        $this->actingAs($admin, 'sanctum');

        $this->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput([
            'price' => -0.01,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price']);

        $this->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput([
            'total_quantity' => 0,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['total_quantity']);

        $this->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput([
            'total_quantity' => -1,
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['total_quantity']);

        foreach (['reserved_quantity', 'sold_quantity'] as $field) {
            $this->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput([
                $field => 1,
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }
    }

    public function test_total_quantity_cannot_be_reduced_below_reserved_plus_sold(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, [
            'total_quantity' => 5,
            'reserved_quantity' => 2,
            'sold_quantity' => 2,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", ['total_quantity' => 3])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['total_quantity']);

        $this->assertSame(5, $ticketType->fresh()->total_quantity);

        $this->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", ['total_quantity' => 4])
            ->assertOk()
            ->assertJsonPath('data.ticket_type.available_quantity', 0);
    }

    public function test_ticket_type_sale_times_are_prohibited_on_create_and_update(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT');
        $ticketType = $this->createTicketType($event);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/events/{$event->id}/ticket-types", $this->ticketTypeInput([
                'sale_start_at' => '2027-01-02 10:00:00',
                'sale_end_at' => '2027-01-02 10:00:00',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sale_start_at', 'sale_end_at'])
            ->assertJsonPath(
                'errors.sale_start_at.0',
                'Thời gian bán được cấu hình tại sự kiện.'
            );

        $this->patchJson("/api/v1/admin/ticket-types/{$ticketType->id}", [
            'sale_start_at' => '2027-01-04 10:00:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sale_start_at']);

        $this->assertDatabaseHas('ticket_types', [
            'id' => $ticketType->id,
            'sale_start_at' => null,
            'sale_end_at' => null,
        ]);
    }

    public function test_admin_can_delete_ticket_type_without_booking_history(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT');
        $ticketType = $this->createTicketType($event);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/ticket-types/{$ticketType->id}")
            ->assertOk()
            ->assertJsonPath('data.ticket_type_id', $ticketType->id);

        $this->assertDatabaseMissing('ticket_types', ['id' => $ticketType->id]);
    }

    public function test_ticket_type_cannot_be_deleted_when_referenced_by_booking_item(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event);
        $booking = Booking::forceCreate([
            'code' => "BOOKING-{$this->runIdentifier}",
            'user_id' => $event->created_by,
            'event_id' => $event->id,
            'status' => 'PENDING_PAYMENT',
            'total_amount' => 10,
            'expires_at' => now()->addMinutes(15),
        ]);
        BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 1,
            'unit_price' => 10,
            'subtotal' => 10,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/ticket-types/{$ticketType->id}")
            ->assertConflict()
            ->assertJsonPath('code', 'TICKET_TYPE_HAS_BOOKINGS');

        $this->assertDatabaseHas('ticket_types', ['id' => $ticketType->id]);
    }

    public function test_public_event_detail_includes_only_active_in_window_ticket_types_with_stock(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));

        $event = $this->createEvent('PUBLISHED');
        $event->update([
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
        ]);
        $expectedNames = [
            'Sale start boundary',
            'Sale end boundary',
            'Inherited sale window',
            'Not started',
            'Sale ended',
        ];

        $this->createTicketType($event, [
            'name' => 'Sale start boundary',
            'sale_start_at' => now(),
            'sale_end_at' => now()->addHour(),
        ]);
        $this->createTicketType($event, [
            'name' => 'Sale end boundary',
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now(),
        ]);
        $this->createTicketType($event, [
            'name' => 'Inherited sale window',
            'total_quantity' => 4,
            'reserved_quantity' => 1,
            'sold_quantity' => 2,
        ]);
        $this->createTicketType($event, [
            'name' => 'Not started',
            'sale_start_at' => now()->addSecond(),
            'sale_end_at' => now()->addHour(),
        ]);
        $this->createTicketType($event, [
            'name' => 'Sale ended',
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->subSecond(),
        ]);
        $this->createTicketType($event, [
            'name' => 'Inactive',
            'status' => 'INACTIVE',
        ]);
        $this->createTicketType($event, [
            'name' => 'Sold out',
            'total_quantity' => 2,
            'reserved_quantity' => 1,
            'sold_quantity' => 1,
        ]);

        $response = $this->getJson("/api/v1/events/{$event->slug}")
            ->assertOk();

        $actualNames = array_column($response->json('data.event.ticket_types'), 'name');
        $this->assertSame($expectedNames, $actualNames);
        $response->assertJsonPath('data.event.ticket_types.2.available_quantity', 1)
            ->assertJsonMissingPath('data.event.ticket_types.2.sale_start_at')
            ->assertJsonMissingPath('data.event.ticket_types.2.sale_end_at');
    }

    public function test_public_event_detail_ignores_legacy_ticket_type_sale_overrides(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));

        $futureEvent = $this->createEvent('PUBLISHED');
        $this->createTicketType($futureEvent, ['name' => 'Both inherited before start']);
        $this->createTicketType($futureEvent, [
            'name' => 'Inherited start before start',
            'sale_end_at' => now()->addHours(2),
        ]);
        $this->createTicketType($futureEvent, [
            'name' => 'Explicit start overrides event',
            'sale_start_at' => now()->subHour(),
        ]);
        $this->createTicketType($futureEvent, [
            'name' => 'Both explicit override event',
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
        ]);

        $futureResponse = $this->getJson("/api/v1/events/{$futureEvent->slug}")->assertOk();
        $this->assertSame(
            [],
            array_column($futureResponse->json('data.event.ticket_types'), 'name')
        );

        $pastEvent = $this->createEvent('PUBLISHED');
        $pastEvent->update([
            'sale_start_at' => now()->subHours(2),
            'sale_end_at' => now()->subHour(),
        ]);
        $this->createTicketType($pastEvent, ['name' => 'Both inherited after end']);
        $this->createTicketType($pastEvent, [
            'name' => 'Inherited end after end',
            'sale_start_at' => now()->subHours(2),
        ]);
        $this->createTicketType($pastEvent, [
            'name' => 'Explicit end overrides event',
            'sale_end_at' => now()->addHour(),
        ]);
        $this->createTicketType($pastEvent, [
            'name' => 'Both explicit override event',
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
        ]);

        $pastResponse = $this->getJson("/api/v1/events/{$pastEvent->slug}")->assertOk();
        $this->assertSame(
            [],
            array_column($pastResponse->json('data.event.ticket_types'), 'name')
        );
    }

    public function test_public_event_detail_includes_inherited_sale_boundaries(): void
    {
        $start = Carbon::parse('2027-01-01 12:00:00', 'UTC');
        $this->travelTo($start);

        $event = $this->createEvent('PUBLISHED');
        $event->update([
            'sale_start_at' => $start,
            'sale_end_at' => $start->copy()->addHour(),
        ]);
        $this->createTicketType($event);
        $this->createTicketType($event, ['sale_end_at' => $start->copy()->addHours(2)]);
        $this->createTicketType($event, ['sale_start_at' => $start->copy()->subHour()]);
        $this->createTicketType($event, [
            'sale_start_at' => $start,
            'sale_end_at' => $start->copy()->addHour(),
        ]);

        foreach ([
            [$start->copy()->subSecond(), 0],
            [$start->copy()->subMicrosecond(), 0],
            [$start, 4],
            [$start->copy()->addHour(), 4],
            [$start->copy()->addHour()->addMicrosecond(), 0],
            [$start->copy()->addHour()->addSecond(), 0],
        ] as [$time, $expectedCount]) {
            $this->travelTo($time);
            $this->getJson("/api/v1/events/{$event->slug}")
                ->assertOk()
                ->assertJsonCount($expectedCount, 'data.event.ticket_types');
        }
    }

    public function test_public_event_detail_hides_ticket_types_for_unpublished_events(): void
    {
        $event = $this->createEvent('DRAFT');
        $this->createTicketType($event);

        $this->getJson("/api/v1/events/{$event->slug}")->assertNotFound();
    }

    private function createAdmin(): User
    {
        return User::forceCreate([
            'name' => 'Ticket Admin',
            'email' => "admin-{$this->runIdentifier}-".bin2hex(random_bytes(4)).'@example.test',
            'password' => 'admin-password',
            'role' => 'admin',
        ]);
    }

    private function createEvent(string $status): Event
    {
        $creator = $this->createAdmin();

        return Event::forceCreate([
            'name' => 'Test Event',
            'slug' => "event-{$this->runIdentifier}-".bin2hex(random_bytes(4)),
            'location' => 'Test venue',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(11),
            'sale_start_at' => now()->addDays(1),
            'sale_end_at' => now()->addDays(9),
            'status' => $status,
            'created_by' => $creator->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createTicketType(Event $event, array $overrides = []): TicketType
    {
        return TicketType::forceCreate(array_merge([
            'event_id' => $event->id,
            'name' => 'General Admission',
            'description' => 'Standard entry.',
            'price' => 10,
            'total_quantity' => 10,
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
            'status' => 'ACTIVE',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function ticketTypeInput(array $overrides = []): array
    {
        return array_merge([
            'name' => 'General Admission',
            'description' => 'Standard entry.',
            'price' => 10,
            'total_quantity' => 10,
        ], $overrides);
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
