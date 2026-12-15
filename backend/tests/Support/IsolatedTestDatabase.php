<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final class IsolatedTestDatabase
{
    public const DATABASE = 'event_ticket_booking_relationship_test';

    public static function requiredEnvironment(): array
    {
        $names = [
            'RELATIONSHIP_TEST_DB_HOST',
            'RELATIONSHIP_TEST_DB_PORT',
            'RELATIONSHIP_TEST_DB_DATABASE',
            'RELATIONSHIP_TEST_DB_USERNAME',
            'RELATIONSHIP_TEST_DB_PASSWORD',
        ];

        $values = [];
        foreach ($names as $name) {
            $value = getenv($name);
            if (! is_string($value) || $value === '') {
                throw new RuntimeException("Missing required isolated test database setting: {$name}.");
            }
            $values[$name] = $value;
        }

        return $values;
    }

    public static function validateEnvironment(?array $environment = null): array
    {
        $environment ??= [
            'RELATIONSHIP_TEST_DB_HOST' => getenv('RELATIONSHIP_TEST_DB_HOST'),
            'RELATIONSHIP_TEST_DB_PORT' => getenv('RELATIONSHIP_TEST_DB_PORT'),
            'RELATIONSHIP_TEST_DB_DATABASE' => getenv('RELATIONSHIP_TEST_DB_DATABASE'),
            'RELATIONSHIP_TEST_DB_USERNAME' => getenv('RELATIONSHIP_TEST_DB_USERNAME'),
            'RELATIONSHIP_TEST_DB_PASSWORD' => getenv('RELATIONSHIP_TEST_DB_PASSWORD'),
        ];

        $names = [
            'RELATIONSHIP_TEST_DB_HOST',
            'RELATIONSHIP_TEST_DB_PORT',
            'RELATIONSHIP_TEST_DB_DATABASE',
            'RELATIONSHIP_TEST_DB_USERNAME',
            'RELATIONSHIP_TEST_DB_PASSWORD',
        ];
        foreach ($names as $name) {
            $value = $environment[$name] ?? null;
            if (! is_string($value) || $value === '') {
                throw new RuntimeException("Missing required isolated test database setting: {$name}.");
            }
        }

        if (! ctype_digit($environment['RELATIONSHIP_TEST_DB_PORT'])) {
            throw new RuntimeException('The isolated test database port must be numeric.');
        }

        $port = (int) $environment['RELATIONSHIP_TEST_DB_PORT'];
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('The isolated test database port is outside the valid TCP range.');
        }

        if ($environment['RELATIONSHIP_TEST_DB_DATABASE'] !== self::DATABASE) {
            throw new RuntimeException(
                'Refusing to run tests against database "'.
                $environment['RELATIONSHIP_TEST_DB_DATABASE'].'"; expected "'.
                self::DATABASE.'".'
            );
        }

        $host = $environment['RELATIONSHIP_TEST_DB_HOST'];
        if (! in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException(
                'The isolated test database host must be 127.0.0.1, localhost, or ::1.'
            );
        }

        return $environment;
    }

    public static function configureLaravel(?array $environment = null): void
    {
        $environment = self::validateEnvironment($environment);
        $host = $environment['RELATIONSHIP_TEST_DB_HOST'];
        $port = $environment['RELATIONSHIP_TEST_DB_PORT'];

        $connection = config('database.connections.mysql');
        $connection['url'] = null;
        $connection['host'] = $host;
        $connection['port'] = $port;
        $connection['database'] = self::DATABASE;
        $connection['username'] = $environment['RELATIONSHIP_TEST_DB_USERNAME'];
        $connection['password'] = $environment['RELATIONSHIP_TEST_DB_PASSWORD'];

        Config::set('database.connections.mysql', $connection);
        Config::set('database.default', 'mysql');
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');

        if (DB::connection()->getDriverName() !== 'mysql') {
            throw new RuntimeException('Isolated tests must use the MySQL database driver.');
        }

        $actualDatabase = DB::selectOne('SELECT DATABASE() AS database_name')->database_name;
        if ($actualDatabase !== self::DATABASE) {
            throw new RuntimeException(
                'Laravel connected to the wrong database: expected "'.
                self::DATABASE.'", got "'.$actualDatabase.'".'
            );
        }

        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, self::DATABASE),
            $environment['RELATIONSHIP_TEST_DB_USERNAME'],
            $environment['RELATIONSHIP_TEST_DB_PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $actualDatabase = $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($actualDatabase !== self::DATABASE) {
            throw new RuntimeException(
                'PDO connected to the wrong database: expected "'.
                self::DATABASE.'", got "'.$actualDatabase.'".'
            );
        }
    }

    public static function environmentForWorkers(?array $environment = null): array
    {
        $environment = self::validateEnvironment($environment);

        return array_merge(getenv(), [
            'RELATIONSHIP_TEST_DB_HOST' => $environment['RELATIONSHIP_TEST_DB_HOST'],
            'RELATIONSHIP_TEST_DB_PORT' => $environment['RELATIONSHIP_TEST_DB_PORT'],
            'RELATIONSHIP_TEST_DB_DATABASE' => $environment['RELATIONSHIP_TEST_DB_DATABASE'],
            'RELATIONSHIP_TEST_DB_USERNAME' => $environment['RELATIONSHIP_TEST_DB_USERNAME'],
            'RELATIONSHIP_TEST_DB_PASSWORD' => $environment['RELATIONSHIP_TEST_DB_PASSWORD'],
        ]);
    }
}
