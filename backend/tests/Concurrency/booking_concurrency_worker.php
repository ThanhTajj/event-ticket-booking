<?php

use App\Exceptions\BookingConflictException;
use App\Models\BookingStatusHistory;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
IsolatedTestDatabase::configureLaravel();

if (count($argv) !== 10) {
    fwrite(STDERR, "Invalid worker arguments.\n");
    exit(2);
}

[
    ,
    $workerId,
    $readyFile,
    $startFile,
    $resultFile,
    $userId,
    $eventId,
    $ticketTypeId,
    $idempotencyKey,
    $quantity,
] = $argv;

$failureInjection = getenv('BOOKING_CONCURRENCY_FAILURE_INJECTION');
$failureInjectionRequested = $failureInjection === 'booking-status-history';
$failureInjectionActivated = false;

touch($readyFile);

$deadline = microtime(true) + 30;
while (! file_exists($startFile)) {
    if (microtime(true) >= $deadline) {
        file_put_contents($resultFile, json_encode([
            'worker' => $workerId,
            'error' => 'Timed out waiting for the concurrency barrier.',
        ], JSON_UNESCAPED_SLASHES));
        exit(3);
    }

    usleep(10000);
}

try {
    if ($failureInjection !== false && ! $failureInjectionRequested) {
        throw new RuntimeException('Unknown booking concurrency failure injection.');
    }

    if ($failureInjectionRequested) {
        $database = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;
        if (app()->environment('production') || $database !== IsolatedTestDatabase::DATABASE) {
            throw new RuntimeException('Booking concurrency failure injection is only allowed in the isolated test database.');
        }

        BookingStatusHistory::creating(function (BookingStatusHistory $history) use (&$failureInjectionActivated): void {
            if (
                $history->from_status !== null
                || $history->to_status !== 'PENDING_PAYMENT'
                || $history->reason !== 'Booking created.'
                || DB::transactionLevel() < 1
            ) {
                return;
            }

            $failureInjectionActivated = true;

            throw new RuntimeException('Forced booking concurrency test failure');
        });
    }

    $user = User::query()->findOrFail((int) $userId);
    $payload = [
        'event_id' => (int) $eventId,
        'items' => [
            [
                'ticket_type_id' => (int) $ticketTypeId,
                'quantity' => (int) $quantity,
            ],
        ],
    ];

    $result = app(BookingService::class)->create($user, $payload, $idempotencyKey);
    if ($failureInjectionRequested) {
        throw new RuntimeException('Booking concurrency failure injection was not activated at the expected history insert.');
    }

    $connectionId = DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;

    file_put_contents($resultFile, json_encode([
        'worker' => $workerId,
        'pid' => getmypid(),
        'connection_id' => (int) $connectionId,
        'database' => DB::selectOne('SELECT DATABASE() AS database_name')->database_name,
        'status' => 'success',
        'result' => $result,
    ], JSON_UNESCAPED_SLASHES));
} catch (Throwable $exception) {
    $code = $exception instanceof BookingConflictException
        ? $exception->errorCode
        : null;

    $database = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;
    $expectedConflict = $exception instanceof BookingConflictException;

    file_put_contents($resultFile, json_encode([
        'worker' => $workerId,
        'pid' => getmypid(),
        'status' => $expectedConflict ? 'conflict' : 'error',
        'code' => $code,
        'class' => $exception::class,
        'message' => $exception->getMessage(),
        'failure_injection_activated' => $failureInjectionActivated,
        'database' => $database,
    ], JSON_UNESCAPED_SLASHES));
    exit($expectedConflict ? 0 : 1);
}
