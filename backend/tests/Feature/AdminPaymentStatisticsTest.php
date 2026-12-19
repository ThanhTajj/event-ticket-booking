<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\EventStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\Event;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class AdminPaymentStatisticsTest extends TestCase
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

    public function test_guest_and_non_admin_cannot_access_payment_statistics(): void
    {
        $this->getJson('/api/v1/admin/payment-statistics')->assertUnauthorized();

        $user = $this->createUser('user');
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics')
            ->assertForbidden();
    }

    public function test_empty_dataset_returns_zero_metrics_and_continuous_series(): void
    {
        $admin = $this->createUser('admin');

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-16&to=2026-12-18&period=day&timezone=Asia/Ho_Chi_Minh')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.overview.total_revenue', '0.00')
            ->assertJsonPath('data.overview.successful_payments', 0)
            ->assertJsonPath('data.overview.pending_payments', 0)
            ->assertJsonPath('data.overview.active_pending_payments', 0)
            ->assertJsonPath('data.overview.expired_pending_payments', 0)
            ->assertJsonPath('data.overview.cancelled_pending_payments', 0)
            ->assertJsonPath('data.overview.failed_payments', 0)
            ->assertJsonPath('data.overview.refunded_amount', '0.00')
            ->assertJsonPath('data.overview.average_payment', '0.00')
            ->assertJsonPath('data.by_event', [])
            ->assertJsonPath('data.by_event_pagination.total', 0)
            ->assertJsonPath('data.by_event_pagination.last_page', 1)
            ->assertJsonPath('data.transactions', [])
            ->assertJsonPath('data.transactions_pagination.current_page', 1)
            ->assertJsonPath('data.transactions_pagination.per_page', 15)
            ->assertJsonPath('data.transactions_pagination.total', 0)
            ->assertJsonPath('data.transactions_pagination.last_page', 1);

        $this->assertCount(3, $response->json('data.revenue_series'));
        $this->assertSame(['2026-12-16', '2026-12-17', '2026-12-18'], collect($response->json('data.revenue_series'))->pluck('bucket')->all());
    }

    public function test_statistics_count_only_succeeded_payments_without_double_counting_attempts_or_booking_amounts(): void
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('user');
        $event = $this->createEvent($admin, 'Concert One');

        // Booking 1: total_amount is 999000.00 (different to prove we never sum booking.total_amount),
        // has 2 FAILED attempts and 1 SUCCEEDED payment of 300000.00
        $booking1 = $this->createBooking($customer, $event, BookingStatus::CONFIRMED->value, '999000.00');
        $this->createPayment($booking1, PaymentStatus::FAILED->value, '300000.00', null, '2026-12-18 02:00:00');
        $this->createPayment($booking1, PaymentStatus::FAILED->value, '300000.00', null, '2026-12-18 02:05:00');
        $this->createPayment($booking1, PaymentStatus::SUCCEEDED->value, '300000.00', '2026-12-18 02:10:00', '2026-12-18 02:08:00');

        // Booking 2: PENDING payment (must not enter revenue)
        $booking2 = $this->createBooking($customer, $event, BookingStatus::PENDING_PAYMENT->value, '450000.00');
        $this->createPayment($booking2, PaymentStatus::PENDING->value, '450000.00', null, '2026-12-18 03:00:00');

        // Booking 3: REFUND_PENDING (must not enter revenue)
        $booking3 = $this->createBooking($customer, $event, BookingStatus::CANCELLED->value, '200000.00');
        $this->createPayment($booking3, PaymentStatus::REFUND_PENDING->value, '200000.00', '2026-12-18 04:00:00', '2026-12-18 03:50:00');

        // Booking 4: REFUNDED (must not enter revenue)
        $booking4 = $this->createBooking($customer, $event, BookingStatus::CANCELLED->value, '150000.00');
        $this->createPayment($booking4, PaymentStatus::REFUNDED->value, '150000.00', '2026-12-18 05:00:00', '2026-12-18 04:50:00');

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=UTC')
            ->assertOk()
            ->assertJsonPath('data.overview.total_revenue', '300000.00')
            ->assertJsonPath('data.overview.successful_payments', 1)
            ->assertJsonPath('data.overview.pending_payments', 1)
            ->assertJsonPath('data.overview.active_pending_payments', 1)
            ->assertJsonPath('data.overview.expired_pending_payments', 0)
            ->assertJsonPath('data.overview.cancelled_pending_payments', 0)
            ->assertJsonPath('data.overview.failed_payments', 2)
            ->assertJsonPath('data.overview.refunded_amount', '150000.00')
            ->assertJsonPath('data.overview.average_payment', '300000.00')
            ->assertJsonPath('data.revenue_series.0.total_revenue', '300000.00')
            ->assertJsonPath('data.revenue_series.0.successful_payments', 1)
            ->assertJsonPath('data.by_event.0.event_id', $event->id)
            ->assertJsonPath('data.by_event.0.total_revenue', '300000.00')
            ->assertJsonPath('data.by_event.0.successful_payments', 1);

        $breakdown = collect($response->json('data.status_breakdown'))->keyBy('status');
        $this->assertSame(1, $breakdown[PaymentStatus::SUCCEEDED->value]['count']);
        $this->assertSame(2, $breakdown[PaymentStatus::FAILED->value]['count']);
        $this->assertSame(1, $breakdown[PaymentStatus::PENDING->value]['count']);
        $this->assertSame(1, $breakdown[PaymentStatus::REFUND_PENDING->value]['count']);
        $this->assertSame(1, $breakdown[PaymentStatus::REFUNDED->value]['count']);
    }

    public function test_statistics_classify_pending_payments_by_live_state_without_double_counting_attempts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00:00', 'UTC'));

        try {
            $admin = $this->createUser('admin');
            $customer = $this->createUser('user');
            $event = $this->createEvent($admin, 'Pending Classification Event');

            $activeBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PENDING_PAYMENT->value,
                '100000.00',
                '2026-12-18 13:00:00'
            );
            $this->createPayment(
                $activeBooking,
                PaymentStatus::PENDING->value,
                '100000.00',
                null,
                '2026-12-18 09:00:00',
                '2026-12-18 13:00:00'
            );

            $expiredBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::EXPIRED->value,
                '110000.00',
                '2026-12-18 11:00:00'
            );
            $this->createPayment(
                $expiredBooking,
                PaymentStatus::PENDING->value,
                '110000.00',
                null,
                '2026-12-18 09:10:00',
                '2026-12-18 13:00:00'
            );

            $cancelledBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::CANCELLED->value,
                '120000.00',
                '2026-12-18 13:00:00'
            );
            $this->createPayment(
                $cancelledBooking,
                PaymentStatus::PENDING->value,
                '120000.00',
                null,
                '2026-12-18 09:20:00',
                '2026-12-18 13:00:00'
            );

            $paymentExpiredBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PENDING_PAYMENT->value,
                '130000.00',
                '2026-12-18 13:00:00'
            );
            $this->createPayment(
                $paymentExpiredBooking,
                PaymentStatus::PENDING->value,
                '130000.00',
                null,
                '2026-12-18 09:30:00',
                '2026-12-18 11:00:00'
            );

            $paymentReviewBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PAYMENT_REVIEW->value,
                '140000.00'
            );
            $this->createPayment(
                $paymentReviewBooking,
                PaymentStatus::SUCCEEDED->value,
                '140000.00',
                '2026-12-18 10:00:00',
                '2026-12-18 09:40:00'
            );

            $multipleAttemptsBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PENDING_PAYMENT->value,
                '150000.00',
                '2026-12-18 13:00:00'
            );
            $this->createPayment(
                $multipleAttemptsBooking,
                PaymentStatus::FAILED->value,
                '150000.00',
                null,
                '2026-12-18 09:50:00'
            );
            $this->createPayment(
                $multipleAttemptsBooking,
                PaymentStatus::FAILED->value,
                '150000.00',
                null,
                '2026-12-18 09:55:00'
            );
            $this->createPayment(
                $multipleAttemptsBooking,
                PaymentStatus::PENDING->value,
                '150000.00',
                null,
                '2026-12-18 10:00:00',
                '2026-12-18 13:00:00'
            );

            $response = $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=UTC')
                ->assertOk()
                ->assertJsonPath('data.overview.pending_payments', 5)
                ->assertJsonPath('data.overview.active_pending_payments', 2)
                ->assertJsonPath('data.overview.expired_pending_payments', 2)
                ->assertJsonPath('data.overview.cancelled_pending_payments', 1)
                ->assertJsonPath('data.overview.successful_payments', 1)
                ->assertJsonPath('data.overview.failed_payments', 2);

            $breakdown = collect($response->json('data.status_breakdown'))->keyBy('status');
            $this->assertSame(5, $breakdown[PaymentStatus::PENDING->value]['count']);
            $this->assertSame(2, $breakdown[PaymentStatus::FAILED->value]['count']);
            $this->assertSame(1, $breakdown[PaymentStatus::SUCCEEDED->value]['count']);
            $this->assertSame(
                1,
                $multipleAttemptsBooking->payments()
                    ->where('status', PaymentStatus::PENDING->value)
                    ->count()
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_statistics_and_transactions_reflect_failed_payments_after_expire_and_cancel(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00:00', 'UTC'));

        try {
            $admin = $this->createUser('admin');
            $customer = $this->createUser('user');
            $event = $this->createEvent($admin, 'Transition Stats Event');

            $expiredBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PENDING_PAYMENT->value,
                '100000.00',
                '2026-12-18 11:00:00'
            );
            $expiredPayment = $this->createPayment(
                $expiredBooking,
                PaymentStatus::PENDING->value,
                '100000.00',
                null,
                '2026-12-18 10:00:00',
                '2026-12-18 11:00:00'
            );

            $cancelledBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PENDING_PAYMENT->value,
                '120000.00',
                '2026-12-18 13:00:00'
            );
            $cancelledPayment = $this->createPayment(
                $cancelledBooking,
                PaymentStatus::PENDING->value,
                '120000.00',
                null,
                '2026-12-18 10:30:00',
                '2026-12-18 13:00:00'
            );

            $this->artisan('bookings:expire')->assertSuccessful();
            $this->actingAs($customer, 'sanctum')
                ->postJson('/api/v1/bookings/'.$cancelledBooking->id.'/cancel')
                ->assertOk();

            $response = $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=UTC')
                ->assertOk()
                ->assertJsonPath('data.overview.pending_payments', 0)
                ->assertJsonPath('data.overview.active_pending_payments', 0)
                ->assertJsonPath('data.overview.expired_pending_payments', 0)
                ->assertJsonPath('data.overview.cancelled_pending_payments', 0)
                ->assertJsonPath('data.overview.failed_payments', 2);

            $transactions = collect($response->json('data.transactions'))->keyBy('id');
            $this->assertSame(PaymentStatus::FAILED->value, $transactions[$expiredPayment->id]['status']);
            $this->assertSame(BookingStatus::EXPIRED->value, $transactions[$expiredPayment->id]['booking']['status']);
            $this->assertSame(PaymentStatus::FAILED->value, $transactions[$cancelledPayment->id]['status']);
            $this->assertSame(BookingStatus::CANCELLED->value, $transactions[$cancelledPayment->id]['booking']['status']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_statistics_respect_paid_at_day_boundaries_and_timezone(): void
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('user');
        $event = $this->createEvent($admin, 'Timezone Festival');

        // 2026-12-17 16:59:59 UTC = 2026-12-17 23:59:59 Asia/Ho_Chi_Minh
        $bookingDec17 = $this->createBooking($customer, $event, BookingStatus::CONFIRMED->value, '100000.00');
        $this->createPayment(
            $bookingDec17,
            PaymentStatus::SUCCEEDED->value,
            '100000.00',
            '2026-12-17 16:59:59',
            '2026-12-17 16:50:00'
        );

        // Created on Dec 16 UTC, but paid_at = 2026-12-17 17:00:00 UTC = 2026-12-18 00:00:00 Asia/Ho_Chi_Minh
        $bookingDec18 = $this->createBooking($customer, $event, BookingStatus::CONFIRMED->value, '250000.00');
        $this->createPayment(
            $bookingDec18,
            PaymentStatus::SUCCEEDED->value,
            '250000.00',
            '2026-12-17 17:00:00',
            '2026-12-16 10:00:00'
        );

        // Querying 2026-12-18 in Asia/Ho_Chi_Minh must include ONLY bookingDec18
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=Asia/Ho_Chi_Minh')
            ->assertOk()
            ->assertJsonPath('data.overview.total_revenue', '250000.00')
            ->assertJsonPath('data.overview.successful_payments', 1)
            ->assertJsonPath('data.revenue_series.0.bucket', '2026-12-18')
            ->assertJsonPath('data.revenue_series.0.total_revenue', '250000.00');

        // Querying 2026-12-17..2026-12-18 in Asia/Ho_Chi_Minh splits buckets accurately
        $rangeResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-17&to=2026-12-18&period=day&timezone=Asia/Ho_Chi_Minh')
            ->assertOk()
            ->assertJsonPath('data.overview.total_revenue', '350000.00')
            ->assertJsonPath('data.overview.successful_payments', 2);

        $series = collect($rangeResponse->json('data.revenue_series'))->keyBy('bucket');
        $this->assertSame('100000.00', $series['2026-12-17']['total_revenue']);
        $this->assertSame('250000.00', $series['2026-12-18']['total_revenue']);
    }

    public function test_pending_classification_respects_local_day_boundaries(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00:00', 'UTC'));

        try {
            $admin = $this->createUser('admin');
            $customer = $this->createUser('user');
            $event = $this->createEvent($admin, 'Pending Timezone Event');

            $outsideBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PENDING_PAYMENT->value,
                '100000.00'
            );
            $this->createPayment(
                $outsideBooking,
                PaymentStatus::PENDING->value,
                '100000.00',
                null,
                '2026-12-17 16:59:59'
            );

            $insideBooking = $this->createBooking(
                $customer,
                $event,
                BookingStatus::PENDING_PAYMENT->value,
                '200000.00'
            );
            $this->createPayment(
                $insideBooking,
                PaymentStatus::PENDING->value,
                '200000.00',
                null,
                '2026-12-17 17:00:00'
            );

            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=Asia/Ho_Chi_Minh')
                ->assertOk()
                ->assertJsonPath('data.overview.pending_payments', 1)
                ->assertJsonPath('data.overview.active_pending_payments', 1)
                ->assertJsonPath('data.overview.expired_pending_payments', 0)
                ->assertJsonPath('data.overview.cancelled_pending_payments', 0);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_statistics_supports_monthly_grouping_event_filter_and_event_pagination(): void
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('user');
        $event1 = $this->createEvent($admin, 'Event Alpha');
        $event2 = $this->createEvent($admin, 'Event Beta');
        $event3 = $this->createEvent($admin, 'Event Gamma');

        $b1 = $this->createBooking($customer, $event1, BookingStatus::CONFIRMED->value, '500000.00');
        $this->createPayment($b1, PaymentStatus::SUCCEEDED->value, '500000.00', '2026-11-10 10:00:00');

        $b2 = $this->createBooking($customer, $event2, BookingStatus::CONFIRMED->value, '300000.00');
        $this->createPayment($b2, PaymentStatus::SUCCEEDED->value, '300000.00', '2026-12-05 10:00:00');

        $b3 = $this->createBooking($customer, $event3, BookingStatus::CONFIRMED->value, '100000.00');
        $this->createPayment($b3, PaymentStatus::SUCCEEDED->value, '100000.00', '2026-12-20 10:00:00');

        // Monthly series + paginated by_event (per_page=2, page=2)
        $page2 = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-11-01&to=2026-12-31&period=month&timezone=UTC&per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('data.overview.total_revenue', '900000.00')
            ->assertJsonPath('data.overview.successful_payments', 3)
            ->assertJsonPath('data.by_event_pagination.current_page', 2)
            ->assertJsonPath('data.by_event_pagination.last_page', 2)
            ->assertJsonPath('data.by_event_pagination.total', 3)
            ->assertJsonPath('data.by_event.0.event_id', $event3->id);

        $months = collect($page2->json('data.revenue_series'))->keyBy('bucket');
        $this->assertSame('500000.00', $months['2026-11']['total_revenue']);
        $this->assertSame('400000.00', $months['2026-12']['total_revenue']);

        // Event filter
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-11-01&to=2026-12-31&period=month&event_id='.$event2->id)
            ->assertOk()
            ->assertJsonPath('data.overview.total_revenue', '300000.00')
            ->assertJsonPath('data.overview.successful_payments', 1)
            ->assertJsonPath('data.by_event_pagination.total', 1);

        // Validation checks
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-20&to=2026-12-10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?user_id=1')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['user_id']);
    }

    public function test_statistics_timezone_validation_and_fallback_behavior(): void
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('user');
        $event = $this->createEvent($admin, 'Timezone Validation Event');

        // 2026-12-17 17:00:00 UTC = 2026-12-18 00:00:00 Asia/Ho_Chi_Minh
        $booking = $this->createBooking($customer, $event, BookingStatus::CONFIRMED->value, '120000.00');
        $this->createPayment($booking, PaymentStatus::SUCCEEDED->value, '120000.00', '2026-12-17 17:00:00');

        // Legacy IANA alias Asia/Saigon (commonly returned by browser Intl API) must be accepted
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=Asia/Saigon')
            ->assertOk()
            ->assertJsonPath('data.filters.timezone', 'Asia/Saigon')
            ->assertJsonPath('data.overview.total_revenue', '120000.00')
            ->assertJsonPath('data.overview.successful_payments', 1);

        // Invalid timezone and numeric offset must be rejected in Vietnamese (never silently treated as UTC)
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=Invalid/Timezone')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['timezone'])
            ->assertJsonPath('errors.timezone.0', 'Múi giờ không hợp lệ.');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=%2B07%3A00')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['timezone'])
            ->assertJsonPath('errors.timezone.0', 'Múi giờ không hợp lệ.');

        // Empty or omitted timezone uses system configured app.timezone
        $previousAppTimezone = config('app.timezone');
        Config::set('app.timezone', 'Asia/Ho_Chi_Minh');
        try {
            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=')
                ->assertOk()
                ->assertJsonPath('data.filters.timezone', 'Asia/Ho_Chi_Minh')
                ->assertJsonPath('data.overview.total_revenue', '120000.00');
        } finally {
            Config::set('app.timezone', $previousAppTimezone);
        }
    }

    public function test_transactions_list_includes_all_statuses_including_payment_review_and_supports_search_and_status_filter(): void
    {
        $admin = $this->createUser('admin');
        $customerAlice = User::forceCreate([
            'name' => 'Nguyễn Lan Anh',
            'email' => 'lananh-'.$this->runIdentifier.'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ]);
        $customerBob = User::forceCreate([
            'name' => 'Trần Minh Khôi',
            'email' => 'minhkhoi-'.$this->runIdentifier.'@example.test',
            'password' => 'test-password',
            'role' => 'user',
        ]);
        $eventMusic = $this->createEvent($admin, 'Đêm Nhạc Mùa Thu');
        $eventTech = $this->createEvent($admin, 'Hội Thảo Công Nghệ');

        $confirmedBooking = $this->createBooking($customerAlice, $eventMusic, BookingStatus::CONFIRMED->value, '300000.00');
        $succeededPayment = $this->createPayment(
            $confirmedBooking,
            PaymentStatus::SUCCEEDED->value,
            '300000.00',
            '2026-12-18 09:00:00',
            '2026-12-18 08:55:00',
            null,
            'SEPAY-TX-1001'
        );

        $reviewBooking = $this->createBooking($customerBob, $eventTech, BookingStatus::PAYMENT_REVIEW->value, '450000.00');
        $reviewPayment = $this->createPayment(
            $reviewBooking,
            PaymentStatus::SUCCEEDED->value,
            '450000.00',
            '2026-12-18 10:00:00',
            '2026-12-18 09:50:00',
            null,
            'SEPAY-REVIEW-2002'
        );

        $pendingBooking = $this->createBooking($customerAlice, $eventMusic, BookingStatus::PENDING_PAYMENT->value, '150000.00');
        $pendingPayment = $this->createPayment(
            $pendingBooking,
            PaymentStatus::PENDING->value,
            '150000.00',
            null,
            '2026-12-18 11:00:00'
        );

        $failedBooking = $this->createBooking($customerBob, $eventMusic, BookingStatus::PENDING_PAYMENT->value, '150000.00');
        $this->createPayment(
            $failedBooking,
            PaymentStatus::FAILED->value,
            '150000.00',
            null,
            '2026-12-18 07:00:00'
        );

        $refundPendingBooking = $this->createBooking($customerAlice, $eventTech, BookingStatus::CANCELLED->value, '200000.00');
        $this->createPayment(
            $refundPendingBooking,
            PaymentStatus::REFUND_PENDING->value,
            '200000.00',
            '2026-12-18 06:00:00',
            '2026-12-18 05:55:00',
            null,
            'SEPAY-REF-3003'
        );

        $refundedBooking = $this->createBooking($customerBob, $eventTech, BookingStatus::CANCELLED->value, '100000.00');
        $this->createPayment(
            $refundedBooking,
            PaymentStatus::REFUNDED->value,
            '100000.00',
            '2026-12-18 05:00:00',
            '2026-12-18 04:55:00',
            null,
            'SEPAY-REF-4004'
        );

        $allResponse = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&period=day&timezone=UTC')
            ->assertOk()
            ->assertJsonPath('data.transactions_pagination.total', 6)
            ->assertJsonPath('data.overview.total_revenue', '750000.00')
            ->assertJsonPath('data.overview.successful_payments', 2);

        $transactions = collect($allResponse->json('data.transactions'))->keyBy('id');
        $this->assertCount(6, $transactions);

        // Verify SUCCEEDED transaction whose booking is PAYMENT_REVIEW is included with full fields
        $reviewTx = $transactions->get($reviewPayment->id);
        $this->assertNotNull($reviewTx);
        $this->assertSame($reviewPayment->transaction_code, $reviewTx['transaction_code']);
        $this->assertSame('SEPAY-REVIEW-2002', $reviewTx['provider_transaction_id']);
        $this->assertSame($reviewBooking->code, $reviewTx['booking']['code']);
        $this->assertSame(BookingStatus::PAYMENT_REVIEW->value, $reviewTx['booking']['status']);
        $this->assertSame('Trần Minh Khôi', $reviewTx['customer']['name']);
        $this->assertSame($customerBob->email, $reviewTx['customer']['email']);
        $this->assertSame('Hội Thảo Công Nghệ', $reviewTx['event']['name']);
        $this->assertSame('450000.00', $reviewTx['amount']);
        $this->assertSame('sepay', $reviewTx['provider']);
        $this->assertSame(PaymentStatus::SUCCEEDED->value, $reviewTx['status']);
        $this->assertNotNull($reviewTx['created_at']);
        $this->assertNotNull($reviewTx['paid_at']);

        // Pending transaction has null paid_at and null provider_transaction_id
        $pendingTx = $transactions->get($pendingPayment->id);
        $this->assertNull($pendingTx['provider_transaction_id']);
        $this->assertNull($pendingTx['paid_at']);

        // Search by provider_transaction_id, transaction_code, booking code, customer, event
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&transaction_keyword=SEPAY-REVIEW-2002')
            ->assertOk()
            ->assertJsonPath('data.transactions_pagination.total', 1)
            ->assertJsonPath('data.transactions.0.id', $reviewPayment->id)
            // Overview and status breakdown remain untouched by transaction search
            ->assertJsonPath('data.overview.total_revenue', '750000.00')
            ->assertJsonPath('data.overview.successful_payments', 2);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&transaction_keyword='.urlencode($succeededPayment->transaction_code))
            ->assertOk()
            ->assertJsonPath('data.transactions_pagination.total', 1)
            ->assertJsonPath('data.transactions.0.id', $succeededPayment->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&transaction_keyword='.urlencode($pendingBooking->code))
            ->assertOk()
            ->assertJsonPath('data.transactions_pagination.total', 1)
            ->assertJsonPath('data.transactions.0.id', $pendingPayment->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&transaction_keyword='.urlencode('Nguyễn Lan Anh'))
            ->assertOk()
            ->assertJsonPath('data.transactions_pagination.total', 3);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&transaction_keyword='.urlencode('Hội Thảo Công Nghệ'))
            ->assertOk()
            ->assertJsonPath('data.transactions_pagination.total', 3);

        // Status filter
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&transaction_status=SUCCEEDED')
            ->assertOk()
            ->assertJsonPath('data.transactions_pagination.total', 2)
            ->assertJsonPath('data.overview.failed_payments', 1);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&transaction_status=INVALID_STATUS')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['transaction_status']);
    }

    public function test_transactions_pagination_defaults_to_15_and_is_independent_from_by_event_pagination(): void
    {
        $admin = $this->createUser('admin');
        $customer = $this->createUser('user');
        $eventOne = $this->createEvent($admin, 'Event Pagination One');
        $eventTwo = $this->createEvent($admin, 'Event Pagination Two');

        // 15 payments for eventOne, 1 payment for eventTwo => 16 transactions total, 2 events total
        for ($i = 1; $i <= 15; $i++) {
            $booking = $this->createBooking($customer, $eventOne, BookingStatus::CONFIRMED->value, '100000.00');
            $this->createPayment(
                $booking,
                PaymentStatus::SUCCEEDED->value,
                '100000.00',
                sprintf('2026-12-18 10:%02d:00', $i),
                sprintf('2026-12-18 10:%02d:00', $i),
                null,
                sprintf('TX-EV1-%02d', $i)
            );
        }

        $bookingTwo = $this->createBooking($customer, $eventTwo, BookingStatus::CONFIRMED->value, '200000.00');
        $oldestPayment = $this->createPayment(
            $bookingTwo,
            PaymentStatus::SUCCEEDED->value,
            '200000.00',
            '2026-12-18 09:00:00',
            '2026-12-18 09:00:00',
            null,
            'TX-EV2-OLDEST'
        );

        // Default transactions_per_page=15, page=2 for by_event (per_page=1) while transactions_page=1
        $res1 = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data.by_event_pagination.current_page', 2)
            ->assertJsonPath('data.by_event_pagination.last_page', 2)
            ->assertJsonPath('data.by_event_pagination.total', 2)
            ->assertJsonPath('data.by_event.0.event_id', $eventTwo->id)
            ->assertJsonPath('data.transactions_pagination.current_page', 1)
            ->assertJsonPath('data.transactions_pagination.per_page', 15)
            ->assertJsonPath('data.transactions_pagination.total', 16)
            ->assertJsonPath('data.transactions_pagination.last_page', 2);

        $this->assertCount(15, $res1->json('data.transactions'));

        // transactions_page=2 while by_event stays on page=1
        $res2 = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment-statistics?from=2026-12-18&to=2026-12-18&timezone=UTC&per_page=1&page=1&transactions_page=2')
            ->assertOk()
            ->assertJsonPath('data.by_event_pagination.current_page', 1)
            ->assertJsonPath('data.by_event.0.event_id', $eventOne->id)
            ->assertJsonPath('data.transactions_pagination.current_page', 2)
            ->assertJsonPath('data.transactions_pagination.last_page', 2)
            ->assertJsonPath('data.transactions.0.id', $oldestPayment->id);

        $this->assertCount(1, $res2->json('data.transactions'));
    }

    private function createUser(string $role): User
    {
        return User::forceCreate([
            'name' => ucfirst($role).' Stats',
            'email' => $role.'-stats-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => $role,
        ]);
    }

    private function createEvent(User $admin, string $name): Event
    {
        return Event::forceCreate([
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)).'-'.$this->runIdentifier.'-'.bin2hex(random_bytes(3)),
            'location' => 'TP.HCM',
            'start_at' => now()->utc()->addDays(5),
            'end_at' => now()->utc()->addDays(6),
            'sale_start_at' => now()->utc()->subDays(2),
            'sale_end_at' => now()->utc()->addDays(4),
            'status' => EventStatus::PUBLISHED->value,
            'created_by' => $admin->id,
        ]);
    }

    private function createBooking(
        User $user,
        Event $event,
        string $status,
        string $totalAmount,
        ?string $expiresAtUtc = null
    ): Booking {
        return Booking::forceCreate([
            'code' => 'BK-STAT-'.strtoupper(bin2hex(random_bytes(6))),
            'user_id' => $user->id,
            'event_id' => $event->id,
            'status' => $status,
            'total_amount' => $totalAmount,
            'expires_at' => $expiresAtUtc !== null
                ? Carbon::parse($expiresAtUtc, 'UTC')
                : now()->utc()->addMinutes(15),
        ]);
    }

    private function createPayment(
        Booking $booking,
        string $status,
        string $amount,
        ?string $paidAtUtc = null,
        ?string $createdAtUtc = null,
        ?string $expiresAtUtc = null,
        ?string $providerTransactionId = null
    ): Payment {
        $payment = Payment::forceCreate([
            'booking_id' => $booking->id,
            'transaction_code' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'transfer_content' => 'ETB'.strtoupper(bin2hex(random_bytes(16))),
            'provider' => 'sepay',
            'provider_transaction_id' => $providerTransactionId,
            'amount' => $amount,
            'status' => $status,
            'paid_at' => $paidAtUtc ? Carbon::parse($paidAtUtc, 'UTC') : null,
            'expires_at' => $expiresAtUtc !== null
                ? Carbon::parse($expiresAtUtc, 'UTC')
                : $booking->expires_at,
        ]);

        if ($createdAtUtc !== null) {
            DB::table('payments')
                ->where('id', $payment->id)
                ->update(['created_at' => Carbon::parse($createdAtUtc, 'UTC')->format('Y-m-d H:i:s')]);
            $payment->refresh();
        }

        return $payment;
    }
}
