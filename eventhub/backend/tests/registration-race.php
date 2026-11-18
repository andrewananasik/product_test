<?php

declare(strict_types=1);

use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\HttpClient;

require __DIR__.'/bootstrap.php';

function waitForBlockedRequests(Connection $database, int $expected): void
{
    $deadline = hrtime(true) + 5_000_000_000;
    do {
        $database->executeQuery('SELECT pg_stat_clear_snapshot()');
        $waiting = (int) $database->fetchOne(<<<'SQL'
            WITH RECURSIVE blocked(pid) AS (
                SELECT pg_backend_pid()
                UNION
                SELECT activity.pid FROM pg_stat_activity activity
                JOIN blocked ON blocked.pid = ANY(pg_blocking_pids(activity.pid))
                WHERE activity.datname = current_database()
            )
            SELECT COUNT(*) FROM blocked WHERE pid <> pg_backend_pid()
            SQL);
        if ($waiting === $expected) {
            return;
        }
        usleep(20_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException("Expected $expected workers waiting for the same event, found $waiting.");
}

// Run inside the local API container, alongside its HTTP workers.
$kernel = new Kernel('dev', false);
$kernel->boot();
$database = $kernel->getContainer()->get('doctrine')->getConnection();
$group = in_array('--group', $argv, true);
$capacity = $group ? 3 : 1;
$seatsPerRequest = $group ? 2 : 1;
$remaining = $capacity - $seatsPerRequest;
$eventId = 'registration-race-'.bin2hex(random_bytes(8));
$path = '/api/events/'.$eventId;
$registrationPath = $path.'/registrations'.($group ? '/group' : '');
$sockets = [];
$database->insert('event_inventory', [
    'event_id' => $eventId,
    'capacity' => $capacity,
    'content' => json_encode(['startsAt' => new DateTimeImmutable('+1 day')->format(DATE_ATOM)], JSON_THROW_ON_ERROR),
]);

try {
    $database->beginTransaction();
    $database->fetchOne('SELECT event_id FROM event_inventory WHERE event_id = ? FOR UPDATE', [$eventId]);
    foreach (['alice', 'bob'] as $index => $participant) {
        $socket = stream_socket_client('tcp://127.0.0.1:8080', timeout: 5);
        if (false === $socket) {
            throw new RuntimeException('Could not connect to the local API.');
        }
        $sockets[$participant] = $socket;
        stream_set_timeout($socket, 5);
        $body = $group ? json_encode(['emails' => ["$participant-1@example.test", "$participant-2@example.test"]], JSON_THROW_ON_ERROR) : '';
        $length = strlen($body);
        fwrite($socket, "POST $registrationPath HTTP/1.1\r\nHost: localhost\r\nAuthorization: Bearer local-demo-$participant\r\nContent-Type: application/json\r\nContent-Length: $length\r\nConnection: close\r\n\r\n$body");
        // A PHP worker can accept both sockets before handling either. Start the
        // next request only once the first worker is blocked inside PostgreSQL.
        waitForBlockedRequests($database, $index + 1);
    }

    // Both requests are waiting for the same event when the test releases it.
    $database->commit();

    $statuses = [];
    foreach ($sockets as $participant => $socket) {
        $response = stream_get_contents($socket);
        if (false === $response || !preg_match('/\AHTTP\/1\.[01] (\d{3}) /', $response, $headers)) {
            throw new RuntimeException("Invalid HTTP response for $participant.");
        }
        $status = (int) $headers[1];
        $statuses[] = $status;
        [, $json] = explode("\r\n\r\n", $response, 2);
        $payload = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (409 === $status) {
            $expected = $group ? ['error' => 'insufficient_places', 'available' => 1] : ['error' => 'sold_out'];
            if ($payload !== $expected) {
                throw new RuntimeException("Wrong conflict response for $participant.");
            }
            printf("%s HTTP %d %s\n", $participant, $status, $json);
        } else {
            if ($group && 201 === $status && 2 !== count(array_unique($payload['registrationIds']))) {
                throw new RuntimeException("Incomplete group registration for $participant.");
            }
            printf("%s HTTP %d\n", $participant, $status);
        }
    }
    sort($statuses);
    $inventory = HttpClient::create(['timeout' => 5])->request('GET', 'http://127.0.0.1:8080'.$path.'/availability')->toArray();
    if ([201, 409] !== $statuses || $seatsPerRequest !== $inventory['registered'] || $remaining !== $inventory['available']) {
        throw new RuntimeException('Expected exactly one successful request and the correct number of remaining seats.');
    }
    printf("PASS: one successful request, %d confirmed seats, %d available.\n", $seatsPerRequest, $remaining);
} finally {
    if ($database->isTransactionActive()) {
        $database->rollBack();
    }
    foreach ($sockets as $socket) {
        fclose($socket);
    }
    $database->transactional(static function (Connection $database) use ($eventId): void {
        $database->fetchOne('SELECT event_id FROM event_inventory WHERE event_id = ? FOR UPDATE', [$eventId]);
        $database->delete('registrations', ['event_id' => $eventId]);
        $database->delete('event_inventory', ['event_id' => $eventId]);
    });
    $kernel->shutdown();
}
