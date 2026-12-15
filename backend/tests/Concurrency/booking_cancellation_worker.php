<?php

use App\Exceptions\BookingConflictException;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (count($argv) !== 6) {
    fwrite(STDERR, "Invalid worker arguments.\n");
    exit(2);
}

[
    ,
    $workerId,
    $readyFile,
    $startFile,
    $resultFile,
    $bookingIdentifier,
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
    $userId = (int) getenv('CANCELLATION_WORKER_USER_ID');
    $user = User::query()->findOrFail($userId);
    $result = app(BookingService::class)->cancel($user, $bookingIdentifier);

    file_put_contents($resultFile, json_encode([
        'worker' => $workerId,
        'pid' => getmypid(),
        'status' => 'success',
        'cancelled' => $result !== null,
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
