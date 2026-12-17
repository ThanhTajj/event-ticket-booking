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
use App\Services\EventImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
            ->assertJsonPath('data.pagination.last_page', 1)
            ->assertJsonPath('data.pagination.from', 1)
            ->assertJsonPath('data.pagination.to', 1)
            ->assertJsonPath('data.pagination.next_page_url', null)
            ->assertJsonPath('data.pagination.prev_page_url', null)
            ->assertJsonPath('data.events.0.name', 'Published Conference')
            ->assertJsonMissing(['name' => 'Draft Conference'])
            ->assertJsonMissing(['name' => 'Cancelled Conference']);
    }

    public function test_public_list_excludes_events_at_or_after_their_end_time_before_paginating(): void
    {
        $now = Carbon::parse('2027-01-01 12:00:00', 'UTC');
        $this->travelTo($now);
        $marker = $this->runIdentifier;
        $eventStart = $now->copy()->subDay();
        $this->createEvent('PUBLISHED', [
            'name' => "Ended {$marker}",
            'start_at' => $eventStart,
            'end_at' => $now->copy()->subSecond(),
        ]);
        $this->createEvent('PUBLISHED', [
            'name' => "Boundary {$marker}",
            'start_at' => $eventStart,
            'end_at' => $now,
        ]);
        $firstFuture = $this->createEvent('PUBLISHED', [
            'name' => "Future one {$marker}",
            'start_at' => $eventStart,
            'end_at' => $now->copy()->addSecond(),
        ]);
        $secondFuture = $this->createEvent('PUBLISHED', [
            'name' => "Future two {$marker}",
            'start_at' => $eventStart,
            'end_at' => $now->copy()->addSeconds(2),
        ]);

        $query = http_build_query(['keyword' => $marker, 'per_page' => 1]);
        $firstPage = $this->getJson("/api/v1/events?{$query}&page=1")
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.last_page', 2)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.events.0.id', $firstFuture->id)
            ->assertJsonCount(1, 'data.events');

        $this->getJson("/api/v1/events?{$query}&page=2")
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.events.0.id', $secondFuture->id)
            ->assertJsonCount(1, 'data.events');

        $firstPage->assertJsonMissing(['name' => "Ended {$marker}"])
            ->assertJsonMissing(['name' => "Boundary {$marker}"]);
    }

    public function test_public_detail_is_available_by_slug_only_for_published_events(): void
    {
        $published = $this->createEvent('PUBLISHED');
        $ended = $this->createEvent('PUBLISHED', [
            'start_at' => now()->subHour(),
            'end_at' => now(),
        ]);
        $draft = $this->createEvent('DRAFT');
        $cancelled = $this->createEvent('CANCELLED');

        $this->getJson("/api/v1/events/{$published->slug}")
            ->assertOk()
            ->assertJsonPath('data.event.slug', $published->slug);

        $this->getJson("/api/v1/events/{$draft->slug}")->assertNotFound();
        $this->getJson("/api/v1/events/{$cancelled->slug}")->assertNotFound();
        $this->getJson("/api/v1/events/{$ended->slug}")->assertNotFound();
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
                'id', 'name', 'slug', 'description', 'location', 'image_path', 'image_url',
                'start_at', 'end_at', 'sale_start_at', 'sale_end_at', 'status',
            ], array_keys($detail->json('data.event')));
        }

        $this->getJson('/api/v1/admin/events/999999999')->assertNotFound();
        $this->getJson("/api/v1/admin/events/{$events[0]->id}invalid")->assertNotFound();
    }

    public function test_admin_can_list_and_view_an_ended_published_event(): void
    {
        $admin = $this->createAdmin();
        $marker = $this->runIdentifier;
        $event = $this->createEvent('PUBLISHED', [
            'name' => "Ended admin event {$marker}",
            'start_at' => now()->subDay(),
            'end_at' => now(),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/events?'.http_build_query(['keyword' => $marker]))
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.events.0.id', $event->id)
            ->assertJsonPath('data.events.0.status', 'PUBLISHED');

        $this->getJson("/api/v1/admin/events/{$event->id}")
            ->assertOk()
            ->assertJsonPath('data.event.id', $event->id)
            ->assertJsonPath('data.event.status', 'PUBLISHED');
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

    public function test_public_event_list_uses_safe_pagination_defaults_and_limits(): void
    {
        $this->getJson('/api/v1/events')
            ->assertOk()
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.pagination.per_page', 15);

        foreach ([
            ['page' => 0],
            ['page' => -1],
            ['page' => 'invalid'],
            ['per_page' => 0],
            ['per_page' => -1],
            ['per_page' => 101],
        ] as $query) {
            $this->getJson('/api/v1/events?'.http_build_query($query))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(array_keys($query));
        }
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
        $this->assertNull($event->image_path);
    }

    public function test_admin_can_upload_a_valid_event_image(): void
    {
        Storage::fake('public');
        $admin = $this->createAdmin();

        $response = $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/admin/events', array_merge($this->eventInput(), [
                'image' => $this->validPng('conference.png'),
            ]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('success', true);

        $path = $response->json('data.event.image_path');
        $this->assertMatchesRegularExpression(
            '#^events/uploads/[0-9a-f-]{36}\.png$#',
            $path
        );
        $this->assertNotNull($response->json('data.event.image_url'));
        Storage::disk('public')->assertExists($path);
    }

    public function test_event_image_rejects_non_images_and_files_over_five_megabytes(): void
    {
        Storage::fake('public');
        $admin = $this->createAdmin();

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/admin/events', array_merge($this->eventInput(), [
                'image' => UploadedFile::fake()->createWithContent('not-an-image.png', 'plain text payload'),
            ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image']);

        $this->post('/api/v1/admin/events', array_merge($this->eventInput([
            'slug' => 'oversized-event',
        ]), [
            'image' => $this->oversizedPng('oversized.png'),
        ]), ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['image']);

        $this->assertSame([], Storage::disk('public')->allFiles());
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

    public function test_update_without_a_new_image_keeps_the_existing_image(): void
    {
        Storage::fake('public');
        $path = 'events/uploads/11111111-1111-4111-8111-111111111111.png';
        Storage::disk('public')->put($path, 'existing-image');
        $event = $this->createEvent('DRAFT', ['image_path' => $path]);

        $this->actingAs($this->createAdmin(), 'sanctum')
            ->patchJson("/api/v1/admin/events/{$event->id}", ['name' => 'Renamed Event'])
            ->assertOk()
            ->assertJsonPath('data.event.image_path', $path);

        Storage::disk('public')->assertExists($path);
    }

    public function test_update_replaces_an_unshared_image_after_database_success(): void
    {
        Storage::fake('public');
        $oldPath = 'events/uploads/22222222-2222-4222-8222-222222222222.png';
        Storage::disk('public')->put($oldPath, 'old-image');
        $event = $this->createEvent('DRAFT', ['image_path' => $oldPath]);

        $response = $this->actingAs($this->createAdmin(), 'sanctum')
            ->post("/api/v1/admin/events/{$event->id}", [
                '_method' => 'PATCH',
                'image' => $this->validPng('replacement.png'),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $newPath = $response->json('data.event.image_path');
        $this->assertNotSame($oldPath, $newPath);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($newPath);
    }

    public function test_update_keeps_a_replaced_image_while_another_event_uses_it(): void
    {
        Storage::fake('public');
        $sharedPath = 'events/uploads/33333333-3333-4333-8333-333333333333.png';
        Storage::disk('public')->put($sharedPath, 'shared-image');
        $event = $this->createEvent('DRAFT', ['image_path' => $sharedPath]);
        $this->createEvent('DRAFT', ['image_path' => $sharedPath]);

        $this->actingAs($this->createAdmin(), 'sanctum')
            ->post("/api/v1/admin/events/{$event->id}", [
                '_method' => 'PATCH',
                'image' => $this->validPng('replacement.png'),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        Storage::disk('public')->assertExists($sharedPath);
    }

    public function test_update_can_remove_the_existing_image(): void
    {
        Storage::fake('public');
        $path = 'events/uploads/44444444-4444-4444-8444-444444444444.png';
        Storage::disk('public')->put($path, 'existing-image');
        $event = $this->createEvent('DRAFT', ['image_path' => $path]);

        $this->actingAs($this->createAdmin(), 'sanctum')
            ->patchJson("/api/v1/admin/events/{$event->id}", ['remove_image' => true])
            ->assertOk()
            ->assertJsonPath('data.event.image_path', null)
            ->assertJsonPath('data.event.image_url', null);

        Storage::disk('public')->assertMissing($path);
    }

    public function test_database_failure_removes_new_upload_and_preserves_old_image(): void
    {
        Storage::fake('public');
        $oldPath = 'events/uploads/55555555-5555-4555-8555-555555555555.png';
        Storage::disk('public')->put($oldPath, 'old-image');
        $event = $this->createEvent('DRAFT', ['image_path' => $oldPath]);
        $this->actingAs($this->createAdmin(), 'sanctum');
        Event::updating(fn () => throw new RuntimeException('Simulated database failure.'));

        try {
            $this->withoutExceptionHandling();
            $this->post("/api/v1/admin/events/{$event->id}", [
                '_method' => 'PATCH',
                'image' => $this->validPng('replacement.png'),
            ], ['Accept' => 'application/json']);
            $this->fail('Expected the simulated database failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated database failure.', $exception->getMessage());
        } finally {
            Event::flushEventListeners();
        }

        $this->assertSame($oldPath, $event->fresh()->image_path);
        Storage::disk('public')->assertExists($oldPath);
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    public function test_storage_failure_does_not_change_the_existing_image(): void
    {
        Storage::fake('public');
        $oldPath = 'events/uploads/66666666-6666-4666-8666-666666666666.png';
        Storage::disk('public')->put($oldPath, 'old-image');
        $event = $this->createEvent('DRAFT', ['image_path' => $oldPath]);
        $images = \Mockery::mock(EventImageService::class);
        $images->shouldReceive('store')->once()->andThrow(new RuntimeException('Simulated storage failure.'));
        $this->app->instance(EventImageService::class, $images);
        $this->actingAs($this->createAdmin(), 'sanctum');

        try {
            $this->withoutExceptionHandling();
            $this->post("/api/v1/admin/events/{$event->id}", [
                '_method' => 'PATCH',
                'image' => $this->validPng('replacement.png'),
            ], ['Accept' => 'application/json']);
            $this->fail('Expected the simulated storage failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated storage failure.', $exception->getMessage());
        }

        $this->assertSame($oldPath, $event->fresh()->image_path);
        Storage::disk('public')->assertExists($oldPath);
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

    public function test_existing_bookings_payments_and_tickets_remain_visible_after_the_event_ends(): void
    {
        $now = Carbon::parse('2027-01-01 12:00:00', 'UTC');
        $this->travelTo($now);
        $user = User::factory()->create();
        $event = $this->createEvent('PUBLISHED', [
            'start_at' => $now->copy()->subHours(2),
            'end_at' => $now,
        ]);
        $ticketType = TicketType::forceCreate([
            'event_id' => $event->id,
            'name' => 'General Admission',
            'price' => 12.50,
            'total_quantity' => 1,
            'sold_quantity' => 1,
        ]);
        $booking = Booking::forceCreate([
            'code' => "BOOKING-HISTORIC-{$this->runIdentifier}",
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => 'CONFIRMED',
            'total_amount' => 12.50,
            'expires_at' => $now->copy()->subHour(),
            'confirmed_at' => $now->copy()->subHour(),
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
            'transaction_code' => "PAYMENT-HISTORIC-{$this->runIdentifier}",
            'provider' => 'test',
            'amount' => 12.50,
            'status' => 'SUCCEEDED',
            'paid_at' => $now->copy()->subHour(),
        ]);
        $ticket = Ticket::forceCreate([
            'booking_id' => $booking->id,
            'booking_item_id' => $bookingItem->id,
            'ticket_code' => "TICKET-HISTORIC-{$this->runIdentifier}",
            'status' => 'VALID',
            'issued_at' => $now->copy()->subHour(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/bookings/{$booking->code}")
            ->assertOk()
            ->assertJsonPath('data.booking.id', $booking->id)
            ->assertJsonPath('data.booking.payments.0.id', $payment->id)
            ->assertJsonPath('data.booking.tickets.0.id', $ticket->id);

        $this->getJson("/api/v1/payments/{$payment->id}")
            ->assertOk()
            ->assertJsonPath('data.payment.id', $payment->id);
        $this->getJson("/api/v1/tickets/{$ticket->id}")
            ->assertOk()
            ->assertJsonPath('data.ticket.id', $ticket->id);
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

    public function test_sale_end_may_precede_or_equal_event_start_but_cannot_follow_it(): void
    {
        $admin = $this->createAdmin();
        $this->actingAs($admin, 'sanctum');

        $this->postJson('/api/v1/admin/events', $this->eventInput([
            'slug' => 'sale-ends-before-start-'.$this->runIdentifier,
            'sale_end_at' => '2027-01-10 09:59:59',
        ]))
            ->assertCreated();

        $equal = $this->postJson('/api/v1/admin/events', $this->eventInput([
            'slug' => 'sale-ends-at-start-'.$this->runIdentifier,
            'start_at' => '2027-01-10T10:00:00+07:00',
            'end_at' => '2027-01-10T18:00:00+07:00',
            'sale_end_at' => '2027-01-10T03:00:00Z',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.event.start_at', '2027-01-10T03:00:00.000000Z')
            ->assertJsonPath('data.event.sale_end_at', '2027-01-10T03:00:00.000000Z');

        $this->assertNotNull($equal->json('data.event.id'));

        $this->postJson('/api/v1/admin/events', $this->eventInput([
            'slug' => 'sale-ends-after-start-'.$this->runIdentifier,
            'start_at' => '2027-01-10T10:00:00+07:00',
            'sale_end_at' => '2027-01-10T03:00:01Z',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sale_end_at'])
            ->assertJsonPath(
                'errors.sale_end_at.0',
                'Thời gian kết thúc bán phải trước hoặc bằng thời gian bắt đầu sự kiện.'
            );
    }

    public function test_partial_event_updates_validate_effective_sale_end_against_event_start(): void
    {
        $admin = $this->createAdmin();
        $event = $this->createEvent('DRAFT', [
            'start_at' => '2027-01-10 10:00:00',
            'end_at' => '2027-01-10 18:00:00',
            'sale_start_at' => '2026-12-20 10:00:00',
            'sale_end_at' => '2027-01-09 18:00:00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/events/{$event->id}", [
                'sale_end_at' => '2027-01-10T10:00:01Z',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sale_end_at']);

        $this->patchJson("/api/v1/admin/events/{$event->id}", [
            'start_at' => '2027-01-09 18:00:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.event.start_at', '2027-01-09T18:00:00.000000Z')
            ->assertJsonPath('data.event.sale_end_at', '2027-01-09T18:00:00.000000Z');
    }

    public function test_event_date_fields_keep_existing_required_contract(): void
    {
        $this->actingAs($this->createAdmin(), 'sanctum')
            ->postJson('/api/v1/admin/events', $this->eventInput([
                'sale_end_at' => null,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sale_end_at'])
            ->assertJsonPath('errors.sale_end_at.0', 'Vui lòng nhập thời gian kết thúc bán.');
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

    private function validPng(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pngContent());
    }

    private function oversizedPng(string $name): UploadedFile
    {
        $content = $this->pngContent();

        return UploadedFile::fake()->createWithContent(
            $name,
            $content.str_repeat("\0", (5121 * 1024) - strlen($content))
        );
    }

    private function pngContent(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII=',
            true
        );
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
