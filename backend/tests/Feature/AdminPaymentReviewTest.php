<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\EventStatus;
use App\Enums\PaymentStatus;
use App\Enums\TicketTypeStatus;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\TicketType;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\BookingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class AdminPaymentReviewTest extends TestCase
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

    public function test_guest_and_non_admin_cannot_access_payment_review_endpoints(): void
    {
        $this->getJson('/api/v1/admin/payment-reviews')->assertUnauthorized();
        $this->getJson('/api/v1/admin/payment-reviews/1')->assertUnauthorized();
        $this->postJson('/api/v1/admin/payment-reviews/1/confirm')->assertUnauthorized();
        $this->postJson('/api/v1/admin/payment-reviews/1/reject', ['reason' => 'No stock'])->assertUnauthorized();
        $this->postJson('/api/v1/admin/payment-reviews/1/complete-refund')->assertUnauthorized();

        $user = $this->createUser('user');

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews')
            ->assertForbidden();
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews/1')
            ->assertForbidden();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/1/confirm')
            ->assertForbidden();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/1/reject', ['reason' => 'No stock'])
            ->assertForbidden();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/1/complete-refund')
            ->assertForbidden();
    }

    public function test_admin_can_list_filter_and_view_payment_review_detail(): void
    {
        $admin = $this->createUser('admin', 'Admin Reviewer');
        $customerA = $this->createUser('user', 'Nguyen Van An', 'an.review@example.test');
        $customerB = $this->createUser('user', 'Tran Thi Binh', 'binh.review@example.test');

        [$eventA, $typeA] = $this->createEventWithTicketType($admin, 'Rock Night', [
            'total_quantity' => 10,
            'reserved_quantity' => 0,
            'sold_quantity' => 1,
        ]);
        [$eventB, $typeB] = $this->createEventWithTicketType($admin, 'Jazz Gala', [
            'total_quantity' => 10,
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
        ]);

        [$bookingA, $paymentA] = $this->createPaymentReviewFixture($customerA, $eventA, $typeA, [
            'quantity' => 2,
            'paid_at' => Carbon::parse('2026-12-18 10:00:00', 'UTC'),
        ]);
        [$bookingB] = $this->createPaymentReviewFixture($customerB, $eventB, $typeB, [
            'quantity' => 1,
            'paid_at' => Carbon::parse('2026-12-15 10:00:00', 'UTC'),
        ]);

        // Normal pending booking must NOT appear in payment-reviews list or detail
        $normalBooking = Booking::forceCreate([
            'code' => 'BK-NORMAL-'.strtoupper(bin2hex(random_bytes(6))),
            'user_id' => $customerA->id,
            'event_id' => $eventA->id,
            'status' => BookingStatus::PENDING_PAYMENT->value,
            'total_amount' => '200000.00',
            'expires_at' => now()->utc()->addMinutes(10),
        ]);

        $listResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.pagination.total', 2);

        $listedIds = collect($listResponse->json('data.payment_reviews'))->pluck('id')->all();
        $this->assertContains($bookingA->id, $listedIds);
        $this->assertContains($bookingB->id, $listedIds);
        $this->assertNotContains($normalBooking->id, $listedIds);

        // Filter by keyword, event_id, and date range
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?keyword=an.review&event_id='.$eventA->id.'&from=2026-12-18&to=2026-12-18')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.payment_reviews.0.id', $bookingA->id);

        // Detail endpoint returns eligibility, inventory, payment, audit history
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews/'.$bookingA->id)
            ->assertOk()
            ->assertJsonPath('data.payment_review.id', $bookingA->id)
            ->assertJsonPath('data.payment_review.payment.id', $paymentA->id)
            ->assertJsonPath('data.payment_review.confirmation_eligibility.can_confirm', true)
            ->assertJsonPath('data.payment_review.inventory_check.all_sufficient', true)
            ->assertJsonPath('data.payment_review.booking_items.0.ticket_type.available_quantity', 9);

        // Non-review booking returns 404 on detail
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews/'.$normalBooking->id)
            ->assertNotFound();
    }

    public function test_payment_review_timezone_validation_fallback_and_day_boundaries(): void
    {
        $admin = $this->createUser('admin', 'Timezone Review Admin');
        $customer = $this->createUser('user', 'Timezone Customer', 'tz.customer@example.test');
        [$event, $ticketType] = $this->createEventWithTicketType($admin, 'Midnight Show');

        // 2026-12-17 16:59:59 UTC = 2026-12-17 23:59:59 Asia/Ho_Chi_Minh
        [$bookingDec17] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'paid_at' => Carbon::parse('2026-12-17 16:59:59', 'UTC'),
        ]);

        // 2026-12-17 17:00:00 UTC = 2026-12-18 00:00:00 Asia/Ho_Chi_Minh
        [$bookingDec18] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'paid_at' => Carbon::parse('2026-12-17 17:00:00', 'UTC'),
        ]);

        // Asia/Ho_Chi_Minh and Asia/Saigon are valid and respect exact day boundaries
        $dec18Response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?from=2026-12-18&to=2026-12-18&timezone=Asia/Ho_Chi_Minh')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);
        $this->assertSame([$bookingDec18->id], collect($dec18Response->json('data.payment_reviews'))->pluck('id')->all());

        $saigonResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?from=2026-12-17&to=2026-12-17&timezone=Asia/Saigon')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);
        $this->assertSame([$bookingDec17->id], collect($saigonResponse->json('data.payment_reviews'))->pluck('id')->all());

        // UTC includes both on 2026-12-17
        $utcResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?from=2026-12-17&to=2026-12-17&timezone=UTC')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);
        $this->assertCount(2, $utcResponse->json('data.payment_reviews'));

        // Invalid timezone & offset rejected with Vietnamese message
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?timezone=Invalid/Zone')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['timezone'])
            ->assertJsonPath('errors.timezone.0', 'Múi giờ không hợp lệ.');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?timezone=%2B07%3A00')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['timezone'])
            ->assertJsonPath('errors.timezone.0', 'Múi giờ không hợp lệ.');

        // Date range error in Vietnamese
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?from=2026-12-18&to=2026-12-17&timezone=Asia/Ho_Chi_Minh')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to'])
            ->assertJsonPath('errors.to.0', 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.');

        // Empty or omitted timezone uses system configured app.timezone
        $previousAppTimezone = config('app.timezone');
        Config::set('app.timezone', 'Asia/Ho_Chi_Minh');
        try {
            $fallbackResponse = $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/admin/payment-reviews?from=2026-12-18&to=2026-12-18&timezone=')
                ->assertOk()
                ->assertJsonPath('data.pagination.total', 1);
            $this->assertSame([$bookingDec18->id], collect($fallbackResponse->json('data.payment_reviews'))->pluck('id')->all());
        } finally {
            Config::set('app.timezone', $previousAppTimezone);
        }
    }

    public function test_admin_confirms_valid_succeeded_payment_with_sufficient_inventory(): void
    {
        $admin = $this->createUser('admin', 'Confirm Admin');
        $customer = $this->createUser('user', 'Customer Confirm');
        [$event, $ticketType] = $this->createEventWithTicketType($admin, 'Tech Summit', [
            'total_quantity' => 5,
            'reserved_quantity' => 1,
            'sold_quantity' => 2,
        ]);

        [$booking, $payment] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'quantity' => 2,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/confirm')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_review.status', BookingStatus::CONFIRMED->value)
            ->assertJsonPath('data.payment_review.payment.status', PaymentStatus::SUCCEEDED->value);

        $this->assertCount(2, $response->json('data.payment_review.tickets'));
        $this->assertSame(BookingStatus::CONFIRMED->value, $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->confirmed_at);
        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
        $this->assertSame(1, $ticketType->fresh()->reserved_quantity);
        $this->assertSame(4, $ticketType->fresh()->sold_quantity);
        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());

        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'actor_id' => $admin->id,
            'from_status' => BookingStatus::PAYMENT_REVIEW->value,
            'to_status' => BookingStatus::CONFIRMED->value,
            'reason' => 'Admin confirmed late payment and issued tickets.',
        ]);

        // Duplicate confirmation attempt is rejected without issuing extra tickets
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/confirm')
            ->assertStatus(409)
            ->assertJsonPath('code', 'BOOKING_NOT_IN_PAYMENT_REVIEW');

        $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
        $this->assertSame(4, $ticketType->fresh()->sold_quantity);
    }

    public function test_confirm_rejects_mismatched_amount_and_non_succeeded_payment(): void
    {
        $admin = $this->createUser('admin', 'Check Admin');
        $customer = $this->createUser('user', 'Customer Mismatch');
        [$event, $ticketType] = $this->createEventWithTicketType($admin, 'Expo Day', [
            'total_quantity' => 10,
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
        ]);

        // 1. Mismatched amount in payment
        [$mismatchBooking] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'quantity' => 2,
            'payment_amount' => '150000.00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews/'.$mismatchBooking->id)
            ->assertOk()
            ->assertJsonPath('data.payment_review.confirmation_eligibility.can_confirm', false)
            ->assertJsonPath('data.payment_review.confirmation_eligibility.reasons.0', 'PAYMENT_AMOUNT_MISMATCH');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$mismatchBooking->id.'/confirm')
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_AMOUNT_MISMATCH');

        $this->assertSame(0, Ticket::query()->where('booking_id', $mismatchBooking->id)->count());
        $this->assertSame(0, $ticketType->fresh()->sold_quantity);

        // 2. Payment not SUCCEEDED (e.g. PENDING)
        [$pendingBooking] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'quantity' => 1,
            'payment_status' => PaymentStatus::PENDING->value,
            'paid_at' => null,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$pendingBooking->id.'/confirm')
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_NOT_SUCCEEDED');

        $this->assertSame(0, Ticket::query()->where('booking_id', $pendingBooking->id)->count());
    }

    public function test_confirm_rejects_when_inventory_is_insufficient(): void
    {
        $admin = $this->createUser('admin', 'Inventory Admin');
        $customer = $this->createUser('user', 'Customer Late');
        [$event, $ticketType] = $this->createEventWithTicketType($admin, 'Sold Out Show', [
            'total_quantity' => 5,
            'reserved_quantity' => 2,
            'sold_quantity' => 2,
        ]);

        // Only 1 available, booking needs 2
        [$booking] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'quantity' => 2,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews/'.$booking->id)
            ->assertOk()
            ->assertJsonPath('data.payment_review.confirmation_eligibility.can_confirm', false)
            ->assertJsonPath('data.payment_review.inventory_check.all_sufficient', false)
            ->assertJsonPath('data.payment_review.confirmation_eligibility.reasons.0', 'INSUFFICIENT_INVENTORY');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/confirm')
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_INVENTORY');

        $this->assertSame(BookingStatus::PAYMENT_REVIEW->value, $booking->fresh()->status);
        $this->assertSame(2, $ticketType->fresh()->sold_quantity);
        $this->assertSame(0, Ticket::query()->where('booking_id', $booking->id)->count());
    }

    public function test_reject_and_manual_refund_workflow_with_audit_trail(): void
    {
        $adminReject = $this->createUser('admin', 'Reject Admin');
        $adminRefund = $this->createUser('admin', 'Finance Admin');
        $customer = $this->createUser('user', 'Customer Refund');
        [$event, $ticketType] = $this->createEventWithTicketType($adminReject, 'Indie Live', [
            'total_quantity' => 5,
            'reserved_quantity' => 0,
            'sold_quantity' => 5,
        ]);

        [$booking, $payment] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'quantity' => 1,
        ]);

        // Cannot complete refund before rejection
        $this->actingAs($adminRefund, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/complete-refund')
            ->assertStatus(409)
            ->assertJsonPath('code', 'BOOKING_NOT_CANCELLED_FOR_REFUND');

        // Reject requires non-empty reason
        $this->actingAs($adminReject, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/reject', ['reason' => '   '])
            ->assertStatus(422);

        // Valid reject transitions booking -> CANCELLED and payment -> REFUND_PENDING (NOT REFUNDED)
        $this->actingAs($adminReject, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/reject', [
                'reason' => 'Hết tồn kho vé tại thời điểm xác nhận.',
            ])
            ->assertOk()
            ->assertJsonPath('data.payment_review.status', BookingStatus::CANCELLED->value)
            ->assertJsonPath('data.payment_review.payment.status', PaymentStatus::REFUND_PENDING->value)
            ->assertJsonPath('data.payment_review.payment.refund_reason', 'Hết tồn kho vé tại thời điểm xác nhận.')
            ->assertJsonPath('data.payment_review.payment.refund_requested_by.id', $adminReject->id);

        $this->assertSame(PaymentStatus::REFUND_PENDING, $payment->fresh()->status);
        $this->assertNull($payment->fresh()->refunded_at);

        // Still appears in payment-reviews list and filterable by payment_status=REFUND_PENDING
        $this->actingAs($adminRefund, 'sanctum')
            ->getJson('/api/v1/admin/payment-reviews?payment_status=REFUND_PENDING')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.payment_reviews.0.id', $booking->id);

        // Complete manual refund
        $this->actingAs($adminRefund, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/complete-refund', [
                'refund_reference' => 'FT-REFUND-20261218',
                'refund_note' => 'Chuyển khoản hoàn 100% qua Vietcombank.',
            ])
            ->assertOk()
            ->assertJsonPath('data.payment_review.status', BookingStatus::CANCELLED->value)
            ->assertJsonPath('data.payment_review.payment.status', PaymentStatus::REFUNDED->value)
            ->assertJsonPath('data.payment_review.payment.refunded_by.id', $adminRefund->id)
            ->assertJsonPath('data.payment_review.payment.refund_reference', 'FT-REFUND-20261218')
            ->assertJsonPath('data.payment_review.payment.refund_note', 'Chuyển khoản hoàn 100% qua Vietcombank.');

        // Cannot complete refund twice
        $this->actingAs($adminRefund, 'sanctum')
            ->postJson('/api/v1/admin/payment-reviews/'.$booking->id.'/complete-refund')
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_ALREADY_REFUNDED');

        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'actor_id' => $adminReject->id,
            'from_status' => BookingStatus::PAYMENT_REVIEW->value,
            'to_status' => BookingStatus::CANCELLED->value,
            'reason' => 'Hết tồn kho vé tại thời điểm xác nhận.',
        ]);

        $this->assertDatabaseHas('booking_status_histories', [
            'booking_id' => $booking->id,
            'actor_id' => $adminRefund->id,
            'from_status' => BookingStatus::CANCELLED->value,
            'to_status' => BookingStatus::CANCELLED->value,
            'reason' => 'Manual refund completed (Ref: FT-REFUND-20261218).',
        ]);
    }

    public function test_expired_booking_does_not_mark_succeeded_payment_as_failed(): void
    {
        $admin = $this->createUser('admin', 'Expire Check Admin');
        $customer = $this->createUser('user', 'Customer Expire');
        [$event, $ticketType] = $this->createEventWithTicketType($admin, 'Jazz Session', [
            'total_quantity' => 10,
            'reserved_quantity' => 2,
            'sold_quantity' => 0,
        ]);

        $booking = Booking::forceCreate([
            'code' => 'BK-EXP-'.strtoupper(bin2hex(random_bytes(6))),
            'user_id' => $customer->id,
            'event_id' => $event->id,
            'status' => BookingStatus::PENDING_PAYMENT->value,
            'total_amount' => '200000.00',
            'expires_at' => now()->utc()->subMinute(),
        ]);
        BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => 2,
            'unit_price' => '100000.00',
            'subtotal' => '200000.00',
        ]);
        $payment = Payment::forceCreate([
            'booking_id' => $booking->id,
            'transaction_code' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'transfer_content' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'provider' => 'sepay',
            'amount' => '200000.00',
            'status' => PaymentStatus::SUCCEEDED->value,
            'paid_at' => now()->utc()->subMinutes(2),
            'expires_at' => $booking->expires_at,
        ]);

        app(BookingService::class)->expireExpiredBooking($booking->id, now()->utc());

        $this->assertSame(PaymentStatus::SUCCEEDED, $payment->fresh()->status);
    }

    public function test_concurrent_confirmations_issue_tickets_and_increment_sold_once(): void
    {
        DB::commit();
        $this->testTransactionStarted = false;

        $admin = $this->createUser('admin', 'Concurrent Admin');
        $customer = $this->createUser('user', 'Concurrent Customer');
        [$event, $ticketType] = $this->createEventWithTicketType($admin, 'Concurrent Fest', [
            'total_quantity' => 5,
            'reserved_quantity' => 0,
            'sold_quantity' => 1,
        ]);
        [$booking, $payment] = $this->createPaymentReviewFixture($customer, $event, $ticketType, [
            'quantity' => 2,
        ]);

        try {
            $outputs = $this->runConcurrentConfirmWorkers($admin->id, $booking->id);

            $confirmedCount = collect($outputs)->filter(fn (string $out) => trim($out) === 'confirmed')->count();
            $conflictCount = collect($outputs)->filter(fn (string $out) => str_starts_with(trim($out), 'conflict:'))->count();

            $this->assertSame(1, $confirmedCount, 'Outputs: '.implode(' | ', $outputs));
            $this->assertSame(1, $conflictCount, 'Outputs: '.implode(' | ', $outputs));
            $this->assertSame(BookingStatus::CONFIRMED->value, $booking->fresh()->status);
            $this->assertSame(3, $ticketType->fresh()->sold_quantity);
            $this->assertSame(2, Ticket::query()->where('booking_id', $booking->id)->count());
            $this->assertSame(1, $booking->statusHistories()->where('to_status', BookingStatus::CONFIRMED->value)->count());
        } finally {
            $this->deleteFixture($booking->id, $payment->id, $event->id, $customer->id, $admin->id);
        }
    }

    private function runConcurrentConfirmWorkers(int $adminId, int $bookingId): array
    {
        $command = [
            PHP_BINARY,
            base_path('tests/Concurrency/payment_review_confirm_worker.php'),
            (string) $adminId,
            (string) $bookingId,
        ];
        $environment = IsolatedTestDatabase::environmentForWorkers();
        $processes = [];

        for ($worker = 0; $worker < 2; $worker++) {
            $pipes = [];
            $process = proc_open($command, [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes, base_path(), $environment);

            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $outputs = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame(0, $exitCode, $stderr);
            $outputs[] = $stdout;
        }

        return $outputs;
    }

    private function deleteFixture(int $bookingId, int $paymentId, int $eventId, int $customerId, int $adminId): void
    {
        DB::transaction(function () use ($bookingId, $paymentId, $eventId, $customerId, $adminId): void {
            Ticket::query()->where('booking_id', $bookingId)->delete();
            WebhookEvent::query()->where('payment_id', $paymentId)->delete();
            Payment::query()->whereKey($paymentId)->delete();
            DB::table('booking_status_histories')->where('booking_id', $bookingId)->delete();
            DB::table('booking_items')->where('booking_id', $bookingId)->delete();
            Booking::query()->whereKey($bookingId)->delete();
            TicketType::query()->where('event_id', $eventId)->delete();
            Event::query()->whereKey($eventId)->delete();
            User::query()->whereKey($customerId)->delete();
            if ($adminId !== $customerId) {
                User::query()->whereKey($adminId)->delete();
            }
        });
    }

    private function createUser(string $role, string $name = 'Test User', ?string $email = null): User
    {
        return User::forceCreate([
            'name' => $name,
            'email' => $email ?? $role.'-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => $role,
        ]);
    }

    private function createEventWithTicketType(User $admin, string $name, array $ticketTypeOverrides = []): array
    {
        $event = Event::forceCreate([
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)).'-'.$this->runIdentifier.'-'.bin2hex(random_bytes(3)),
            'location' => 'Hà Nội',
            'start_at' => now()->utc()->addDays(5),
            'end_at' => now()->utc()->addDays(6),
            'sale_start_at' => now()->utc()->subDays(2),
            'sale_end_at' => now()->utc()->addDays(4),
            'status' => EventStatus::PUBLISHED->value,
            'created_by' => $admin->id,
        ]);

        $ticketType = TicketType::forceCreate(array_replace([
            'event_id' => $event->id,
            'name' => 'Vé Tiêu Chuẩn',
            'price' => '100000.00',
            'total_quantity' => 10,
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
            'status' => TicketTypeStatus::ACTIVE->value,
        ], $ticketTypeOverrides));

        return [$event, $ticketType];
    }

    private function createPaymentReviewFixture(
        User $customer,
        Event $event,
        TicketType $ticketType,
        array $options = []
    ): array {
        $quantity = (int) ($options['quantity'] ?? 1);
        $unitPrice = (string) $ticketType->price;
        $totalAmount = number_format((float) $unitPrice * $quantity, 2, '.', '');
        $paymentAmount = (string) ($options['payment_amount'] ?? $totalAmount);
        $paidAt = array_key_exists('paid_at', $options) ? $options['paid_at'] : now()->utc()->subMinute();

        $booking = Booking::forceCreate([
            'code' => 'BK-REV-'.strtoupper(bin2hex(random_bytes(6))),
            'user_id' => $customer->id,
            'event_id' => $event->id,
            'status' => BookingStatus::PAYMENT_REVIEW->value,
            'total_amount' => $totalAmount,
            'expires_at' => now()->utc()->subMinutes(10),
        ]);

        BookingItem::forceCreate([
            'booking_id' => $booking->id,
            'ticket_type_id' => $ticketType->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'subtotal' => $totalAmount,
        ]);

        $booking->statusHistories()->forceCreate([
            'from_status' => BookingStatus::EXPIRED->value,
            'to_status' => BookingStatus::PAYMENT_REVIEW->value,
            'reason' => 'Payment received after the booking could be confirmed.',
            'created_at' => $paidAt ?? now()->utc(),
        ]);

        $payment = Payment::forceCreate([
            'booking_id' => $booking->id,
            'transaction_code' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'transfer_content' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'provider' => 'sepay',
            'provider_transaction_id' => 'SP-'.bin2hex(random_bytes(6)),
            'provider_gateway' => 'MBBank',
            'provider_reference_code' => 'FT'.strtoupper(bin2hex(random_bytes(4))),
            'amount' => $paymentAmount,
            'status' => (string) ($options['payment_status'] ?? PaymentStatus::SUCCEEDED->value),
            'paid_at' => $paidAt,
            'expires_at' => $booking->expires_at,
        ]);

        return [$booking, $payment];
    }
}
