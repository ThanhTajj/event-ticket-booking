<?php

use App\Exceptions\BookingConflictException;
use App\Services\BookingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
IsolatedTestDatabase::configureLaravel();

if (count($argv) !== 6) {
    fwrite(STDERR, "Invalid expiration worker arguments.\n");
    exit(2);
}

[
    ,
    $workerId,
    $readyFile,
    $startFile,
    $resultFile,
    $bookingId,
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
    $expired = app(BookingService::class)->expireExpiredBooking((int) $bookingId);
    file_put_contents($resultFile, json_encode([
        'worker' => $workerId,
        'pid' => getmypid(),
        'status' => 'success',
        'expired' => $expired,
        'database' => DB::selectOne('SELECT DATABASE() AS database_name')->database_name,
    ], JSON_UNESCAPED_SLASHES));
} catch (Throwable $exception) {
    $expectedConflict = $exception instanceof BookingConflictException;

    file_put_contents($resultFile, json_encode([
        'worker' => $workerId,
        'pid' => getmypid(),
        'status' => $expectedConflict ? 'conflict' : 'error',
        'code' => $expectedConflict ? $exception->errorCode : null,
        'class' => $exception::class,
        'message' => $exception->getMessage(),
        'database' => DB::selectOne('SELECT DATABASE() AS database_name')->database_name,
    ], JSON_UNESCAPED_SLASHES));
    exit($expectedConflict ? 0 : 1);
}
