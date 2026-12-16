<?php

use App\Services\SepayWebhookService;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\IsolatedTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

IsolatedTestDatabase::configureLaravel();

$encodedPayload = $argv[1] ?? '';
$payload = json_decode((string) base64_decode($encodedPayload, true), true);

if (! is_array($payload)) {
    fwrite(STDERR, "Invalid webhook worker payload.\n");
    exit(1);
}

try {
    app(SepayWebhookService::class)->process($payload);
    fwrite(STDOUT, "ok\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
