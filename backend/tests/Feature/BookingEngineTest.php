<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Event;
use App\Models\IdempotencyKey;
use App\Models\TicketType;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class BookingEngineTest extends TestCase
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

    public function test_authenticated_user_can_create_booking_and_inventory_is_reserved(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['price' => 12.50, 'total_quantity' => 5]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'booking-success-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.booking.status', 'PENDING_PAYMENT')
            ->assertJsonPath('data.booking.total_amount', '25.00')
            ->assertJsonPath('data.booking.booking_items.0.unit_price_snapshot', '12.50')
            ->assertJsonPath('data.booking.booking_items.0.subtotal', '25.00');

        $this->assertDatabaseHas('ticket_types', [
            'id' => $ticketType->id,
            'reserved_quantity' => 2,
            'sold_quantity' => 0,
        ]);

        $booking = Booking::query()->firstOrFail();
        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'from_status' => null,
            'to_status' => 'PENDING_PAYMENT',
        ]);
    }

    public function test_guest_cannot_create_booking(): void
    {
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event);

        $this->withHeader('Idempotency-Key', 'guest-key')
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ])
            ->assertUnauthorized();
    }

    public function test_missing_idempotency_key_is_rejected(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ])
            ->assertUnprocessable();
    }

    public function test_event_must_be_published(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('DRAFT');
        $ticketType = $this->createTicketType($event);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'draft-event-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'EVENT_NOT_ON_SALE');
    }

    public function test_booking_cannot_be_created_when_event_end_time_is_reached(): void
    {
        $now = Carbon::parse('2027-01-01 12:00:00', 'UTC');
        $this->travelTo($now);
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED', [
            'start_at' => $now->copy()->subHour(),
            'end_at' => $now,
            'sale_start_at' => $now->copy()->subHour(),
            'sale_end_at' => $now->copy()->addHour(),
        ]);
        $ticketType = $this->createTicketType($event);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'ended-event-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'EVENT_NOT_ON_SALE');

        $this->assertDatabaseMissing('bookings', [
            'user_id' => $user->id,
            'event_id' => $event->id,
        ]);
        $this->assertSame(0, $ticketType->fresh()->reserved_quantity);
    }

    public function test_ticket_type_must_be_active(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['status' => 'INACTIVE']);

        $this->assertBookingConflict($user, $event, $ticketType, 'TICKET_TYPE_UNAVAILABLE');
    }

    public function test_booking_before_event_sale_window_is_rejected(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED', [
            'sale_start_at' => now()->addHour(),
            'sale_end_at' => now()->addHours(2),
        ]);
        $ticketType = $this->createTicketType($event, [
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHours(3),
        ]);

        $this->assertBookingConflict($user, $event, $ticketType, 'TICKET_TYPE_UNAVAILABLE');
    }

    public function test_booking_after_event_sale_window_is_rejected(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED', [
            'sale_start_at' => now()->subHours(2),
            'sale_end_at' => now()->subHour(),
        ]);
        $ticketType = $this->createTicketType($event, [
            'sale_start_at' => now()->subHours(2),
            'sale_end_at' => now()->addHour(),
        ]);

        $this->assertBookingConflict($user, $event, $ticketType, 'TICKET_TYPE_UNAVAILABLE');
    }

    public function test_legacy_ticket_type_sale_window_cannot_restrict_an_event_window(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED', [
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
        ]);
        $ticketType = $this->createTicketType($event, [
            'sale_start_at' => now()->addMinute(),
            'sale_end_at' => now()->addHours(2),
        ]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'legacy-window-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ])
            ->assertCreated();
    }

    public function test_booking_and_public_visibility_use_only_the_event_sale_window(): void
    {
        $now = Carbon::parse('2027-01-01 12:00:00', 'UTC');
        $this->travelTo($now);
        $user = $this->createUser();
        $pastStart = $now->copy()->subHours(2);
        $pastEnd = $now->copy()->subHour();
        $futureStart = $now->copy()->addHour();
        $futureEnd = $now->copy()->addHours(2);

        $cases = [
            'open event, empty legacy window' => [$pastStart, $futureEnd, null, null, true],
            'open event, restrictive legacy start' => [$pastStart, $futureEnd, $futureStart, $futureEnd, true],
            'open event, expired legacy end' => [$pastStart, $futureEnd, $pastStart, $pastEnd, true],
            'event before start, permissive legacy window' => [$futureStart, $futureEnd, $pastStart, $futureEnd, false],
            'event after end, permissive legacy window' => [$pastStart, $pastEnd, $pastStart, $futureEnd, false],
            'event start boundary' => [$now, $futureEnd, $futureStart, $futureEnd, true],
            'event end boundary' => [$pastStart, $now, $pastStart, $pastEnd, true],
        ];

        foreach ($cases as $label => [$eventStart, $eventEnd, $ticketStart, $ticketEnd, $eligible]) {
            $event = $this->createEvent('PUBLISHED', [
                'sale_start_at' => $eventStart,
                'sale_end_at' => $eventEnd,
            ]);
            $ticketType = $this->createTicketType($event, [
                'sale_start_at' => $ticketStart,
                'sale_end_at' => $ticketEnd,
            ]);

            $publicResponse = $this->getJson("/api/v1/events/{$event->slug}")->assertOk();
            $this->assertSame($eligible ? [$ticketType->id] : [], array_column(
                $publicResponse->json('data.event.ticket_types'),
                'id'
            ), $label);

            $response = $this->actingAs($user, 'sanctum')
                ->withHeader('Idempotency-Key', 'window-'.$ticketType->id.'-'.$this->runIdentifier)
                ->postJson('/api/v1/bookings', [
                    'event_id' => $event->id,
                    'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
                ]);

            if ($eligible) {
                $response->assertCreated()
                    ->assertJsonPath('data.booking.booking_items.0.ticket_type_id', $ticketType->id)
                    ->assertJsonPath('data.booking.booking_items.0.quantity', 2);
            } else {
                $response->assertStatus(409)->assertJsonPath('code', 'TICKET_TYPE_UNAVAILABLE');
                $this->assertDatabaseMissing('booking_items', ['ticket_type_id' => $ticketType->id]);
            }

            $this->assertSame($eligible ? 2 : 0, $ticketType->fresh()->reserved_quantity, $label);
        }
    }

    public function test_booking_and_public_visibility_match_at_microsecond_sale_boundaries(): void
    {
        $start = Carbon::parse('2027-01-01 12:00:00', 'UTC');
        $end = $start->copy()->addHour();
        $this->travelTo($start);
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED', [
            'sale_start_at' => $start,
            'sale_end_at' => $end,
        ]);
        $ticketTypes = [
            $this->createTicketType($event),
            $this->createTicketType($event, ['sale_end_at' => $end]),
            $this->createTicketType($event, ['sale_start_at' => $start]),
            $this->createTicketType($event, ['sale_start_at' => $start, 'sale_end_at' => $end]),
        ];

        foreach ([
            [$start->copy()->subMicrosecond(), false],
            [$start, true],
            [$end, true],
            [$end->copy()->addMicrosecond(), false],
        ] as $index => [$time, $eligible]) {
            $this->travelTo($time);
            $publicResponse = $this->getJson("/api/v1/events/{$event->slug}")->assertOk();
            $this->assertSame(
                $eligible ? array_map(fn (TicketType $ticketType) => $ticketType->id, $ticketTypes) : [],
                array_column($publicResponse->json('data.event.ticket_types'), 'id')
            );

            foreach ($ticketTypes as $ticketType) {
                $before = $ticketType->fresh()->reserved_quantity;
                $response = $this->actingAs($user, 'sanctum')
                    ->withHeader('Idempotency-Key', "boundary-{$index}-{$ticketType->id}-{$this->runIdentifier}")
                    ->postJson('/api/v1/bookings', [
                        'event_id' => $event->id,
                        'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
                    ]);

                if ($eligible) {
                    $response->assertCreated();
                } else {
                    $response->assertStatus(409)->assertJsonPath('code', 'TICKET_TYPE_UNAVAILABLE');
                }

                $this->assertSame($before + ($eligible ? 1 : 0), $ticketType->fresh()->reserved_quantity);
            }
        }
    }

    public function test_invalid_quantity_and_client_supplied_pricing_are_rejected(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'invalid-quantity-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 0]],
            ])
            ->assertUnprocessable();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'spoofed-price-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [[
                    'ticket_type_id' => $ticketType->id,
                    'quantity' => 1,
                    'unit_price' => 0.01,
                    'subtotal' => 0.01,
                ]],
            ])
            ->assertUnprocessable();
    }

    public function test_insufficient_inventory_does_not_create_partial_booking(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $available = $this->createTicketType($event, ['total_quantity' => 2]);
        $soldOut = $this->createTicketType($event, ['total_quantity' => 1, 'reserved_quantity' => 1]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'insufficient-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [
                    ['ticket_type_id' => $available->id, 'quantity' => 1],
                    ['ticket_type_id' => $soldOut->id, 'quantity' => 1],
                ],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_TICKETS');

        $this->assertDatabaseCount('bookings', 0);
        $this->assertSame(0, $available->fresh()->reserved_quantity);
    }

    public function test_multiple_ticket_types_and_duplicate_rows_are_normalized(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $general = $this->createTicketType($event, ['name' => 'General', 'price' => 10, 'total_quantity' => 10]);
        $vip = $this->createTicketType($event, ['name' => 'VIP', 'price' => 25.50, 'total_quantity' => 10]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'multiple-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [
                    ['ticket_type_id' => $general->id, 'quantity' => 1],
                    ['ticket_type_id' => $general->id, 'quantity' => 2],
                    ['ticket_type_id' => $vip->id, 'quantity' => 1],
                ],
            ])
            ->assertCreated()
            ->assertJsonCount(2, 'data.booking.booking_items')
            ->assertJsonPath('data.booking.total_amount', '55.50');

        $this->assertDatabaseHas('booking_items', [
            'ticket_type_id' => $general->id,
            'quantity' => 3,
            'unit_price' => 10.00,
            'subtotal' => 30.00,
        ]);
        $this->assertDatabaseHas('booking_items', [
            'ticket_type_id' => $vip->id,
            'quantity' => 1,
            'unit_price' => 25.50,
            'subtotal' => 25.50,
        ]);
    }

    public function test_database_price_is_snapshotted_not_client_price(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['price' => 19.99]);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'snapshot-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.booking.total_amount', '39.98')
            ->assertJsonPath('data.booking.booking_items.0.unit_price_snapshot', '19.99');

        $this->assertDatabaseHas('booking_items', [
            'ticket_type_id' => $ticketType->id,
            'quantity' => 2,
            'unit_price' => 19.99,
            'subtotal' => 39.98,
        ]);
    }

    public function test_same_key_and_payload_returns_existing_booking_without_incrementing_inventory(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['total_quantity' => 5]);
        $payload = [
            'event_id' => $event->id,
            'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
        ];

        $first = $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'same-key-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', $payload)
            ->assertCreated();

        $code = $first->json('data.booking.code');

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'same-key-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', $payload)
            ->assertOk()
            ->assertJsonPath('data.booking.code', $code);

        $this->assertDatabaseCount('bookings', 1);
        $this->assertSame(2, $ticketType->fresh()->reserved_quantity);
    }

    public function test_completed_idempotency_resource_missing_does_not_create_a_new_booking(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['total_quantity' => 5]);
        $payload = [
            'event_id' => $event->id,
            'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
        ];
        $key = 'missing-resource-'.$this->runIdentifier;

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', $payload)
            ->assertCreated();

        $idempotency = IdempotencyKey::query()
            ->where('user_id', $user->id)
            ->where('key', $key)
            ->firstOrFail();
        $booking = Booking::query()->findOrFail($idempotency->resource_id);

        $booking->statusHistories()->delete();
        $booking->bookingItems()->delete();
        $booking->delete();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_RESOURCE_MISSING');

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseHas('idempotency_keys', [
            'id' => $idempotency->id,
            'status' => 'COMPLETED',
            'resource_type' => 'Booking',
            'resource_id' => $booking->id,
        ]);
    }

    public function test_completed_idempotency_resource_type_must_be_booking(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['total_quantity' => 5]);
        $payload = [
            'event_id' => $event->id,
            'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
        ];
        $key = 'invalid-resource-type-'.$this->runIdentifier;

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', $payload)
            ->assertCreated();

        $idempotency = IdempotencyKey::query()
            ->where('user_id', $user->id)
            ->where('key', $key)
            ->firstOrFail();
        $idempotency->forceFill(['resource_type' => 'Payment']);
        $idempotency->save();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_RESOURCE_MISSING');

        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseHas('idempotency_keys', [
            'id' => $idempotency->id,
            'status' => 'COMPLETED',
            'resource_type' => 'Payment',
        ]);
    }

    public function test_replay_after_expiration_returns_current_expired_booking(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 12:00:00', 'UTC'));
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['total_quantity' => 5]);
        $payload = [
            'event_id' => $event->id,
            'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
        ];
        $key = 'expired-replay-'.$this->runIdentifier;

        $first = $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', $payload)
            ->assertCreated();

        $bookingCode = $first->json('data.booking.code');
        $booking = Booking::query()->where('code', $bookingCode)->firstOrFail();
        $booking->expires_at = now()->subMinute();
        $booking->save();

        app(BookingService::class)->expireExpiredBookings();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/bookings', $payload)
            ->assertOk()
            ->assertJsonPath('data.booking.status', 'EXPIRED')
            ->assertJsonPath('data.booking.code', $bookingCode);
    }

    public function test_same_key_with_different_payload_returns_conflict(): void
    {
        $user = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event);

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'different-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ])
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'different-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 2]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    }

    public function test_two_users_cannot_reserve_the_last_ticket(): void
    {
        $firstUser = $this->createUser();
        $secondUser = $this->createUser();
        $event = $this->createEvent('PUBLISHED');
        $ticketType = $this->createTicketType($event, ['total_quantity' => 1]);
        $payload = [
            'event_id' => $event->id,
            'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
        ];

        $this->actingAs($firstUser, 'sanctum')
            ->withHeader('Idempotency-Key', 'last-ticket-a-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', $payload)
            ->assertCreated();

        $this->actingAs($secondUser, 'sanctum')
            ->withHeader('Idempotency-Key', 'last-ticket-b-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', $payload)
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_TICKETS');

        $this->assertDatabaseCount('bookings', 1);
        $this->assertSame(1, $ticketType->fresh()->reserved_quantity);
    }

    private function assertBookingConflict(User $user, Event $event, TicketType $ticketType, string $code): void
    {
        $this->actingAs($user, 'sanctum')
            ->withHeader('Idempotency-Key', 'conflict-'.$ticketType->id.'-'.$this->runIdentifier)
            ->postJson('/api/v1/bookings', [
                'event_id' => $event->id,
                'items' => [['ticket_type_id' => $ticketType->id, 'quantity' => 1]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', $code);
    }

    private function createUser(): User
    {
        return User::forceCreate([
            'name' => 'Booking Test User',
            'email' => "booking-{$this->runIdentifier}-".bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ]);
    }

    private function createEvent(string $status, array $overrides = []): Event
    {
        $admin = User::forceCreate([
            'name' => 'Booking Admin',
            'email' => "booking-admin-{$this->runIdentifier}-".bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => 'admin',
        ]);

        return Event::forceCreate(array_merge([
            'name' => 'Booking Test Event',
            'slug' => 'booking-event-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'location' => 'Test venue',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(11),
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
            'status' => $status,
            'created_by' => $admin->id,
        ], $overrides));
    }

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
            'sale_start_at' => null,
            'sale_end_at' => null,
            'status' => 'ACTIVE',
        ], $overrides));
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
