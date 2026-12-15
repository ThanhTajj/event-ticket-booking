<?php

use App\Exceptions\BookingConflictException;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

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
    $connectionId = DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;

    file_put_contents($resultFile, json_encode([
        'worker' => $workerId,
        'pid' => getmypid(),
        'connection_id' => (int) $connectionId,
        'status' => 'success',
        'result' => $result,
    ], JSON_UNESCAPED_SLASHES));
} catch (Throwable $exception) {
    $code = $exception instanceof BookingConflictException
        ? $exception->errorCode
        : null;

    file_put_contents($resultFile, json_encode([
        'worker' => $workerId,
        'pid' => getmypid(),
        'status' => 'error',
        'code' => $code,
        'class' => $exception::class,
        'message' => $exception->getMessage(),
    ], JSON_UNESCAPED_SLASHES));
}
