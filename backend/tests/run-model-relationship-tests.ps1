$ErrorActionPreference = 'Stop'

Set-Location (Join-Path $PSScriptRoot '..')

$containerName = 'event-ticket-booking-rel-test-' + [Guid]::NewGuid().ToString('N').Substring(0, 8)
$databaseName = 'event_ticket_booking_relationship_test'
$testUsername = 'relationship_test'
$testPassword = [Guid]::NewGuid().ToString('N')
$rootPassword = [Guid]::NewGuid().ToString('N')
$listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
$listener.Start()
$testPort = $listener.LocalEndpoint.Port
$listener.Stop()
$containerStarted = $false
$environmentNames = @(
    'DB_CONNECTION',
    'DB_HOST',
    'DB_PORT',
    'DB_DATABASE',
    'DB_USERNAME',
    'DB_PASSWORD',
    'DB_URL',
    'DB_SOCKET',
    'MYSQL_ATTR_SSL_CA',
    'RELATIONSHIP_TEST_DB_HOST',
    'RELATIONSHIP_TEST_DB_PORT',
    'RELATIONSHIP_TEST_DB_DATABASE',
    'RELATIONSHIP_TEST_DB_USERNAME',
    'RELATIONSHIP_TEST_DB_PASSWORD',
    'RELATIONSHIP_TEST_DB_ROOT_PASSWORD'
)
$previousEnvironment = @{}

try {
    foreach ($name in $environmentNames) {
        $previousEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
    }

    $testEnvironment = @{
        DB_CONNECTION = 'mysql'
        DB_HOST = '127.0.0.1'
        DB_PORT = [string]$testPort
        DB_DATABASE = $databaseName
        DB_USERNAME = $testUsername
        DB_PASSWORD = $testPassword
        DB_URL = ''
        DB_SOCKET = ''
        MYSQL_ATTR_SSL_CA = ''
        RELATIONSHIP_TEST_DB_HOST = '127.0.0.1'
        RELATIONSHIP_TEST_DB_PORT = [string]$testPort
        RELATIONSHIP_TEST_DB_DATABASE = $databaseName
        RELATIONSHIP_TEST_DB_USERNAME = $testUsername
        RELATIONSHIP_TEST_DB_PASSWORD = $testPassword
        RELATIONSHIP_TEST_DB_ROOT_PASSWORD = $rootPassword
    }

    foreach ($name in $testEnvironment.Keys) {
        [Environment]::SetEnvironmentVariable($name, $testEnvironment[$name], 'Process')
    }

    $publishedPort = "127.0.0.1:$testPort`:3306"
    docker run --detach --rm --name $containerName --publish $publishedPort --mount 'type=tmpfs,destination=/var/lib/mysql,tmpfs-size=1073741824' --env "MYSQL_ROOT_PASSWORD=$rootPassword" --env "MYSQL_DATABASE=$databaseName" --env "MYSQL_USER=$testUsername" --env "MYSQL_PASSWORD=$testPassword" mysql:8.0.37
    if ($LASTEXITCODE -ne 0) {
        throw 'Could not start disposable MySQL test container.'
    }
    $containerStarted = $true

    $mountInfo = docker inspect --format '{{range .Mounts}}{{.Type}} {{.Destination}};{{end}}' $containerName
    Write-Output "Disposable container mounts: $mountInfo"
    if ($mountInfo -notmatch 'tmpfs /var/lib/mysql') {
        throw 'Test database storage is not tmpfs; refusing to run migrations or tests.'
    }

    $ready = $false
    for ($attempt = 0; $attempt -lt 90; $attempt++) {
        docker exec --env "MYSQL_PWD=$rootPassword" $containerName mysqladmin ping --host=127.0.0.1 --user=root --silent
        if ($LASTEXITCODE -eq 0) {
            $ready = $true
            break
        }
        Start-Sleep -Seconds 2
    }
    if (-not $ready) {
        throw 'Disposable MySQL test server did not become ready in time.'
    }

    Write-Output 'Applying existing migrations to the isolated, empty test database.'
    php artisan migrate --force --no-interaction
    if ($LASTEXITCODE -ne 0) {
        throw 'Migrations failed on the isolated test database.'
    }

    Write-Output 'Running focused relationship integration test.'
    php artisan test tests\Feature\ModelRelationshipsDatabaseTest.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Focused relationship integration test failed.'
    }

    Write-Output 'Running focused event management feature tests.'
    php artisan test tests\Feature\EventManagementTest.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Focused event management feature tests failed.'
    }

    Write-Output 'Running focused ticket type management feature tests.'
    php artisan test tests\Feature\TicketTypeManagementTest.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Focused ticket type management feature tests failed.'
    }

    Write-Output 'Running focused booking engine feature tests.'
    php artisan test tests\Feature\BookingEngineTest.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Focused booking engine feature tests failed.'
    }

    Write-Output 'Running focused booking cancellation feature tests.'
    php artisan test tests\Feature\BookingCancellationTest.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Focused booking cancellation feature tests failed.'
    }

    Write-Output 'Running real MySQL booking concurrency processes.'
    php tests\Concurrency\booking_concurrency_runner.php
    if ($LASTEXITCODE -ne 0) {
        throw 'Real MySQL booking concurrency tests failed.'
    }

    Write-Output 'Running the complete PHPUnit suite.'
    php artisan test
    if ($LASTEXITCODE -ne 0) {
        throw 'The complete PHPUnit suite failed.'
    }
}
finally {
    if ($containerStarted) {
        docker stop $containerName 2>$null | Out-Null
    }

    foreach ($name in $environmentNames) {
        [Environment]::SetEnvironmentVariable($name, $previousEnvironment[$name], 'Process')
    }
}
