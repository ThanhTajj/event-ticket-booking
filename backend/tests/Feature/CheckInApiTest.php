<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class CheckInApiTest extends TestCase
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
            Carbon::setTestNow();
            parent::tearDown();
        }
    }

    public function test_guest_and_non_admin_cannot_lookup_check_in_or_view_history(): void
    {
        $this->postJson('/api/v1/admin/check-ins/lookup', [
            'ticket_code' => 'TK-TEST',
        ])->assertUnauthorized();

        $user = $this->createUser('user');

        foreach ([
            fn () => $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/check-ins/lookup', [
                'ticket_code' => 'TK-TEST',
            ]),
            fn () => $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/check-ins', [
                'ticket_code' => 'TK-TEST',
            ]),
            fn () => $this->actingAs($user, 'sanctum')->getJson('/api/v1/admin/check-ins'),
        ] as $request) {
            $request()->assertForbidden();
        }
    }

    public function test_admin_can_lookup_and_check_in_valid_ticket(): void
    {
        [$admin, $ticket] = $this->createTicket();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins/lookup', [
                'ticket_code' => $ticket->ticket_code,
            ])
            ->assertOk()
            ->assertJsonPath('data.ticket.id', $ticket->id)
            ->assertJsonPath('data.ticket.status', 'VALID')
            ->assertJsonPath('data.ticket.booking.status', 'CONFIRMED')
            ->assertJsonPath('data.ticket.check_in', null)
            ->assertJsonMissingPath('data.ticket.user');

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', [
                'ticket_code' => $ticket->ticket_code,
                'user_id' => 999999,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', [
                'ticket_code' => $ticket->ticket_code,
            ])
            ->assertCreated()
            ->assertJsonPath('data.check_in.checked_in_by.id', $admin->id)
            ->assertJsonPath('data.check_in.ticket.id', $ticket->id)
            ->assertJsonPath('data.check_in.ticket.status', 'USED');

        $this->assertSame('USED', $ticket->fresh()->status);
        $this->assertSame(1, CheckIn::query()->where('ticket_id', $ticket->id)->count());
        $response->assertJsonMissingPath('data.check_in.ticket.user');
        $response->assertJsonMissingPath('data.check_in.ticket.booking.id');
    }

    public function test_missing_ticket_returns_not_found_for_lookup_and_check_in(): void
    {
        $admin = $this->createUser('admin');

        foreach ([
            '/api/v1/admin/check-ins/lookup',
            '/api/v1/admin/check-ins',
        ] as $url) {
            $this->actingAs($admin, 'sanctum')
                ->postJson($url, ['ticket_code' => 'TK-NOT-FOUND'])
                ->assertNotFound()
                ->assertJsonPath('code', 'TICKET_NOT_FOUND');
        }
    }

    public function test_void_used_and_unconfirmed_tickets_are_rejected(): void
    {
        $admin = $this->createUser('admin');
        [, $voidTicket] = $this->createTicket($admin, 'VOID');
        [, $usedTicket] = $this->createTicket($admin, 'VALID');
        [, $pendingTicket] = $this->createTicket($admin, 'VALID', 'PENDING_PAYMENT');
        [, $cancelledEventTicket] = $this->createTicket(
            $admin,
            'VALID',
            'CONFIRMED',
            'CANCELLED'
        );
        CheckIn::forceCreate([
            'ticket_id' => $usedTicket->id,
            'checked_in_by' => $admin->id,
            'checked_in_at' => now()->subMinute(),
        ]);
        $usedTicket->forceFill(['status' => 'USED'])->save();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $voidTicket->ticket_code])
            ->assertConflict()
            ->assertJsonPath('code', 'TICKET_NOT_VALID');
        $this->assertSame('VOID', $voidTicket->fresh()->status);
        $this->assertSame(0, CheckIn::query()->where('ticket_id', $voidTicket->id)->count());

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $pendingTicket->ticket_code])
            ->assertConflict()
            ->assertJsonPath('code', 'TICKET_NOT_VALID');
        $this->assertSame('VALID', $pendingTicket->fresh()->status);
        $this->assertSame(0, CheckIn::query()->where('ticket_id', $pendingTicket->id)->count());

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $cancelledEventTicket->ticket_code])
            ->assertConflict()
            ->assertJsonPath('code', 'TICKET_NOT_VALID');
        $this->assertSame('VALID', $cancelledEventTicket->fresh()->status);
        $this->assertSame(
            0,
            CheckIn::query()->where('ticket_id', $cancelledEventTicket->id)->count()
        );

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $usedTicket->ticket_code])
            ->assertConflict()
            ->assertJsonPath('code', 'TICKET_ALREADY_USED');

        $response->assertJsonMissingPath('data');
        $this->assertSame('USED', $usedTicket->fresh()->status);
        $this->assertSame(1, CheckIn::query()->where('ticket_id', $usedTicket->id)->count());
    }

    public function test_check_in_before_event_starts_is_rejected_without_changes(): void
    {
        $now = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($now);
        [$admin, $ticket] = $this->createTicket(
            eventStartAt: $now->copy()->addSecond(),
            eventEndAt: $now->copy()->addHour()
        );

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $ticket->ticket_code])
            ->assertConflict()
            ->assertJsonPath('code', 'EVENT_NOT_STARTED');

        $this->assertSame('VALID', $ticket->fresh()->status);
        $this->assertSame(0, CheckIn::query()->where('ticket_id', $ticket->id)->count());
    }

    public function test_check_in_at_event_start_is_allowed(): void
    {
        $now = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($now);
        [$admin, $ticket] = $this->createTicket(
            eventStartAt: $now,
            eventEndAt: $now->copy()->addHour()
        );

        $this->assertCheckInAllowed($admin, $ticket);
    }

    public function test_check_in_during_event_is_allowed(): void
    {
        $now = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($now);
        [$admin, $ticket] = $this->createTicket(
            eventStartAt: $now->copy()->subHour(),
            eventEndAt: $now->copy()->addHour()
        );

        $this->assertCheckInAllowed($admin, $ticket);
    }

    public function test_check_in_at_event_end_is_allowed(): void
    {
        $now = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($now);
        [$admin, $ticket] = $this->createTicket(
            eventStartAt: $now->copy()->subHour(),
            eventEndAt: $now
        );

        $this->assertCheckInAllowed($admin, $ticket);
    }

    public function test_check_in_after_event_ends_is_rejected_without_changes(): void
    {
        $now = Carbon::parse('2026-12-17 10:00:00', 'UTC');
        Carbon::setTestNow($now);
        [$admin, $ticket] = $this->createTicket(
            eventStartAt: $now->copy()->subHours(2),
            eventEndAt: $now->copy()->subSecond()
        );

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $ticket->ticket_code])
            ->assertConflict()
            ->assertJsonPath('code', 'EVENT_ALREADY_ENDED');

        $this->assertSame('VALID', $ticket->fresh()->status);
        $this->assertSame(0, CheckIn::query()->where('ticket_id', $ticket->id)->count());
    }

    public function test_admin_history_contains_safe_ticket_and_operator_details(): void
    {
        [$admin, $ticket] = $this->createTicket();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $ticket->ticket_code])
            ->assertCreated();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/check-ins')
            ->assertOk()
            ->assertJsonCount(1, 'data.check_ins')
            ->assertJsonPath('data.check_ins.0.ticket.id', $ticket->id)
            ->assertJsonPath('data.check_ins.0.checked_in_by.id', $admin->id);

        $response->assertJsonMissingPath('data.check_ins.0.ticket.user');
        $response->assertJsonMissingPath('data.check_ins.0.ticket.payment');
        $response->assertJsonMissingPath('data.check_ins.0.checked_in_by.email');
    }

    public function test_concurrent_check_ins_create_exactly_one_record(): void
    {
        DB::commit();
        $this->testTransactionStarted = false;

        $firstAdmin = $this->createUser('admin');
        $secondAdmin = $this->createUser('admin');
        [$owner, $event, $ticketType] = $this->ticketBaseFixture();
        $ticket = $this->forceCreateTicket($owner, $event, $ticketType);

        try {
            $results = $this->runConcurrentWorkers($ticket->ticket_code, [
                $firstAdmin->id,
                $secondAdmin->id,
            ]);

            $successes = array_values(array_filter(
                $results,
                fn (array $result): bool => $result['result'] === 'success'
            ));
            $failures = array_values(array_filter(
                $results,
                fn (array $result): bool => $result['result'] === 'error'
            ));

            $this->assertCount(1, $successes);
            $this->assertCount(1, $failures);
            $this->assertSame('TICKET_ALREADY_USED', $failures[0]['code']);
            $this->assertSame(409, $failures[0]['status']);
            $this->assertSame('USED', $ticket->fresh()->status);
            $this->assertSame(1, CheckIn::query()->where('ticket_id', $ticket->id)->count());
        } finally {
            $this->deleteFixture($ticket, $firstAdmin, $secondAdmin);
        }
    }

    private function createTicket(
        ?User $knownAdmin = null,
        string $ticketStatus = 'VALID',
        string $bookingStatus = 'CONFIRMED',
        string $eventStatus = 'PUBLISHED',
        ?Carbon $eventStartAt = null,
        ?Carbon $eventEndAt = null
    ): array {
        $admin = $knownAdmin ?? $this->createUser('admin');
        [$owner, $event, $ticketType] = $this->ticketBaseFixture(
            $eventStatus,
            $eventStartAt,
            $eventEndAt
        );
        $ticket = $this->forceCreateTicket($owner, $event, $ticketType, $ticketStatus, $bookingStatus);

        return [$admin, $ticket];
    }

    private function ticketBaseFixture(
        string $eventStatus = 'PUBLISHED',
        ?Carbon $eventStartAt = null,
        ?Carbon $eventEndAt = null
    ): array {
        $owner = $this->createUser('user');
        $eventAdmin = $this->createUser('admin');
        $startAt = $eventStartAt ?? now()->subHour();
        $endAt = $eventEndAt ?? now()->addHour();
        $event = Event::forceCreate([
            'name' => 'Check-in Event',
            'slug' => 'check-in-event-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'location' => 'Test venue',
            'start_at' => $startAt,
            'end_at' => $endAt,
            'sale_start_at' => $startAt->copy()->subHour(),
            'sale_end_at' => $startAt->copy(),
            'status' => $eventStatus,
            'created_by' => $eventAdmin->id,
        ]);
        $ticketType = TicketType::forceCreate([
            'event_id' => $event->id,
            'name' => 'Vé thường',
            'description' => null,
            'price' => '1000.00',
            'total_quantity' => 100,
            'reserved_quantity' => 0,
            'sold_quantity' => 10,
            'sale_start_at' => null,
            'sale_end_at' => null,
            'status' => 'ACTIVE',
        ]);

        return [$owner, $event, $ticketType];
    }

    private function assertCheckInAllowed(User $admin, Ticket $ticket): void
    {
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/check-ins', ['ticket_code' => $ticket->ticket_code])
            ->assertCreated();

        $this->assertSame('USED', $ticket->fresh()->status);
        $this->assertSame(1, CheckIn::query()->where('ticket_id', $ticket->id)->count());
    }

    private function forceCreateTicket(
        User $owner,
        Event $event,
        TicketType $ticketType,
        string $ticketStatus = 'VALID',
        string $bookingStatus = 'CONFIRMED'
    ): Ticket {
        $booking = Booking::forceCreate([
            'code' => 'BK-CHECKIN-'.strtoupper(bin2hex(random_bytes(8))),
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
            'status' => $ticketStatus,
            'issued_at' => now(),
        ]);
    }

    private function createUser(string $role): User
    {
        return User::forceCreate([
            'name' => 'Check-in '.strtoupper(bin2hex(random_bytes(3))),
            'email' => 'checkin-'.bin2hex(random_bytes(8)).'@example.test',
            'password' => 'test-password',
            'role' => $role,
        ]);
    }

    private function runConcurrentWorkers(string $ticketCode, array $adminIds): array
    {
        $startAt = (int) round(microtime(true) * 1000) + 250;
        $processes = [];

        foreach ($adminIds as $adminId) {
            $pipes = [];
            $process = proc_open([
                PHP_BINARY,
                base_path('tests/Concurrency/check_in_worker.php'),
                (string) $adminId,
                $ticketCode,
                (string) $startAt,
            ], [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path(), IsolatedTestDatabase::environmentForWorkers());

            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        return array_map(function (array $entry): array {
            [$process, $pipes] = $entry;
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $stderr);

            return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        }, $processes);
    }

    private function deleteFixture(Ticket $ticket, User $firstAdmin, User $secondAdmin): void
    {
        DB::transaction(function () use ($ticket, $firstAdmin, $secondAdmin): void {
            $booking = $ticket->booking()->firstOrFail();
            $item = $ticket->bookingItem()->firstOrFail();
            $event = $booking->event()->firstOrFail();
            $ticketType = $item->ticketType()->firstOrFail();
            $owner = $booking->user()->firstOrFail();
            $eventAdminId = $event->created_by;

            CheckIn::query()->where('ticket_id', $ticket->id)->delete();
            Ticket::query()->whereKey($ticket->id)->delete();
            BookingItem::query()->whereKey($item->id)->delete();
            Booking::query()->whereKey($booking->id)->delete();
            TicketType::query()->whereKey($ticketType->id)->delete();
            Event::query()->whereKey($event->id)->delete();
            User::query()->whereKey($owner->id)->delete();
            User::query()->whereIn('id', array_unique([
                $firstAdmin->id,
                $secondAdmin->id,
                $eventAdminId,
            ]))->delete();
        });
    }
}
