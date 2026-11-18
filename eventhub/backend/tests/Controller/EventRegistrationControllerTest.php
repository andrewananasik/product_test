<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Content\EventContentSync;
use App\Registration\SendRegistrationConfirmation;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Messenger\Envelope;

final class EventRegistrationControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private string $eventId;
    private string $startsAt;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $eventId = 'registration-test-'.bin2hex(random_bytes(8));
        $this->startsAt = new \DateTimeImmutable('+1 day')->format(\DATE_ATOM);
        static::getContainer()->get(Connection::class)->insert('event_inventory', [
            'event_id' => $eventId,
            'capacity' => 1,
            'content' => json_encode(['startsAt' => $this->startsAt], \JSON_THROW_ON_ERROR),
        ]);
        $this->eventId = $eventId;
    }

    protected function tearDown(): void
    {
        if (isset($this->eventId)) {
            $database = static::getContainer()->get(Connection::class);
            $database->delete('registrations', ['event_id' => $this->eventId]);
            $database->delete('event_inventory', ['event_id' => $this->eventId]);
        }

        parent::tearDown();
    }

    public function testOneActiveRegistrationAndCancellationReopensTheSeat(): void
    {
        $event = '/api/events/'.$this->eventId;
        $alice = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice'];
        $bob = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-bob'];

        $this->assertAvailable($event, 1);

        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(201);
        $registrationId = json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['registrationId'];
        $registration = $event.'/registrations/'.$registrationId;
        $this->assertAvailable($event, 0);

        $this->client->request('GET', $event.'/registrations/current', server: $alice);
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(json_encode([
            'eventId' => $this->eventId,
            'capacity' => 1,
            'available' => 0,
            'registered' => 1,
            'registrationId' => $registrationId,
            'published' => true,
            'registrationPhase' => 'open',
            'canCancel' => true,
            'content' => ['startsAt' => $this->startsAt],
        ], \JSON_THROW_ON_ERROR), $this->client->getResponse()->getContent());

        $this->client->request('GET', $event.'/registrations/current', server: $bob);
        self::assertResponseIsSuccessful();
        self::assertNull(json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['registrationId']);

        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonStringEqualsJsonString('{"registrationId":"'.$registrationId.'"}', $this->client->getResponse()->getContent());

        $this->client->request('POST', $event.'/registrations', server: $bob);
        self::assertResponseStatusCodeSame(409);
        self::assertJsonStringEqualsJsonString('{"error":"sold_out"}', $this->client->getResponse()->getContent());

        $this->client->request('DELETE', $registration, server: $bob);
        self::assertResponseStatusCodeSame(404);
        $this->assertAvailable($event, 0);

        $this->client->request('DELETE', $registration, server: $alice);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('DELETE', $registration, server: $alice);
        self::assertResponseStatusCodeSame(204);
        $this->assertAvailable($event, 1);

        $this->client->request('POST', $event.'/registrations', server: $bob);
        self::assertResponseStatusCodeSame(201);
        $this->assertAvailable($event, 0);
    }

    public function testRegistrationRequiresAnAuthenticatedParticipant(): void
    {
        $this->client->request('POST', '/api/events/'.$this->eventId.'/registrations');

        self::assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/events/'.$this->eventId.'/registrations/current');
        self::assertResponseStatusCodeSame(401);
    }

    public function testBitrixUpdateChangesTitleAndCapacityWithoutReplacingRegistrations(): void
    {
        $event = '/api/events/'.$this->eventId;
        $alice = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice'];
        $bob = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-bob'];
        $original = ['eventId' => $this->eventId, 'title' => 'Дизайн в работе', 'capacity' => 1, 'published' => true, 'startsAt' => $this->startsAt];
        $updated = array_replace($original, ['title' => 'Новое название', 'capacity' => 2]);
        $http = new MockHttpClient([
            new JsonMockResponse($original),
            new JsonMockResponse($updated),
        ]);
        $sync = new EventContentSync($http, static::getContainer()->get(Connection::class), 'https://bitrix.test/content', 'test-token');
        $sync->sync();

        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(201);
        $registrationId = json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['registrationId'];
        $this->client->request('POST', $event.'/registrations', server: $bob);
        self::assertResponseStatusCodeSame(409);

        $sync->sync();
        $this->client->request('GET', $event.'/registrations/current', server: $alice);
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(json_encode([
            'eventId' => $this->eventId,
            'capacity' => 2,
            'available' => 1,
            'registered' => 1,
            'registrationId' => $registrationId,
            'published' => true,
            'registrationPhase' => 'open',
            'canCancel' => true,
            'content' => ['title' => 'Новое название', 'startsAt' => $this->startsAt],
        ], \JSON_THROW_ON_ERROR), $this->client->getResponse()->getContent());

        $this->client->request('POST', $event.'/registrations', server: $bob);
        self::assertResponseStatusCodeSame(201);
        $this->assertAvailable($event, 0);

        static::getContainer()->get(Connection::class)->update('event_inventory', ['capacity' => 1], ['event_id' => $this->eventId]);
        $this->client->request('GET', $event.'/registrations/current', server: $alice);
        self::assertResponseIsSuccessful();
        $snapshot = json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(2, $snapshot['registered']);
        self::assertSame(1, $snapshot['capacity']);
        self::assertSame(0, $snapshot['available']);
    }

    public function testUnpublishingKeepsTheOwnersAccessAndRepublishingRestoresGuestAccess(): void
    {
        $event = '/api/events/'.$this->eventId;
        $alice = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice'];
        $bob = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-bob'];
        $original = ['eventId' => $this->eventId, 'title' => 'Мероприятие для проверки', 'capacity' => 2, 'published' => true, 'startsAt' => $this->startsAt];
        $http = new MockHttpClient([
            new JsonMockResponse($original),
            new JsonMockResponse(array_replace($original, ['published' => false])),
            new JsonMockResponse($original),
        ]);
        $sync = new EventContentSync($http, static::getContainer()->get(Connection::class), 'https://bitrix.test/content', 'test-token');
        $sync->sync();

        $this->client->request('GET', $event);
        self::assertResponseIsSuccessful();
        self::assertNull($this->payload()['registrationId']);
        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(201);
        $registrationId = $this->payload()['registrationId'];

        $sync->sync();
        foreach ([[], $bob] as $viewer) {
            $this->client->request('GET', $event, server: $viewer);
            self::assertResponseStatusCodeSame(410);
            self::assertSame(['error' => 'event_unpublished'], $this->payload());
            self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        }
        $this->client->request('GET', $event.'/availability');
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', $event.'/registrations/current', server: $bob);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('POST', $event.'/registrations', server: $bob);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', '/api/me/registrations');
        self::assertResponseStatusCodeSame(401);
        $this->client->request('GET', '/api/me/registrations', server: $bob);
        self::assertResponseIsSuccessful();
        self::assertSame([], array_values(array_filter($this->payload()['registrations'], fn (array $item): bool => $item['eventId'] === $this->eventId)));

        $this->client->request('GET', '/api/me/registrations', server: $alice);
        self::assertResponseIsSuccessful();
        $records = array_values(array_filter($this->payload()['registrations'], fn (array $item): bool => $item['eventId'] === $this->eventId));
        self::assertCount(1, $records);
        self::assertSame($registrationId, $records[0]['registrationId']);
        self::assertFalse($records[0]['published']);
        self::assertSame($original['title'], $records[0]['content']['title']);
        $this->client->request('GET', $event, server: $alice);
        self::assertResponseIsSuccessful();
        self::assertSame($registrationId, $this->payload()['registrationId']);
        self::assertFalse($this->payload()['published']);
        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($registrationId, $this->payload()['registrationId']);

        $sync->sync();
        $this->client->request('GET', $event);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->payload()['published']);
        self::assertSame(1, $this->payload()['registered']);
        self::assertNull($this->payload()['registrationId']);
        $this->client->request('GET', $event, server: $alice);
        self::assertSame($registrationId, $this->payload()['registrationId']);
    }

    public function testCancelledRegistrationDoesNotGrantAccessToUnpublishedEvent(): void
    {
        $event = '/api/events/'.$this->eventId;
        $alice = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice'];
        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(201);
        $registrationId = $this->payload()['registrationId'];
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE event_inventory SET published = FALSE WHERE event_id = ?', [$this->eventId]);

        $this->client->request('DELETE', $event.'/registrations/'.$registrationId, server: $alice);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', $event, server: $alice);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', '/api/me/registrations', server: $alice);
        self::assertResponseIsSuccessful();
        self::assertSame([], array_values(array_filter($this->payload()['registrations'], fn (array $item): bool => $item['eventId'] === $this->eventId)));
    }

    public function testMissingEventRemainsNotFound(): void
    {
        $this->client->request('GET', '/api/events/missing-'.$this->eventId);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'event_not_found'], $this->payload());
    }

    public function testGroupCapacityFailureDoesNotBookAnySeat(): void
    {
        $event = '/api/events/'.$this->eventId;
        $this->submitGroup(['one@example.test', 'two@example.test']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'insufficient_places', 'available' => 1], $this->payload());
        self::assertSame([], static::getContainer()->get('messenger.transport.registration_mail')->getSent());
        $this->assertAvailable($event, 1);
        self::assertSame([], $this->ownSeats('alice'));
    }

    public function testGroupEmailsAreNormalizedAndOnlyTheAuthorOrAttendeeCanCancelASeat(): void
    {
        $event = '/api/events/'.$this->eventId;
        static::getContainer()->get(Connection::class)->update('event_inventory', ['capacity' => 4], ['event_id' => $this->eventId]);
        $this->submitGroup([' DEMO-BOB@eventhub.test ', 'colleague@example.test', 'Third@example.test', 'fourth@example.test']);
        self::assertResponseStatusCodeSame(201);
        $application = $this->payload();
        self::assertCount(4, $application['registrationIds']);
        $queued = static::getContainer()->get('messenger.transport.registration_mail')->getSent();
        self::assertSame($application['registrationIds'], array_map(
            static fn (Envelope $envelope): string => $envelope->getMessage()->registrationId,
            $queued,
        ));
        foreach ($queued as $envelope) {
            self::assertInstanceOf(SendRegistrationConfirmation::class, $envelope->getMessage());
        }
        $this->assertAvailable($event, 0);

        $authorSeats = $this->ownSeats('alice');
        self::assertCount(4, $authorSeats);
        self::assertSame([$application['applicationId']], array_values(array_unique(array_column($authorSeats, 'applicationId'))));
        $bobSeats = $this->ownSeats('bob');
        self::assertCount(1, $bobSeats);
        self::assertSame('demo-bob@eventhub.test', $bobSeats[0]['email']);
        self::assertTrue($bobSeats[0]['isOwnSeat']);
        $bob = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-bob'];
        $alice = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice'];

        $this->client->request('POST', $event.'/registrations', server: $bob);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($bobSeats[0]['registrationId'], $this->payload()['registrationId']);

        $colleague = $event.'/registrations/'.$application['registrationIds'][1];
        $this->client->request('DELETE', $colleague, server: $bob);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('DELETE', $colleague, server: $alice);
        self::assertResponseStatusCodeSame(204);
        $this->assertAvailable($event, 1);
        $this->submitGroup(['DEMO-BOB@EVENTHUB.TEST', 'new@example.test']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'email_already_registered'], $this->payload());
        $this->assertAvailable($event, 1);

        // The author and the attendee can still view this event when it is unpublished.
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE event_inventory SET published = FALSE WHERE event_id = ?', [$this->eventId]);
        $this->client->request('GET', $event, server: $alice);
        self::assertResponseIsSuccessful();
        self::assertNull($this->payload()['registrationId']);
        $this->client->request('GET', $event, server: $bob);
        self::assertResponseIsSuccessful();
        self::assertSame($bobSeats[0]['registrationId'], $this->payload()['registrationId']);
        $this->client->request('GET', $event);
        self::assertResponseStatusCodeSame(410);

        $this->client->request('DELETE', $event.'/registrations/'.$bobSeats[0]['registrationId'], server: $bob);
        self::assertResponseStatusCodeSame(204);
        self::assertCount(2, $this->ownSeats('alice'));
        self::assertSame([], $this->ownSeats('bob'));
    }

    public function testGroupRejectsDuplicateAndInvalidEmailLists(): void
    {
        $this->submitGroup(['someone@example.test', ' SOMEONE@EXAMPLE.TEST ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['error' => 'duplicate_email'], $this->payload());
        foreach ([[], [null], ['invalid'], ['a' => 'a@example.test'], array_fill(0, 5, 'valid@example.test')] as $emails) {
            $this->submitGroup($emails);
            self::assertResponseStatusCodeSame(422);
        }
        $this->assertAvailable('/api/events/'.$this->eventId, 1);
    }

    private function submitGroup(array $emails): void
    {
        $this->client->jsonRequest('POST', '/api/events/'.$this->eventId.'/registrations/group', ['emails' => $emails], [
            'HTTP_AUTHORIZATION' => 'Bearer local-demo-alice',
        ]);
    }

    private function ownSeats(string $viewer): array
    {
        $this->client->request('GET', '/api/me/registrations', server: ['HTTP_AUTHORIZATION' => 'Bearer local-demo-'.$viewer]);
        self::assertResponseIsSuccessful();

        return array_values(array_filter($this->payload()['registrations'], fn (array $item): bool => $item['eventId'] === $this->eventId));
    }

    public function testRegistrationOpensAndCancellationClosesAtTheSyncedInstants(): void
    {
        $this->client->disableReboot();
        $clock = new MockClock('2026-12-01T06:59:59+00:00');
        static::getContainer()->set('clock', $clock);
        $event = '/api/events/'.$this->eventId;
        $alice = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-alice'];
        $bob = ['HTTP_AUTHORIZATION' => 'Bearer local-demo-bob'];
        $http = new MockHttpClient(new JsonMockResponse([
            'eventId' => $this->eventId,
            'capacity' => 2,
            'published' => true,
            'registrationOpensAt' => '2026-12-01T10:00:00+03:00',
            'startsAt' => '2026-12-01T18:00:00+03:00',
        ]));
        new EventContentSync($http, static::getContainer()->get(Connection::class), 'https://bitrix.test/content', 'test-token')->sync();

        $this->client->request('GET', $event);
        self::assertSame('scheduled', $this->payload()['registrationPhase']);
        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'registration_not_open'], $this->payload());
        $this->assertAvailable($event, 2);

        $clock->sleep(1);
        $this->client->request('GET', $event);
        self::assertSame('open', $this->payload()['registrationPhase']);
        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(201);
        $aliceRegistration = $event.'/registrations/'.$this->payload()['registrationId'];
        $this->client->request('POST', $event.'/registrations', server: $bob);
        self::assertResponseStatusCodeSame(201);
        $bobRegistration = $event.'/registrations/'.$this->payload()['registrationId'];
        $this->assertAvailable($event, 0);

        $clock->modify('+7 hours 59 minutes 59 seconds');
        $this->client->request('DELETE', $aliceRegistration, server: $alice);
        self::assertResponseStatusCodeSame(204);
        $this->assertAvailable($event, 1);

        $clock->sleep(1);
        $this->client->request('GET', $event, server: $bob);
        self::assertSame('started', $this->payload()['registrationPhase']);
        self::assertFalse($this->payload()['canCancel']);
        $this->client->request('DELETE', $bobRegistration, server: $bob);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'event_started'], $this->payload());
        $this->client->request('POST', $event.'/registrations', server: $alice);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'event_started'], $this->payload());
        $this->client->request('DELETE', $aliceRegistration, server: $alice);
        self::assertResponseStatusCodeSame(204);
        $this->assertAvailable($event, 1);
    }

    private function payload(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function assertAvailable(string $event, int $expected): void
    {
        $this->client->request('GET', $event.'/availability');
        self::assertResponseIsSuccessful();
        $payload = json_decode($this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($expected, $payload['available']);
    }
}
