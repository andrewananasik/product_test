<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Content\EventContentSync;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class EventCatalogControllerTest extends WebTestCase
{
    public function testCatalogTracksPublicationAndLetsAnAttendeeReturnAfterCancellation(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $database = static::getContainer()->get(Connection::class);
        $database->beginTransaction();

        try {
            $prefix = 'catalog-test-'.bin2hex(random_bytes(8));
            $free = ['eventId' => $prefix.'-free', 'title' => 'Открытый воркшоп', 'capacity' => 1, 'published' => true, 'startsAt' => '2099-01-01T12:00:00+03:00'];
            $paid = [...$free, 'eventId' => $prefix.'-paid', 'title' => 'Платный воркшоп', 'priceMinor' => 150000, 'startsAt' => '2099-01-03T12:00:00+03:00'];
            $unpublished = [...$free, 'eventId' => $prefix.'-hidden', 'published' => false];
            $existing = array_map(static fn (string $id): array => [
                'eventId' => $id, 'published' => true, 'contentUnavailable' => true,
            ], $database->fetchFirstColumn('SELECT event_id FROM event_inventory WHERE bitrix_managed'));
            $http = new MockHttpClient([
                new JsonMockResponse(['events' => [...$existing, $paid, $free, $unpublished]]),
                new JsonMockResponse(['events' => [...$existing, $free, $unpublished]]),
            ]);
            $sync = new EventContentSync($http, $database, 'https://bitrix.test/content?catalog=1', 'test-token');
            $sync->sync();

            $client->request('GET', '/api/events');
            self::assertResponseIsSuccessful();
            $events = $this->fixtures($prefix, $client->getResponse()->getContent());
            self::assertSame([$free['eventId'], $paid['eventId']], array_column($events, 'eventId'));
            self::assertSame([0, 150000], array_column($events, 'priceMinor'));
            self::assertSame([1, 1], array_column($events, 'available'));

            $card = '/api/events/'.$free['eventId'];
            $alice = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice'];
            $client->request('POST', $card.'/registrations', server: $alice);
            self::assertResponseStatusCodeSame(201);
            $registration = json_decode($client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['registrationId'];
            $client->request('GET', '/api/events');
            self::assertSame([0, 1], array_column($this->fixtures($prefix, $client->getResponse()->getContent()), 'available'));
            $client->request('DELETE', $card.'/registrations/'.$registration, server: $alice);
            self::assertResponseStatusCodeSame(204);
            $client->request('GET', $card, server: $alice);
            self::assertResponseIsSuccessful();

            $sync->sync();
            $client->request('GET', '/api/events');
            $events = $this->fixtures($prefix, $client->getResponse()->getContent());
            self::assertSame([$free['eventId']], array_column($events, 'eventId'));
            self::assertSame([1], array_column($events, 'available'));
            $client->request('GET', '/api/events/'.$paid['eventId']);
            self::assertResponseStatusCodeSame(410);
        } finally {
            $database->rollBack();
        }
    }

    private function fixtures(string $prefix, string $response): array
    {
        $events = json_decode($response, true, flags: \JSON_THROW_ON_ERROR)['events'];

        return array_values(array_filter($events, static fn (array $event): bool => str_starts_with($event['eventId'], $prefix)));
    }
}
