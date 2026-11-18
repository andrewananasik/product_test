<?php

declare(strict_types=1);

namespace App\Content;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class EventContentSync
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private Connection $database,
        #[Autowire('%env(default::EVENTHUB_CONTENT_URL)%')]
        private ?string $url,
        #[Autowire('%env(default::EVENTHUB_CONTENT_TOKEN)%')]
        private ?string $token,
    ) {
    }

    public function sync(): void
    {
        if (!$this->url || !$this->token) {
            throw new \RuntimeException('Configure EVENTHUB_CONTENT_URL and EVENTHUB_CONTENT_TOKEN.');
        }

        $payload = $this->httpClient->request('GET', $this->url, [
            'auth_bearer' => $this->token,
            'headers' => ['Accept' => 'application/json'],
            'timeout' => 3,
            'max_duration' => 5,
            'max_redirects' => 0,
        ])->toArray();

        if (!\array_key_exists('events', $payload)) {
            $this->save($payload, $this->eventId($payload), managed: false);

            return;
        }
        if (!\is_array($payload['events']) || !array_is_list($payload['events'])) {
            throw new \UnexpectedValueException('Bitrix returned an invalid catalog.');
        }

        $events = [];
        foreach ($payload['events'] as $content) {
            if (!\is_array($content)) {
                throw new \UnexpectedValueException('Bitrix returned an invalid event.');
            }
            $eventId = $this->eventId($content);
            if (isset($events[$eventId])) {
                throw new \UnexpectedValueException('Bitrix returned duplicate event code '.$eventId.'.');
            }
            $events[$eventId] = $content;
        }
        ksort($events, \SORT_STRING);
        $this->database->transactional(function () use ($events): void {
            foreach ($events as $content) {
                $eventId = $content['eventId'];
                if (true === ($content['contentUnavailable'] ?? false)) {
                    $organizerId = $this->organizerId($content);
                    $this->database->executeStatement(<<<'SQL'
                        UPDATE event_inventory SET published = published AND ?, organizer_id = ?
                        WHERE event_id = ? AND (organizer_id IS DISTINCT FROM ? OR (published AND NOT ?))
                        SQL, [
                        $content['published'], $organizerId, $eventId, $organizerId, $content['published'],
                    ], [ParameterType::BOOLEAN, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN]);
                    continue;
                }
                $this->save($content, $eventId, managed: true);
            }

            // Retain registrations and payment history when an event disappears from the source.
            $eventIds = array_column($events, 'eventId');
            $this->database->executeStatement(<<<'SQL'
                UPDATE event_inventory SET published = FALSE
                WHERE bitrix_managed AND published AND (event_id IN (?)) IS NOT TRUE
                SQL, [$eventIds], [ArrayParameterType::STRING]);
        });
    }

    private function eventId(array $content): string
    {
        $eventId = $content['eventId'] ?? null;
        if (!\is_string($eventId) || !preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $eventId) || !\is_bool($content['published'] ?? null)) {
            throw new \UnexpectedValueException('Bitrix returned an invalid event identity or publication status.');
        }

        return $eventId;
    }

    private function save(array $content, string $eventId, bool $managed): void
    {
        $capacity = $content['capacity'] ?? null;
        $price = \array_key_exists('priceMinor', $content) ? $content['priceMinor'] : 0;
        $published = $content['published'];
        if (!\is_int($capacity) || $capacity < 0 || $capacity > 2147483647
            || !\is_int($price) || $price < 0 || $price > 2147483647) {
            throw new \UnexpectedValueException('Bitrix returned invalid event capacity or price.');
        }
        $organizerId = $this->organizerId($content);
        unset($content['eventId'], $content['capacity'], $content['published'], $content['organizerId']);

        // The upsert and registration writes take turns on the same inventory row.
        $this->database->executeStatement(<<<'SQL'
            INSERT INTO event_inventory (event_id, capacity, published, content, bitrix_managed, organizer_id)
            VALUES (?, ?, ?, CAST(? AS JSONB), ?, ?)
            ON CONFLICT (event_id) DO UPDATE
            SET capacity = EXCLUDED.capacity, published = EXCLUDED.published, content = EXCLUDED.content,
                bitrix_managed = event_inventory.bitrix_managed OR EXCLUDED.bitrix_managed, organizer_id = EXCLUDED.organizer_id
            WHERE (event_inventory.capacity, event_inventory.published, event_inventory.content, event_inventory.organizer_id)
                IS DISTINCT FROM (EXCLUDED.capacity, EXCLUDED.published, EXCLUDED.content, EXCLUDED.organizer_id)
                OR (EXCLUDED.bitrix_managed AND NOT event_inventory.bitrix_managed)
            SQL, [$eventId, $capacity, $published, json_encode($content, \JSON_THROW_ON_ERROR), $managed, $organizerId], [
            ParameterType::STRING, ParameterType::INTEGER, ParameterType::BOOLEAN, ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING,
        ]);
    }

    private function organizerId(array $content): ?string
    {
        $id = $content['organizerId'] ?? null;

        return \is_string($id) && preg_match('/\A[a-z][a-z0-9_-]{0,99}\z/', $id) ? $id : null;
    }
}
