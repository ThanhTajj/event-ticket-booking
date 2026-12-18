<?php

use App\Exceptions\BookingConflictException;
use App\Models\User;
use App\Services\AdminPaymentReviewService;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\IsolatedTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

IsolatedTestDatabase::configureLaravel();

$adminId = (int) ($argv[1] ?? 0);
$bookingId = (string) ($argv[2] ?? '');

if ($adminId <= 0 || $bookingId === '') {
    fwrite(STDERR, "Invalid payment review confirm worker arguments.\n");
    exit(1);
}

$admin = User::query()->find($adminId);
if ($admin === null) {
    fwrite(STDERR, "Admin user not found.\n");
    exit(1);
}

try {
    app(AdminPaymentReviewService::class)->confirm($admin, $bookingId);
    fwrite(STDOUT, "confirmed\n");
} catch (BookingConflictException $exception) {
    fwrite(STDOUT, 'conflict:'.$exception->errorCode."\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
