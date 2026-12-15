<?php

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Event;
use App\Models\IdempotencyKey;
use App\Models\TicketType;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
IsolatedTestDatabase::configureLaravel();
$testEnvironment = IsolatedTestDatabase::requiredEnvironment();
$workerEnvironment = IsolatedTestDatabase::environmentForWorkers($testEnvironment);

$worker = dirname(__DIR__).'/Concurrency/booking_concurrency_worker.php';
$tempRoot = sys_get_temp_dir().'/event-ticket-booking-concurrency-'.bin2hex(random_bytes(8));
mkdir($tempRoot, 0777, true);
register_shutdown_function(function () use ($tempRoot): void {
    if (! is_dir($tempRoot)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir()) {
            @rmdir($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($tempRoot);
});

$failures = [];
$passes = [];
$runId = bin2hex(random_bytes(6));

$waitForFiles = function (array $files, int $timeoutSeconds = 30): bool {
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        $ready = true;
        foreach ($files as $file) {
            if (! file_exists($file)) {
                $ready = false;
                break;
            }
        }
        if ($ready) {
            return true;
        }
        usleep(10000);
    } while (microtime(true) < $deadline);

    return false;
};

$closeProcess = function (array $pipes, $process): int {
    foreach ([1, 2] as $descriptor) {
        if (isset($pipes[$descriptor]) && is_resource($pipes[$descriptor])) {
            fclose($pipes[$descriptor]);
        }
    }

    return proc_close($process);
};

$createUser = function (string $label) use ($runId): User {
    return User::forceCreate([
        'name' => $label,
        'email' => strtolower(str_replace(' ', '-', $label)).'-'.$runId.'-'.bin2hex(random_bytes(4)).'@example.test',
        'password' => 'test-password',
        'role' => 'user',
    ]);
};

$createEvent = function () use ($runId): Event {
    $admin = User::forceCreate([
        'name' => 'Concurrency Admin',
        'email' => 'concurrency-admin-'.$runId.'-'.bin2hex(random_bytes(4).'@example.test'),
        'password' => 'test-password',
        'role' => 'admin',
    ]);

    return Event::forceCreate([
        'name' => 'Concurrency Event',
        'slug' => 'concurrency-'.$runId.'-'.bin2hex(random_bytes(4)),
        'location' => 'Test venue',
        'start_at' => now()->addDays(10),
        'end_at' => now()->addDays(11),
        'sale_start_at' => now()->subHour(),
        'sale_end_at' => now()->addHour(),
        'status' => 'PUBLISHED',
        'created_by' => $admin->id,
    ]);
};

$createTicketType = function (Event $event, array $overrides = []) use ($runId): TicketType {
    return TicketType::forceCreate(array_merge([
        'event_id' => $event->id,
        'name' => 'Concurrent Ticket '.$runId,
        'price' => 10,
        'total_quantity' => 10,
        'reserved_quantity' => 0,
        'sold_quantity' => 0,
        'sale_start_at' => null,
        'sale_end_at' => null,
        'status' => 'ACTIVE',
    ], $overrides));
};

$runPair = function (
    string $name,
    string $mode,
    User $userA,
    ?User $userB,
    Event $event,
    TicketType $ticketType,
    string $key,
    int $quantityA,
    int $quantityB,
    array $allowedStatuses = ['success', 'conflict'],
    array $allowedExitCodes = [0]
) use (
    $tempRoot,
    $worker,
    $workerEnvironment,
    $testEnvironment,
    $waitForFiles,
    $closeProcess,
    &$passes,
    &$failures
): array {
    $scenarioRoot = $tempRoot.'/'.$name;
    mkdir($scenarioRoot, 0777, true);
    $startFile = $scenarioRoot.'/start';
    $readyA = $scenarioRoot.'/ready-a';
    $readyB = $scenarioRoot.'/ready-b';
    $resultA = $scenarioRoot.'/result-a.json';
    $resultB = $scenarioRoot.'/result-b.json';

    $launch = function (
        string $workerId,
        User $user,
        int $quantity,
        string $readyFile,
        string $resultFile
    ) use ($worker, $workerEnvironment, $startFile, $event, $ticketType, $key, $mode): array {
        $command = [
            PHP_BINARY,
            $worker,
            $workerId,
            $readyFile,
            $startFile,
            $resultFile,
            (string) $user->id,
            (string) $event->id,
            (string) $ticketType->id,
            $key,
            (string) $quantity,
        ];

        $pipes = [];
        $environment = $workerEnvironment;
        unset($environment['BOOKING_CONCURRENCY_FAILURE_INJECTION']);
        if ($mode === 'forced-failure') {
            $environment['BOOKING_CONCURRENCY_FAILURE_INJECTION'] = 'booking-status-history';
        }

        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            dirname(__DIR__, 2),
            $environment
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start concurrency worker.');
        }

        return [$process, $pipes];
    };

    [$processA, $pipesA] = $launch('a', $userA, $quantityA, $readyA, $resultA);
    [$processB, $pipesB] = $launch('b', $userB ?? $userA, $quantityB, $readyB, $resultB);

    if (! $waitForFiles([$readyA, $readyB])) {
        proc_terminate($processA);
        proc_terminate($processB);
        $closeProcess($pipesA, $processA);
        $closeProcess($pipesB, $processB);
        throw new RuntimeException("Workers did not reach barrier for {$name}.");
    }

    touch($startFile);

    if (! $waitForFiles([$resultA, $resultB])) {
        proc_terminate($processA);
        proc_terminate($processB);
        $closeProcess($pipesA, $processA);
        $closeProcess($pipesB, $processB);
        throw new RuntimeException("Workers did not return results for {$name}.");
    }

    $exitA = $closeProcess($pipesA, $processA);
    $exitB = $closeProcess($pipesB, $processB);
    if (! in_array($exitA, $allowedExitCodes, true) || ! in_array($exitB, $allowedExitCodes, true)) {
        throw new RuntimeException("Concurrency worker exited unexpectedly for {$name}: exit={$exitA}/{$exitB}.");
    }

    $results = [
        json_decode((string) file_get_contents($resultA), true),
        json_decode((string) file_get_contents($resultB), true),
    ];

    foreach ($results as $result) {
        if (($result['database'] ?? null) !== $testEnvironment['RELATIONSHIP_TEST_DB_DATABASE']) {
            throw new RuntimeException("Concurrency worker connected to an unexpected database: {$name}.");
        }
        if (! in_array($result['status'] ?? null, $allowedStatuses, true)) {
            throw new RuntimeException("Concurrency worker reported an unexpected failure: {$name}.");
        }
    }

    return $results;
};

