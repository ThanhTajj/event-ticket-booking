<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\IsolatedTestDatabase;
use Tests\TestCase;

class IsolatedTestDatabaseTest extends TestCase
{
    public function test_rejects_development_database(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to run tests');

        IsolatedTestDatabase::validateEnvironment([
            'RELATIONSHIP_TEST_DB_HOST' => '127.0.0.1',
            'RELATIONSHIP_TEST_DB_PORT' => '3307',
            'RELATIONSHIP_TEST_DB_DATABASE' => 'event_ticket_booking',
            'RELATIONSHIP_TEST_DB_USERNAME' => 'event_ticket_booking',
            'RELATIONSHIP_TEST_DB_PASSWORD' => 'test-password',
        ]);
    }

    public function test_missing_environment_setting_fails_fast(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing required isolated test database setting');

        IsolatedTestDatabase::validateEnvironment([
            'RELATIONSHIP_TEST_DB_HOST' => '127.0.0.1',
            'RELATIONSHIP_TEST_DB_PORT' => '3307',
            'RELATIONSHIP_TEST_DB_DATABASE' => 'event_ticket_booking_relationship_test',
            'RELATIONSHIP_TEST_DB_USERNAME' => '',
            'RELATIONSHIP_TEST_DB_PASSWORD' => 'test-password',
        ]);
    }

    public function test_accepts_expected_test_database_configuration(): void
    {
        $environment = IsolatedTestDatabase::validateEnvironment([
            'RELATIONSHIP_TEST_DB_HOST' => '127.0.0.1',
            'RELATIONSHIP_TEST_DB_PORT' => '3307',
            'RELATIONSHIP_TEST_DB_DATABASE' => 'event_ticket_booking_relationship_test',
            'RELATIONSHIP_TEST_DB_USERNAME' => 'event_ticket_booking',
            'RELATIONSHIP_TEST_DB_PASSWORD' => 'test-password',
        ]);

        $this->assertSame('event_ticket_booking_relationship_test', $environment['RELATIONSHIP_TEST_DB_DATABASE']);
    }

    #[DataProvider('validLoopbackHosts')]
    public function test_accepts_loopback_hosts(string $host): void
    {
        $environment = IsolatedTestDatabase::validateEnvironment([
            'RELATIONSHIP_TEST_DB_HOST' => $host,
            'RELATIONSHIP_TEST_DB_PORT' => '3307',
            'RELATIONSHIP_TEST_DB_DATABASE' => 'event_ticket_booking_relationship_test',
            'RELATIONSHIP_TEST_DB_USERNAME' => 'event_ticket_booking',
            'RELATIONSHIP_TEST_DB_PASSWORD' => 'test-password',
        ]);

        $this->assertSame($host, $environment['RELATIONSHIP_TEST_DB_HOST']);
    }

    public static function validLoopbackHosts(): array
    {
        return [
            'IPv4 loopback' => ['127.0.0.1'],
            'localhost' => ['localhost'],
            'IPv6 loopback' => ['::1'],
        ];
    }

    #[DataProvider('invalidRemoteHosts')]
    public function test_rejects_remote_hosts(string $host): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The isolated test database host must be');

        IsolatedTestDatabase::validateEnvironment([
            'RELATIONSHIP_TEST_DB_HOST' => $host,
            'RELATIONSHIP_TEST_DB_PORT' => '3307',
            'RELATIONSHIP_TEST_DB_DATABASE' => 'event_ticket_booking_relationship_test',
            'RELATIONSHIP_TEST_DB_USERNAME' => 'event_ticket_booking',
            'RELATIONSHIP_TEST_DB_PASSWORD' => 'test-password',
        ]);
    }

    public static function invalidRemoteHosts(): array
    {
        return [
            'remote IPv4' => ['192.168.1.10'],
            'unspecified IPv4' => ['0.0.0.0'],
            'remote IPv6' => ['2001:db8::1'],
            'remote hostname' => ['db.example.com'],
        ];
    }

    public function test_worker_environment_uses_validated_test_database(): void
    {
        $environment = IsolatedTestDatabase::environmentForWorkers([
            'RELATIONSHIP_TEST_DB_HOST' => '127.0.0.1',
            'RELATIONSHIP_TEST_DB_PORT' => '3307',
            'RELATIONSHIP_TEST_DB_DATABASE' => 'event_ticket_booking_relationship_test',
            'RELATIONSHIP_TEST_DB_USERNAME' => 'event_ticket_booking',
            'RELATIONSHIP_TEST_DB_PASSWORD' => 'test-password',
        ]);

        $this->assertSame('127.0.0.1', $environment['RELATIONSHIP_TEST_DB_HOST']);
        $this->assertSame('3307', $environment['RELATIONSHIP_TEST_DB_PORT']);
        $this->assertSame('event_ticket_booking_relationship_test', $environment['RELATIONSHIP_TEST_DB_DATABASE']);
        $this->assertSame('event_ticket_booking', $environment['RELATIONSHIP_TEST_DB_USERNAME']);
        $this->assertSame('test-password', $environment['RELATIONSHIP_TEST_DB_PASSWORD']);
    }
}
