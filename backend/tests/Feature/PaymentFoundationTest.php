<?php

namespace Tests\Feature;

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

class PaymentFoundationTest extends TestCase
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
        Config::set('services.sepay', [
            'enabled' => true,
            'bank_code' => 'Vietcombank',
            'gateway' => 'Vietcombank',
            'account_number' => '0000000000',
            'account_name' => 'EVENT TICKET BOOKING',
            'qr_base_url' => 'https://vietqr.app/img',
        ]);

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

    public function test_owner_can_create_payment_and_vietqr_from_backend_amount(): void
    {
        $owner = $this->createUser();
        $booking = $this->createBooking($owner, '250000.00');

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment', [
                'amount' => '1.00',
                'booking_id' => 999999,
            ])
            ->assertUnprocessable();

        $response->assertJsonValidationErrors(['amount', 'booking_id']);

        $response = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertOk()
            ->assertJsonPath('data.payment.provider', 'sepay')
            ->assertJsonPath('data.payment.amount', '250000.00')
            ->assertJsonPath('data.payment.status', PaymentStatus::PENDING->value)
            ->assertJsonPath('data.payment.bank.code', 'Vietcombank')
            ->assertJsonPath('data.payment.bank.account_number', '0000000000');

        $paymentCode = $response->json('data.payment.payment_code');
        $this->assertMatchesRegularExpression('/^ETB[A-F0-9]{32}$/', $paymentCode);
        $this->assertSame($paymentCode, $response->json('data.payment.transfer_content'));

        parse_str((string) parse_url($response->json('data.payment.vietqr_url'), PHP_URL_QUERY), $query);
        $this->assertSame('0000000000', $query['acc']);
        $this->assertSame('Vietcombank', $query['bank']);
        $this->assertSame('250000', $query['amount']);
        $this->assertSame($paymentCode, $query['des']);
        $this->assertSame('compact', $query['template']);

        $this->assertDatabaseHas('payments', [
            'booking_id' => $booking->id,
            'transaction_code' => $paymentCode,
            'transfer_content' => $paymentCode,
            'amount' => '250000.00',
            'status' => PaymentStatus::PENDING->value,
        ]);
    }

    public function test_creating_payment_again_reuses_pending_payment(): void
    {
        $owner = $this->createUser();
        $booking = $this->createBooking($owner);

        $first = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertOk();

        $second = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertOk();

        $this->assertSame(
            $first->json('data.payment.id'),
            $second->json('data.payment.id')
        );
        $this->assertSame(
            1,
            Payment::query()->where('booking_id', $booking->id)->count()
        );
    }

    public function test_owner_and_admin_can_read_payment_but_other_user_cannot(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $admin = $this->createUser('admin');
        $booking = $this->createBooking($owner);

        $paymentId = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertOk()
            ->json('data.payment.id');

        $this->actingAs($other, 'sanctum')
            ->getJson('/api/v1/payments/'.$paymentId)
            ->assertNotFound();

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertNotFound();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertOk()
            ->assertJsonPath('data.payment.id', $paymentId);
    }

    public function test_payment_status_is_read_only_and_returns_latest_payment(): void
    {
        $owner = $this->createUser();
        $booking = $this->createBooking($owner);

        $paymentId = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertOk()
            ->json('data.payment.id');

        $this->actingAs($owner, 'sanctum')
            ->patchJson('/api/v1/payments/'.$paymentId, ['status' => 'SUCCEEDED'])
            ->assertMethodNotAllowed();

        $this->actingAs($owner, 'sanctum')
            ->getJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertOk()
            ->assertJsonPath('data.payment.id', $paymentId)
            ->assertJsonPath('data.payment.status', PaymentStatus::PENDING->value);

        $this->assertDatabaseHas('payments', [
            'id' => $paymentId,
            'status' => PaymentStatus::PENDING->value,
        ]);
    }

    public function test_expired_booking_cannot_create_a_payment(): void
    {
        $owner = $this->createUser();
        $booking = $this->createBooking($owner);
        $booking->expires_at = now()->subSecond();
        $booking->save();

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertStatus(409)
            ->assertJsonPath('code', 'BOOKING_NOT_PAYABLE');

        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
    }

    public function test_fractional_vnd_booking_amount_is_rejected(): void
    {
        $owner = $this->createUser();
        $booking = $this->createBooking($owner, '100.50');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_AMOUNT_NOT_SUPPORTED');
    }

    public function test_disabled_or_incomplete_sepay_configuration_returns_service_unavailable(): void
    {
        $owner = $this->createUser();
        $booking = $this->createBooking($owner);

        Config::set('services.sepay.enabled', false);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'PAYMENT_UNAVAILABLE');

        Config::set('services.sepay.enabled', true);
        Config::set('services.sepay.account_number', '');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'PAYMENT_CONFIGURATION_INVALID');

        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
    }

    public function test_untrusted_qr_base_url_is_rejected(): void
    {
        $owner = $this->createUser();
        $booking = $this->createBooking($owner);

        Config::set('services.sepay.qr_base_url', 'http://vietqr.app/img');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'PAYMENT_CONFIGURATION_INVALID');

        Config::set('services.sepay.qr_base_url', 'https://attacker.example/img');

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/bookings/'.$booking->code.'/payment')
            ->assertServiceUnavailable()
            ->assertJsonPath('code', 'PAYMENT_CONFIGURATION_INVALID');

        $this->assertSame(0, Payment::query()->where('booking_id', $booking->id)->count());
    }

    private function createUser(string $role = 'user'): User
    {
        return User::forceCreate([
            'name' => 'Payment Test User',
            'email' => 'payment-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'test-password',
            'role' => $role,
        ]);
    }

    private function createBooking(User $owner, string $amount = '100000.00'): Booking
    {
        $admin = $this->createUser('admin');
        $event = Event::forceCreate([
            'name' => 'Payment Event',
            'slug' => 'payment-event-'.$this->runIdentifier.'-'.bin2hex(random_bytes(4)),
            'location' => 'Test venue',
            'start_at' => now()->addDays(10),
            'end_at' => now()->addDays(11),
            'sale_start_at' => now()->subHour(),
            'sale_end_at' => now()->addHour(),
            'status' => 'PUBLISHED',
            'created_by' => $admin->id,
        ]);

        return Booking::forceCreate([
            'code' => 'BK-PAY-'.strtoupper(bin2hex(random_bytes(10))),
            'user_id' => $owner->id,
            'event_id' => $event->id,
            'status' => 'PENDING_PAYMENT',
            'total_amount' => $amount,
            'expires_at' => Carbon::now()->utc()->addMinutes(15),
            'confirmed_at' => null,
            'cancelled_at' => null,
        ]);
    }
}