// 1. Two users race for the final ticket.
$lastTicketUserA = $createUser('Last Ticket A');
$lastTicketUserB = $createUser('Last Ticket B');
$lastTicketEvent = $createEvent();
$lastTicket = $createTicketType($lastTicketEvent, ['total_quantity' => 1]);
$lastTicketKeyA = 'last-'.$runId.'-a';
$lastTicketKeyB = 'last-'.$runId.'-b';

$lastTicketResults = $runPair(
    'last-ticket',
    'last-ticket',
    $lastTicketUserA,
    $lastTicketUserB,
    $lastTicketEvent,
    $lastTicket,
    $lastTicketKeyA,
    1,
    1
);

$lastTicketSuccesses = count(array_filter(
    $lastTicketResults,
    fn (array $result): bool => ($result['status'] ?? null) === 'success'
));
$lastTicketConflicts = array_filter(
    $lastTicketResults,
    fn (array $result): bool => ($result['code'] ?? null) === 'INSUFFICIENT_TICKETS'
);
$lastTicketInventory = TicketType::query()->findOrFail($lastTicket->id);

if ($lastTicketSuccesses === 1 && count($lastTicketConflicts) === 1 && $lastTicketInventory->reserved_quantity === 1) {
    $passes[] = 'last-ticket race: 1 success, 1 insufficient, reserved_quantity=1';
} else {
    $failures[] = 'last-ticket race failed: '.json_encode($lastTicketResults);
}

