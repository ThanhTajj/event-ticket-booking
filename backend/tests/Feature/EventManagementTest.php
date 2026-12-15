<?php

namespace Tests\Feature;

use App\Enums\EventStatus;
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

class EventManagementTest extends TestCase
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
            throw new RuntimeException('Event tests require the isolated local test database.');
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
            throw new RuntimeException('Event tests must use the MySQL driver.');
        }

        $actualDatabase = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;

        if ($actualDatabase !== self::TEST_DATABASE) {
            throw new RuntimeException('Event tests connected to an unexpected database.');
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

    public function test_public_list_returns_only_published_events_and_supports_keyword_pagination(): void
    {
        $this->createEvent('PUBLISHED', ['name' => 'Published Conference']);
        $this->createEvent('PUBLISHED', ['name' => 'Published Meetup']);
        $this->createEvent('DRAFT', ['name' => 'Draft Conference']);
        $this->createEvent('CANCELLED', ['name' => 'Cancelled Conference']);

        $this->getJson('/api/v1/events?keyword=Conference&page=1&per_page=1')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.per_page', 1)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.events.0.name', 'Published Conference')
            ->assertJsonMissing(['name' => 'Draft Conference'])
            ->assertJsonMissing(['name' => 'Cancelled Conference']);
    }

    public function test_public_detail_is_available_by_slug_only_for_published_events(): void
    {
        $published = $this->createEvent('PUBLISHED');
        $draft = $this->createEvent('DRAFT');
        $cancelled = $this->createEvent('CANCELLED');

        $this->getJson("/api/v1/events/{$published->slug}")
            ->assertOk()
            ->assertJsonPath('data.event.slug', $published->slug);

        $this->getJson("/api/v1/events/{$draft->slug}")->assertNotFound();
        $this->getJson("/api/v1/events/{$cancelled->slug}")->assertNotFound();
        $this->getJson('/api/v1/events/missing-event')->assertNotFound();
    }

    public function test_admin_can_list_all_statuses_and_view_each_event_by_id(): void
    {
        $admin = $this->createAdmin();
        $events = [
            $this->createEvent('DRAFT'),
            $this->createEvent('PUBLISHED'),
            $this->createEvent('CANCELLED'),
        ];

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/events')
            ->assertOk()
            ->assertJsonPath('success', true);

        foreach ($events as $event) {
            $response->assertJsonFragment(['id' => $event->id, 'status' => $event->status->value]);
            $detail = $this->getJson("/api/v1/admin/events/{$event->id}")
                ->assertOk()
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.event.id', $event->id)
                ->assertJsonPath('data.event.status', $event->status->value)
                ->assertJsonMissingPath('data.event.created_by');

            $listEvent = collect($response->json('data.events'))->firstWhere('id', $event->id);
            $this->assertSame($listEvent, $detail->json('data.event'));
            $this->assertEqualsCanonicalizing([
                'id', 'name', 'slug', 'description', 'location', 'image_path',
                'start_at', 'end_at', 'sale_start_at', 'sale_end_at', 'status',
            ], array_keys($detail->json('data.event')));
        }

        $this->getJson('/api/v1/admin/events/999999999')->assertNotFound();
        $this->getJson("/api/v1/admin/events/{$events[0]->id}invalid")->assertNotFound();
    }

    public function test_admin_event_list_filters_by_keyword_and_status(): void
    {
        $admin = $this->createAdmin();
        $marker = $this->runIdentifier;
        $draft = $this->createEvent('DRAFT', ['name' => "Conference {$marker}"]);
        $published = $this->createEvent('PUBLISHED', ['location' => "Conference {$marker}"]);
        $this->createEvent('CANCELLED', ['name' => "Conference {$marker}"]);
        $unrelated = $this->createEvent('DRAFT', ['name' => 'Unrelated event']);
        $zero = $this->createEvent('DRAFT', ['name' => 'Event 0']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/events?'.http_build_query(['keyword' => "Conference {$marker}"]))
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 3);

        $this->getJson('/api/v1/admin/events?'.http_build_query([
            'keyword' => "Conference {$marker}",
            'status' => 'DRAFT',
        ]))
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.events.0.id', $draft->id);

        $this->getJson('/api/v1/admin/events?'.http_build_query([
            'keyword' => "Conference {$marker}",
            'status' => 'PUBLISHED',
        ]))
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.events.0.id', $published->id);

        $this->getJson('/api/v1/admin/events?keyword=0&status=DRAFT')
            ->assertOk()
            ->assertJsonFragment(['id' => $zero->id])
            ->assertJsonMissing(['id' => $unrelated->id]);
    }

    public function test_admin_event_list_paginates_in_deterministic_order(): void
    {
        $admin = $this->createAdmin();
        $marker = $this->runIdentifier;
        $first = $this->createEvent('DRAFT', ['name' => "Page {$marker}", 'start_at' => '2027-01-01 10:00:00', 'end_at' => '2027-01-03 10:00:00']);
        $second = $this->createEvent('PUBLISHED', ['name' => "Page {$marker}", 'start_at' => '2027-01-01 10:00:00', 'end_at' => '2027-01-03 10:00:00']);
        $third = $this->createEvent('CANCELLED', ['name' => "Page {$marker}", 'start_at' => '2027-01-02 10:00:00', 'end_at' => '2027-01-03 10:00:00']);
        $query = http_build_query(['keyword' => "Page {$marker}", 'per_page' => 2]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/events?{$query}&page=1")
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.per_page', 2)
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.events.0.id', $first->id)
            ->assertJsonPath('data.events.1.id', $second->id);

        $this->getJson("/api/v1/admin/events?{$query}&page=2")
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonCount(1, 'data.events')
            ->assertJsonPath('data.events.0.id', $third->id);
    }

    public function test_admin_event_list_validates_query_parameters(): void
    {
        $this->actingAs($this->createAdmin(), 'sanctum');

        foreach ([
            ['status' => 'INVALID'],
            ['status' => ''],
            ['keyword' => str_repeat('a', 256)],
            ['keyword' => ['invalid']],
            ['page' => 0],
            ['page' => 'invalid'],
            ['per_page' => 0],
            ['per_page' => 101],
        ] as $query) {
            $this->getJson('/api/v1/admin/events?'.http_build_query($query))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_keys($query));
        }
    }

    public function test_admin_can_create_an_event_owned_by_the_authenticated_admin(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/events', $this->eventInput())
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.event.status', 'DRAFT')
            ->assertJsonPath('data.event.slug', 'created-event');

        $event = Event::query()->where('slug', 'created-event')->firstOrFail();
        $this->assertSame($admin->id, $event->created_by);
        $this->assertSame(EventStatus::DRAFT, $event->status);
    }

    public function test_client_cannot_spoof_event_creator_or_status(): void
    {
        $admin = $this->createAdmin();
        $otherAdmin = $this->createAdmin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/events', $this->eventInput([
                'created_by' => $otherAdmin->id,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['created_by']);

        $this->assertDatabaseMissing('events', ['slug' => 'created-event']);
    }

    public function test_admin_can_update_permitted_event_fields_without_changing_ownership_or_status(): void
    {
        $admin = $this->createAdmin();
        $otherAdmin = $this->createAdmin();
        $event = $this->createEvent('DRAFT', ['created_by' => $admin->id]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/events/{$event->id}", [
                'name' => 'Updated Event',
                'description' => 'Updated description',
            ])
            ->assertOk()
            ->assertJsonPath('data.event.name', 'Updated Event')
            ->assertJsonPath('data.event.status', 'DRAFT');

        $event->refresh();
        $this->assertSame('Updated description', $event->description);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/events/{$event->id}", [
                'created_by' => $otherAdmin->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['created_by']);

        $this->assertSame($admin->id, $event->fresh()->created_by);
    }

    public function test_admin_can_publish_only_a_draft_event(): void
    {
        $admin = $this->createAdmin();
        $draft = $this->createEvent('DRAFT');
        $published = $this->createEvent('PUBLISHED');
        $cancelled = $this->createEvent('CANCELLED');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/events/{$draft->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.event.status', 'PUBLISHED');

        foreach ([$published, $cancelled] as $event) {
            $this->postJson("/api/v1/admin/events/{$event->id}/publish")
                ->assertStatus(409)
                ->assertJsonPath('code', 'EVENT_STATUS_CONFLICT');
        }
    }

    public function test_admin_can_cancel_draft_or_published_event_without_bookings(): void
    {
        $admin = $this->createAdmin();
        $draft = $this->createEvent('DRAFT');
        $published = $this->createEvent('PUBLISHED');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/events/{$draft->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.event.status', 'CANCELLED');

        $this->postJson("/api/v1/admin/events/{$published->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.event.status', 'CANCELLED');

        $this->postJson("/api/v1/admin/events/{$draft->id}/cancel")
            ->assertStatus(409)
            ->assertJsonPath('code', 'EVENT_STATUS_CONFLICT');
    }

    public function test_admin_cannot_cancel_an_event_with_any_booking(): void
    {
        $admin = $this->createAdmin();
        $this->actingAs($admin, 'sanctum');

        foreach (['PENDING_PAYMENT', 'CONFIRMED', 'EXPIRED', 'CANCELLED', 'PAYMENT_REVIEW'] as $status) {
            $event = $this->createEvent('PUBLISHED');
            $booking = $this->createBooking($event, $status);

            if ($status === 'CONFIRMED') {
                $ticketType = TicketType::forceCreate([
                    'event_id' => $event->id,
                    'name' => 'General Admission',
                    'price' => 12.50,
                    'total_quantity' => 5,
                ]);
                $bookingItem = BookingItem::forceCreate([
                    'booking_id' => $booking->id,
                    'ticket_type_id' => $ticketType->id,
                    'quantity' => 1,
                    'unit_price' => 12.50,
                    'subtotal' => 12.50,
                ]);
                $payment = Payment::forceCreate([
                    'booking_id' => $booking->id,
                    'transaction_code' => "PAYMENT-{$this->runIdentifier}",
                    'provider' => 'test',
                    'amount' => 12.50,
                    'status' => 'SUCCEEDED',
                ]);
                $ticket = Ticket::forceCreate([
                    'booking_id' => $booking->id,
                    'booking_item_id' => $bookingItem->id,
                    'ticket_code' => "TICKET-{$this->runIdentifier}",
                    'status' => 'VALID',
                    'issued_at' => now(),
                ]);
            }

            $this->postJson("/api/v1/admin/events/{$event->id}/cancel")
                ->assertStatus(409)
                ->assertJsonPath('code', 'EVENT_HAS_BOOKINGS');

            $this->assertSame(EventStatus::PUBLISHED, $event->fresh()->status);
            $this->assertDatabaseHas('bookings', [
                'id' => $booking->id,
                'status' => $status,
            ]);

            if ($status === 'CONFIRMED') {
                $this->assertDatabaseHas('payments', [
                    'id' => $payment->id,
                    'status' => 'SUCCEEDED',
                ]);
                $this->assertDatabaseHas('tickets', [
                    'id' => $ticket->id,
                    'status' => 'VALID',
                ]);
                $this->assertDatabaseHas('ticket_types', [
                    'id' => $ticketType->id,
                    'reserved_quantity' => 0,
                    'sold_quantity' => 0,
                ]);
            }
        }
    }

    public function test_admin_event_endpoints_return_403_for_normal_users(): void
    {
        $user = User::factory()->create();
        $event = $this->createEvent('DRAFT');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/events')
            ->assertForbidden();
        $this->getJson("/api/v1/admin/events/{$event->id}")
            ->assertForbidden();
        $this->getJson('/api/v1/admin/events/999999999')
            ->assertForbidden();
        $this->postJson('/api/v1/admin/events', $this->eventInput())
            ->assertForbidden();
        $this->patchJson("/api/v1/admin/events/{$event->id}", ['name' => 'Denied'])
            ->assertForbidden();
        $this->postJson("/api/v1/admin/events/{$event->id}/publish")
            ->assertForbidden();
        $this->postJson("/api/v1/admin/events/{$event->id}/cancel")
            ->assertForbidden();
    }

    public function test_unauthenticated_admin_event_requests_return_401(): void
    {
        $event = $this->createEvent('DRAFT');

        $this->getJson('/api/v1/admin/events')->assertUnauthorized();
        $this->getJson("/api/v1/admin/events/{$event->id}")->assertUnauthorized();
        $this->getJson('/api/v1/admin/events/999999999')->assertUnauthorized();
        $this->postJson('/api/v1/admin/events', $this->eventInput())
            ->assertUnauthorized();
        $this->patchJson("/api/v1/admin/events/{$event->id}", ['name' => 'Denied'])
            ->assertUnauthorized();
        $this->postJson("/api/v1/admin/events/{$event->id}/publish")
            ->assertUnauthorized();
        $this->postJson("/api/v1/admin/events/{$event->id}/cancel")
            ->assertUnauthorized();
    }

    public function test_invalid_event_dates_and_duplicate_slug_return_validation_errors(): void
    {
        $admin = $this->createAdmin();
        $this->createEvent('DRAFT', ['slug' => 'existing-event']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/events', $this->eventInput([
                'slug' => 'invalid-dates',
                'end_at' => '2026-01-01 09:00:00',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_at']);

        $this->postJson('/api/v1/admin/events', $this->eventInput([
            'slug' => 'existing-event',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['slug']);
    }

    public function test_update_cannot_make_event_or_sale_windows_invalid(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/events/{$event->id}", [
                'start_at' => '2027-01-01 15:00:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_at']);

        $this->patchJson("/api/v1/admin/events/{$event->id}", [
            'sale_end_at' => '2026-01-01 08:00:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sale_end_at']);
    }

    public function test_image_path_must_be_a_relative_storage_path(): void
    {
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/events', $this->eventInput([
                'image_path' => '../outside/image.png',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image_path']);
    }

    private function createAdmin(): User
    {
        return User::forceCreate([
            'name' => 'Event Admin',
            'email' => "admin-{$this->runIdentifier}-".bin2hex(random_bytes(4)).'@example.test',
            'password' => 'admin-password',
            'role' => 'admin',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createEvent(string $status, array $overrides = []): Event
    {
        $creator = $this->createAdmin();

        return Event::forceCreate(array_merge([
            'name' => 'Test Event',
            'slug' => "event-{$this->runIdentifier}-".bin2hex(random_bytes(4)),
            'location' => 'Test venue',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(11),
            'sale_start_at' => now()->addDays(1),
            'sale_end_at' => now()->addDays(9),
            'status' => $status,
            'created_by' => $creator->id,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function eventInput(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Created Event',
            'slug' => 'created-event',
            'description' => 'A test event.',
            'location' => 'Test venue',
            'image_path' => 'events/created-event.png',
            'start_at' => '2027-01-10 10:00:00',
            'end_at' => '2027-01-10 18:00:00',
            'sale_start_at' => '2026-12-20 10:00:00',
            'sale_end_at' => '2027-01-09 18:00:00',
        ], $overrides);
    }

    private function createBooking(Event $event, string $status): Booking
    {
        return Booking::forceCreate([
            'code' => "BOOKING-{$this->runIdentifier}-".bin2hex(random_bytes(4)),
            'user_id' => $event->created_by,
            'event_id' => $event->id,
            'status' => $status,
            'total_amount' => 0,
            'expires_at' => now()->addHour(),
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
