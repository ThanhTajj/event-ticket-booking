<?php

use App\Exceptions\CheckInException;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\IsolatedTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
IsolatedTestDatabase::configureLaravel();

$adminId = (int) ($argv[1] ?? 0);
$ticketCode = (string) ($argv[2] ?? '');
$startAt = (int) ($argv[3] ?? 0);

while (($remaining = $startAt - (int) round(microtime(true) * 1000)) > 0) {
    usleep(min($remaining * 1000, 50000));
}

try {
    $checkIn = app(CheckInService::class)->checkIn(
        User::query()->findOrFail($adminId),
        $ticketCode
    );

    echo json_encode([
        'result' => 'success',
        'check_in_id' => $checkIn->id,
        'checked_in_by' => $checkIn->checked_in_by,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
} catch (CheckInException $exception) {
    echo json_encode([
        'result' => 'error',
        'code' => $exception->errorCode,
        'status' => $exception->statusCode,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

exit(0);