// 2. One user races twice with the same key and payload.
$sameKeyUser = $createUser('Same Key');
$sameKeyEvent = $createEvent();
$sameKeyTicket = $createTicketType($sameKeyEvent, ['total_quantity' => 5]);
$sameKey = 'same-'.$runId;
$sameKeyResults = $runPair(
    'same-key',
    'same-key',
    $sameKeyUser,
    null,
    $sameKeyEvent,
    $sameKeyTicket,
    $sameKey,
    2,
    2
);

$sameKeySuccesses = array_values(array_filter(
    $sameKeyResults,
    fn (array $result): bool => ($result['status'] ?? null) === 'success'
));
$sameKeyBookings = Booking::query()
    ->where('user_id', $sameKeyUser->id)
    ->where('event_id', $sameKeyEvent->id)
    ->count();
$sameKeyInventory = TicketType::query()->findOrFail($sameKeyTicket->id);

if (
    count($sameKeySuccesses) === 2
    && count(array_filter($sameKeySuccesses, fn (array $result): bool => ! (($result['result']['reused'] ?? false)))) === 1
    && $sameKeyBookings === 1
    && $sameKeyInventory->reserved_quantity === 2
) {
    $passes[] = 'same-key same-payload race: 1 create, 1 reuse, reserved_quantity=2';
} else {
    $failures[] = 'same-key same-payload race failed: '.json_encode($sameKeyResults);
}

// 3. One key is reused concurrently with different payloads.
$differentKeyUser = $createUser('Different Payload');
$differentKeyEvent = $createEvent();
$differentKeyTicket = $createTicketType($differentKeyEvent, ['total_quantity' => 5]);
$differentKey = 'different-'.$runId;
$differentKeyResults = $runPair(
    'different-payload',
    'different-payload',
    $differentKeyUser,
    null,
    $differentKeyEvent,
    $differentKeyTicket,
    $differentKey,
    1,
    2
);

$differentKeyConflicts = array_filter(
    $differentKeyResults,
    fn (array $result): bool => ($result['code'] ?? null) === 'IDEMPOTENCY_KEY_REUSED'
);
$differentKeyBookings = Booking::query()
    ->where('user_id', $differentKeyUser->id)
    ->where('event_id', $differentKeyEvent->id)
    ->count();
$differentKeyInventory = TicketType::query()->findOrFail($differentKeyTicket->id);

if (
    count($differentKeyConflicts) === 1
    && count(array_filter(
        $differentKeyResults,
        fn (array $result): bool => ($result['status'] ?? null) === 'success'
    )) === 1
    && $differentKeyBookings <= 1
    && $differentKeyInventory->reserved_quantity <= 2
    && $differentKeyInventory->reserved_quantity >= 0
) {
    $passes[] = 'same-key different-payload race: no duplicate Booking or inventory';
} else {
    $failures[] = 'same-key different-payload race failed: '.json_encode($differentKeyResults);
}

// 4 and 5. A forced history insert failure rolls back the transaction,
// and the same key can retry successfully after failure injection is removed.
$retryUser = $createUser('Retry After Failure');
$retryEvent = $createEvent();
$retryTicket = $createTicketType($retryEvent, ['total_quantity' => 5]);
$retryKey = 'retry-'.$runId;

$retryFailureResults = $runPair(
    'forced-failure',
    'forced-failure',
    $retryUser,
    null,
    $retryEvent,
    $retryTicket,
    $retryKey,
    1,
    1,
    ['error'],
    [1]
);

