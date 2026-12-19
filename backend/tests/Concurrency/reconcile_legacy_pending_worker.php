<?php

use App\Services\BookingService;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\IsolatedTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

IsolatedTestDatabase::configureLaravel();

$paymentId = isset($argv[1]) ? (int) $argv[1] : 0;
$bookingId = isset($argv[2]) ? (int) $argv[2] : 0;

if ($paymentId < 1 || $bookingId < 1) {
    fwrite(STDERR, "Invalid reconcile worker arguments.\n");
    exit(1);
}

try {
    $result = app(BookingService::class)->reconcileLegacyPendingPayment($paymentId, $bookingId);
    fwrite(STDOUT, $result."\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
