<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Content\EventContentSync;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class StaffRosterControllerTest extends WebTestCase
{
    private const array ORGANIZER = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-staff-organizer-design'];
    private const array OTHER_ORGANIZER = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-staff-organizer-workshops'];
    private const array ADMIN = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-staff-admin'];

    public function testRoleScopeAndExportOfFifteenThousandActiveRegistrations(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $database = static::getContainer()->get(Connection::class);
        $database->beginTransaction();

        try {
            $prefix = 'staff-test-'.bin2hex(random_bytes(6));
            $own = $prefix.'-own';
            $other = $prefix.'-other';
            $unassigned = $prefix.'-unassigned';
            $event = [
                'eventId' => $own,
                'title' => 'Тестовая конференция',
                'capacity' => 15000,
                'startsAt' => '2099-01-01T12:00:00+03:00',
                'published' => true,
                'organizerId' => 'organizer-design',
            ];
            $sync = new EventContentSync(new MockHttpClient([
                new JsonMockResponse($event),
                new JsonMockResponse(array_replace($event, ['eventId' => $other, 'organizerId' => 'organizer-workshops', 'published' => false])),
                new JsonMockResponse(array_replace($event, ['eventId' => $unassigned, 'organizerId' => null])),
                new JsonMockResponse(array_replace($event, ['capacity' => 14998])),
                new JsonMockResponse(array_replace($event, ['organizerId' => 'organizer-workshops'])),
            ]), $database, 'https://bitrix.test/content', 'test-token');
            $sync->sync();
            $sync->sync();
            $sync->sync();
            $database->executeStatement(<<<'SQL'
                INSERT INTO registrations (event_id, booked_by_id, participant_email, created_at, cancelled_at)
                SELECT ?, 'demo-alice',
                    CASE row_number WHEN 15000 THEN '+participant@example.test'
                        WHEN 15001 THEN 'cancelled@example.test'
                        ELSE format('seat-%s@example.test', row_number) END,
                    TIMESTAMPTZ '2098-01-01T00:00:00Z' + row_number * INTERVAL '1 second',
                    CASE row_number WHEN 15001 THEN CURRENT_TIMESTAMP END
                FROM generate_series(1, 15001) AS row_number
                SQL, [$own]);
            $sync->sync();

            $root = '/api/staff/events';
            $participants = $root.'/'.$own.'/participants';
            $csv = $participants.'.csv';
            foreach ([$root, $participants, $csv] as $path) {
                $client->request('GET', $path);
                self::assertResponseStatusCodeSame(401);
                $client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice']);
                self::assertResponseStatusCodeSame(401);
            }
            $client->request('GET', '/api/staff/session', server: self::ADMIN);
            self::assertSame('admin', self::payload($client)['role']);
            $client->request('GET', $root, server: self::ORGANIZER);
            self::assertResponseIsSuccessful();
            self::assertSame([$own], self::fixtureIds($client, $prefix));
            $client->request('GET', $root, server: self::OTHER_ORGANIZER);
            self::assertSame([$other], self::fixtureIds($client, $prefix));
            $client->request('GET', $root, server: self::ADMIN);
            self::assertSame([$other, $own, $unassigned], self::fixtureIds($client, $prefix));

            foreach ([$other, $unassigned] as $eventId) {
                foreach (['participants', 'participants.csv'] as $extension) {
                    $client->request('GET', $root.'/'.$eventId.'/'.$extension, server: self::ORGANIZER);
                    self::assertResponseStatusCodeSame(404);
                }
            }

            $client->request('GET', $participants.'?page=300', server: self::ORGANIZER);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('cache-control', 'no-store, private');
            $page = self::payload($client);
            self::assertSame(15000, $page['event']['registered']);
            self::assertSame(14998, $page['event']['capacity']);
            self::assertSame(2, $page['event']['overCapacityBy']);
            self::assertArrayNotHasKey('organizerId', $page['event']);
            self::assertSame(300, $page['page']);
            self::assertSame(300, $page['pageCount']);
            self::assertCount(50, $page['participants']);
            self::assertSame('+participant@example.test', $page['participants'][49]['email']);

            $client->request('GET', $csv, server: self::ORGANIZER);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('cache-control', 'no-store, private');
            self::assertResponseHeaderSame('content-disposition', 'attachment; filename='.$own.'-participants.csv');
            $body = $client->getInternalResponse()->getContent();
            self::assertStringStartsWith("\xEF\xBB\xBFEmail;", $body);
            self::assertStringContainsString("'+participant@example.test;", $body);
            self::assertStringNotContainsString('cancelled@example.test', $body);
            self::assertSame(15001, substr_count($body, "\r\n"));
            $firstRow = explode("\r\n", $body, 3)[1];
            self::assertSame(['seat-1@example.test', '2098-01-01T00:00:01+00:00'], str_getcsv($firstRow, ';', escape: ''));

            $client->request('GET', $root.'/'.$other.'/participants.csv', server: self::ADMIN);
            self::assertResponseIsSuccessful();
            self::assertSame(1, substr_count($client->getInternalResponse()->getContent(), "\r\n"));

            $sync->sync();
            $client->request('GET', $csv, server: self::ORGANIZER);
            self::assertResponseStatusCodeSame(404);
            $client->request('GET', $participants, server: self::OTHER_ORGANIZER);
            self::assertResponseIsSuccessful();
            self::assertSame(0, self::payload($client)['event']['overCapacityBy']);
        } finally {
            $database->rollBack();
        }
    }

    private static function payload(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private static function fixtureIds(KernelBrowser $client, string $prefix): array
    {
        return array_values(array_filter(array_column(self::payload($client)['events'], 'eventId'),
            static fn (string $id): bool => str_starts_with($id, $prefix)));
    }
}