$forcedFailureCount = count(array_filter(
    $retryFailureResults,
    fn (array $result): bool => ($result['status'] ?? null) === 'error'
        && ($result['failure_injection_activated'] ?? false) === true
        && ($result['message'] ?? null) === 'Forced booking concurrency test failure'
));
if ($forcedFailureCount !== 2) {
    $failures[] = 'forced mid-transaction failure: both workers must report the expected injected error';
}

$rollbackBookingCount = Booking::query()
    ->where('user_id', $retryUser->id)
    ->where('event_id', $retryEvent->id)
    ->count();
$rollbackItemCount = DB::table('booking_items')
    ->whereIn('booking_id', function ($query) use ($retryEvent, $retryUser) {
        $query->select('id')
            ->from('bookings')
            ->where('event_id', $retryEvent->id)
            ->where('user_id', $retryUser->id);
    })
    ->count();
$rollbackHistoryCount = DB::table('booking_status_histories')
    ->whereIn('booking_id', function ($query) use ($retryEvent, $retryUser) {
        $query->select('id')
            ->from('bookings')
            ->where('event_id', $retryEvent->id)
            ->where('user_id', $retryUser->id);
    })
    ->count();
$rollbackIdempotencyCount = IdempotencyKey::query()
    ->where('user_id', $retryUser->id)
    ->where('key', $retryKey)
    ->count();
$rollbackInventory = TicketType::query()->findOrFail($retryTicket->id);

$rollbackPassed = $rollbackBookingCount === 0
    && $rollbackItemCount === 0
    && $rollbackHistoryCount === 0
    && $rollbackIdempotencyCount === 0
    && $rollbackInventory->reserved_quantity === 0;

if ($rollbackPassed) {
    $passes[] = 'forced mid-transaction failure: booking/items/history/idempotency/inventory rolled back';
} else {
    $failures[] = 'forced mid-transaction failure did not fully rollback';
}

$retryResults = $runPair(
    'retry-after-failure',
    'retry-after-failure',
    $retryUser,
    null,
    $retryEvent,
    $retryTicket,
    $retryKey,
    1,
    1
);

$retryBookingCount = Booking::query()
    ->where('user_id', $retryUser->id)
    ->where('event_id', $retryEvent->id)
    ->count();
$retryIdempotency = IdempotencyKey::query()
    ->where('user_id', $retryUser->id)
    ->where('key', $retryKey)
    ->first();
$retryInventory = TicketType::query()->findOrFail($retryTicket->id);

if (
    $retryBookingCount === 1
    && $retryIdempotency !== null
    && $retryIdempotency->status === 'COMPLETED'
    && $retryInventory->reserved_quantity === 1
) {
    $passes[] = 'retry after forced failure: created once and idempotency is COMPLETED';
} else {
    $failures[] = 'retry after forced failure failed: '.json_encode($retryResults);
}

// 6. Two processes cancel the same booking concurrently.
$cancelUser = $createUser('Concurrent Cancellation');
$cancelEvent = $createEvent();
$cancelTicket = $createTicketType($cancelEvent, ['reserved_quantity' => 2]);
$cancelBooking = Booking::forceCreate([
    'code' => 'BK-CANCEL-RACE-'.$runId,
    'user_id' => $cancelUser->id,
    'event_id' => $cancelEvent->id,
    'status' => 'PENDING_PAYMENT',
    'total_amount' => '20.00',
    'expires_at' => now()->addMinutes(15),
    'confirmed_at' => null,
    'cancelled_at' => null,
]);
BookingItem::forceCreate([
    'booking_id' => $cancelBooking->id,
    'ticket_type_id' => $cancelTicket->id,
    'quantity' => 2,
    'unit_price' => '10.00',
    'subtotal' => '20.00',
]);

$cancelScenarioRoot = $tempRoot.'/cancel-race';
mkdir($cancelScenarioRoot, 0777, true);
$cancelStart = $cancelScenarioRoot.'/start';
$cancelReadyA = $cancelScenarioRoot.'/ready-a';
$cancelReadyB = $cancelScenarioRoot.'/ready-b';
$cancelResultA = $cancelScenarioRoot.'/result-a.json';
$cancelResultB = $cancelScenarioRoot.'/result-b.json';
$cancelWorker = dirname(__DIR__).'/Concurrency/booking_cancellation_worker.php';

$launchCancellation = function (string $workerId, string $readyFile, string $resultFile) use (
    $cancelWorker,
    $cancelStart,
    $cancelBooking,
    $cancelUser,
    $workerEnvironment

): array {
    $command = [
        PHP_BINARY,
        $cancelWorker,
        $workerId,
        $readyFile,
        $cancelStart,
        $resultFile,
        (string) $cancelBooking->id,
    ];
    $environment = array_merge(
        $workerEnvironment,
        ['CANCELLATION_WORKER_USER_ID' => (string) $cancelUser->id]
    );
    $pipes = [];
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2),
        $environment
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Could not start cancellation worker.');
    }

    return [$process, $pipes];
};

[$cancelProcessA, $cancelPipesA] = $launchCancellation('a', $cancelReadyA, $cancelResultA);
[$cancelProcessB, $cancelPipesB] = $launchCancellation('b', $cancelReadyB, $cancelResultB);

if (! $waitForFiles([$cancelReadyA, $cancelReadyB])) {
    proc_terminate($cancelProcessA);
    proc_terminate($cancelProcessB);
    $closeProcess($cancelPipesA, $cancelProcessA);
    $closeProcess($cancelPipesB, $cancelProcessB);
    throw new RuntimeException('Cancellation workers did not reach barrier.');
}

touch($cancelStart);

if (! $waitForFiles([$cancelResultA, $cancelResultB])) {
    proc_terminate($cancelProcessA);
    proc_terminate($cancelProcessB);
    $closeProcess($cancelPipesA, $cancelProcessA);
    $closeProcess($cancelPipesB, $cancelProcessB);
    throw new RuntimeException('Cancellation workers did not return results.');
}

$cancelExitA = $closeProcess($cancelPipesA, $cancelProcessA);
$cancelExitB = $closeProcess($cancelPipesB, $cancelProcessB);
if ($cancelExitA !== 0 || $cancelExitB !== 0) {
    throw new RuntimeException("Cancellation worker exited unexpectedly: exit={$cancelExitA}/{$cancelExitB}.");
}

$cancelResults = [
    json_decode((string) file_get_contents($cancelResultA), true),
    json_decode((string) file_get_contents($cancelResultB), true),
];
foreach ($cancelResults as $result) {
    if (($result['database'] ?? null) !== $testEnvironment['RELATIONSHIP_TEST_DB_DATABASE']) {
        throw new RuntimeException('Cancellation worker connected to an unexpected database.');
    }
    if (! in_array($result['status'] ?? null, ['success', 'conflict'], true)) {
        throw new RuntimeException('Cancellation worker reported an unexpected failure.');
    }
}
$cancelSuccesses = count(array_filter(
    $cancelResults,
    fn (array $result): bool => ($result['status'] ?? null) === 'success'
));
$cancelConflicts = count(array_filter(
    $cancelResults,
    fn (array $result): bool => ($result['code'] ?? null) === 'BOOKING_NOT_CANCELLABLE'
));
$cancelBookingFresh = $cancelBooking->fresh();
$cancelTicketFresh = $cancelTicket->fresh();
$cancelHistoryCount = DB::table('booking_status_histories')
    ->where('booking_id', $cancelBooking->id)
    ->where('from_status', 'PENDING_PAYMENT')
    ->where('to_status', 'CANCELLED')
    ->count();

if (
    $cancelSuccesses === 1
    && $cancelConflicts === 1
    && $cancelBookingFresh->status === 'CANCELLED'
    && $cancelTicketFresh->reserved_quantity === 0
    && $cancelHistoryCount === 1
) {
    $passes[] = 'cancel race: 1 success, 1 conflict, reserved_quantity=0, 1 CANCELLED history';
} else {
    $failures[] = 'cancel race failed: '.json_encode($cancelResults);
}

// 7. Two processes expire the same booking concurrently.
$expirationUser = $createUser('Concurrent Expiration');
$expirationEvent = $createEvent();
$expirationTicket = $createTicketType($expirationEvent, ['reserved_quantity' => 2]);
$expirationBooking = Booking::forceCreate([
    'code' => 'BK-EXP-RACE-'.$runId,
    'user_id' => $expirationUser->id,
    'event_id' => $expirationEvent->id,
    'status' => 'PENDING_PAYMENT',
    'total_amount' => '20.00',
    'expires_at' => now()->subMinute(),
    'confirmed_at' => null,
    'cancelled_at' => null,
]);
BookingItem::forceCreate([
    'booking_id' => $expirationBooking->id,
    'ticket_type_id' => $expirationTicket->id,
    'quantity' => 2,
    'unit_price' => '10.00',
    'subtotal' => '20.00',
]);

$expirationScenarioRoot = $tempRoot.'/expiration-race';
mkdir($expirationScenarioRoot, 0777, true);
$expirationStart = $expirationScenarioRoot.'/start';
$expirationReadyA = $expirationScenarioRoot.'/ready-a';
$expirationReadyB = $expirationScenarioRoot.'/ready-b';
$expirationResultA = $expirationScenarioRoot.'/result-a.json';
$expirationResultB = $expirationScenarioRoot.'/result-b.json';
$expirationWorker = dirname(__DIR__).'/Concurrency/booking_expiration_worker.php';

$launchExpiration = function (string $workerId, string $readyFile, string $resultFile) use (
    $expirationWorker,
    $expirationStart,
    $expirationBooking,
    $workerEnvironment
): array {
    $command = [
        PHP_BINARY,
        $expirationWorker,
        $workerId,
        $readyFile,
        $expirationStart,
        $resultFile,
        (string) $expirationBooking->id,
    ];
    $pipes = [];
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 2),
        $workerEnvironment
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Could not start expiration worker.');
    }

    return [$process, $pipes];
};

[$expirationProcessA, $expirationPipesA] = $launchExpiration('a', $expirationReadyA, $expirationResultA);
[$expirationProcessB, $expirationPipesB] = $launchExpiration('b', $expirationReadyB, $expirationResultB);

if (! $waitForFiles([$expirationReadyA, $expirationReadyB])) {
    proc_terminate($expirationProcessA);
    proc_terminate($expirationProcessB);
    $closeProcess($expirationPipesA, $expirationProcessA);
    $closeProcess($expirationPipesB, $expirationProcessB);
    throw new RuntimeException('Expiration workers did not reach barrier.');
}
touch($expirationStart);

if (! $waitForFiles([$expirationResultA, $expirationResultB])) {
    proc_terminate($expirationProcessA);
    proc_terminate($expirationProcessB);
    $closeProcess($expirationPipesA, $expirationProcessA);
    $closeProcess($expirationPipesB, $expirationProcessB);
    throw new RuntimeException('Expiration workers did not return results.');
}
$expirationExitA = $closeProcess($expirationPipesA, $expirationProcessA);
$expirationExitB = $closeProcess($expirationPipesB, $expirationProcessB);
if ($expirationExitA !== 0 || $expirationExitB !== 0) {
    throw new RuntimeException("Expiration worker exited unexpectedly: exit={$expirationExitA}/{$expirationExitB}.");
}

$expirationResults = [
    json_decode((string) file_get_contents($expirationResultA), true),
    json_decode((string) file_get_contents($expirationResultB), true),
];
foreach ($expirationResults as $result) {
    if (($result['database'] ?? null) !== $testEnvironment['RELATIONSHIP_TEST_DB_DATABASE']) {
        throw new RuntimeException('Expiration worker connected to an unexpected database.');
    }
    if (! in_array($result['status'] ?? null, ['success', 'conflict'], true)) {
        throw new RuntimeException('Expiration worker reported an unexpected failure.');
    }
}
$expirationSuccesses = count(array_filter(
    $expirationResults,
    fn (array $result): bool => ($result['expired'] ?? false) === true
));
$expirationBookingFresh = $expirationBooking->fresh();
$expirationTicketFresh = $expirationTicket->fresh();
$expirationHistoryCount = DB::table('booking_status_histories')
    ->where('booking_id', $expirationBooking->id)
    ->where('from_status', 'PENDING_PAYMENT')
    ->where('to_status', 'EXPIRED')
    ->count();

if (
    $expirationSuccesses === 1
    && $expirationBookingFresh->status === 'EXPIRED'
    && $expirationTicketFresh->reserved_quantity === 0
    && $expirationHistoryCount === 1
) {
    $passes[] = 'expiration race: 1 release, 1 no-op, reserved_quantity=0, 1 EXPIRED history';
} else {
    $failures[] = 'expiration race failed: '.json_encode($expirationResults);
}

// 8. Expiration and cancellation race for the same stale booking.
$raceUser = $createUser('Expiration Cancellation Race');
$raceEvent = $createEvent();
$raceTicket = $createTicketType($raceEvent, ['reserved_quantity' => 2]);
$raceBooking = Booking::forceCreate([
    'code' => 'BK-EXP-CANCEL-RACE-'.$runId,
    'user_id' => $raceUser->id,
    'event_id' => $raceEvent->id,
    'status' => 'PENDING_PAYMENT',
    'total_amount' => '20.00',
    'expires_at' => now()->subMinute(),
    'confirmed_at' => null,
    'cancelled_at' => null,
]);
BookingItem::forceCreate([
    'booking_id' => $raceBooking->id,
    'ticket_type_id' => $raceTicket->id,
    'quantity' => 2,
    'unit_price' => '10.00',
    'subtotal' => '20.00',
]);

$raceRoot = $tempRoot.'/expiration-cancellation-race';
mkdir($raceRoot, 0777, true);
$raceStart = $raceRoot.'/start';
$raceReadyA = $raceRoot.'/ready-expiration';
$raceReadyB = $raceRoot.'/ready-cancellation';
$raceResultA = $raceRoot.'/result-expiration.json';
$raceResultB = $raceRoot.'/result-cancellation.json';

$raceExpirationProcess = proc_open(
    [
        PHP_BINARY,
        $expirationWorker,
        'expiration',
        $raceReadyA,
        $raceStart,
        $raceResultA,
        (string) $raceBooking->id,
    ],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $raceExpirationPipes,
    dirname(__DIR__, 2),
    $workerEnvironment
);

if (! is_resource($raceExpirationProcess)) {
    throw new RuntimeException('Could not start expiration race worker.');
}

$raceCancellationEnvironment = array_merge(
    $workerEnvironment,
    ['CANCELLATION_WORKER_USER_ID' => (string) $raceUser->id]
);
$raceCancellationProcess = proc_open(
    [
        PHP_BINARY,
        $cancelWorker,
        'cancellation',
        $raceReadyB,
        $raceStart,
        $raceResultB,
        (string) $raceBooking->id,
    ],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $raceCancellationPipes,
    dirname(__DIR__, 2),
    $raceCancellationEnvironment
);

if (! is_resource($raceCancellationProcess)) {
    proc_terminate($raceExpirationProcess);
    $closeProcess($raceExpirationPipes, $raceExpirationProcess);
    throw new RuntimeException('Could not start cancellation race worker.');
}

if (! $waitForFiles([$raceReadyA, $raceReadyB])) {
    proc_terminate($raceExpirationProcess);
    proc_terminate($raceCancellationProcess);
    $closeProcess($raceExpirationPipes, $raceExpirationProcess);
    $closeProcess($raceCancellationPipes, $raceCancellationProcess);
    throw new RuntimeException('Expiration/cancellation race workers did not reach barrier.');
}
touch($raceStart);

if (! $waitForFiles([$raceResultA, $raceResultB])) {
    proc_terminate($raceExpirationProcess);
    proc_terminate($raceCancellationProcess);
    $closeProcess($raceExpirationPipes, $raceExpirationProcess);
    $closeProcess($raceCancellationPipes, $raceCancellationProcess);
    throw new RuntimeException('Expiration/cancellation race workers did not return results.');
}
$raceExpirationExit = $closeProcess($raceExpirationPipes, $raceExpirationProcess);
$raceCancellationExit = $closeProcess($raceCancellationPipes, $raceCancellationProcess);
if ($raceExpirationExit !== 0 || $raceCancellationExit !== 0) {
    throw new RuntimeException("Race worker exited unexpectedly: exit={$raceExpirationExit}/{$raceCancellationExit}.");
}

$raceExpirationResult = json_decode((string) file_get_contents($raceResultA), true);
$raceCancellationResult = json_decode((string) file_get_contents($raceResultB), true);
if (
    ($raceExpirationResult['database'] ?? null) !== $testEnvironment['RELATIONSHIP_TEST_DB_DATABASE']
    || ($raceCancellationResult['database'] ?? null) !== $testEnvironment['RELATIONSHIP_TEST_DB_DATABASE']
) {
    throw new RuntimeException('Expiration/cancellation race worker connected to an unexpected database.');
}
if (
    ! in_array($raceExpirationResult['status'] ?? null, ['success', 'conflict'], true)
    || ! in_array($raceCancellationResult['status'] ?? null, ['success', 'conflict'], true)
) {
    throw new RuntimeException('Expiration/cancellation race worker reported an unexpected failure.');
}
$raceBookingFresh = $raceBooking->fresh();
$raceTicketFresh = $raceTicket->fresh();
$raceTransitionCount = DB::table('booking_status_histories')
    ->where('booking_id', $raceBooking->id)
    ->where(function ($query) {
        $query->where(function ($query) {
            $query->where('from_status', 'PENDING_PAYMENT')
                ->where('to_status', 'EXPIRED');
        })->orWhere(function ($query) {
            $query->where('from_status', 'PENDING_PAYMENT')
                ->where('to_status', 'CANCELLED');
        });
    })
    ->count();

$raceValidOutcome = in_array($raceBookingFresh->status, ['EXPIRED', 'CANCELLED'], true)
    && $raceTicketFresh->reserved_quantity === 0
    && $raceTicketFresh->reserved_quantity >= 0
    && $raceTransitionCount === 1
    && (
        ($raceBookingFresh->status === 'EXPIRED'
            && (($raceExpirationResult['expired'] ?? false) === true
                || ($raceCancellationResult['code'] ?? null) === 'BOOKING_NOT_CANCELLABLE'))
        || ($raceBookingFresh->status === 'CANCELLED'
            && ($raceCancellationResult['status'] ?? null) === 'success')
    );

if ($raceValidOutcome) {
    $passes[] = 'expiration/cancel race: exactly 1 transition, reserved_quantity=0';
} else {
    $failures[] = 'expiration/cancel race failed: '.json_encode([
        'expiration' => $raceExpirationResult,
        'cancellation' => $raceCancellationResult,
    ]);
}

foreach ($passes as $pass) {
    echo "PASS {$pass}\n";
}

foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL {$failure}\n");
}

echo 'Tests: '.(count($passes) + count($failures)).' run, '.count($passes).' passed, '.count($failures).' failed.'."\n";

exit(count($failures) === 0 ? 0 : 1);
