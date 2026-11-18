<?php

declare(strict_types=1);

namespace App\Content;

use App\Registration\EventInventory;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final readonly class EventCatalog
{
    public function __construct(private Connection $database, private EventInventory $inventory, private ClockInterface $clock)
    {
    }

    public function published(): array
    {
        $now = $this->clock->now();
        $rows = $this->database->fetchAllAssociative(<<<'SQL'
            SELECT event.event_id, event.content->>'title' AS title, event.content->>'topic' AS topic,
                event.content->>'startsAt' AS starts_at, event.content->>'registrationOpensAt' AS opens_at,
                event.content->>'timeZone' AS time_zone, event.content->>'priceMinor' AS price_minor,
                event.content->'venue'->>'name' AS venue_name, event.content->'venue'->>'city' AS city,
                GREATEST(0, event.capacity - (
                    SELECT COUNT(*) FROM registrations WHERE event_id = event.event_id AND cancelled_at IS NULL
                ) - (
                    SELECT COUNT(*) FROM payment_bookings
                    WHERE event_id = event.event_id AND status = 'pending' AND expires_at > ?
                )) AS available
            FROM event_inventory AS event
            WHERE event.published AND NULLIF(event.content->>'title', '') IS NOT NULL
            SQL, [EventInventory::timestamp($now)]);

        $catalog = [];
        foreach ($rows as $row) {
            $start = $this->inventory->start($row);
            if (null === $start) {
                continue;
            }

            $catalog[] = [
                'sort' => [$start < $now, $start < $now ? -$start->getTimestamp() : $start->getTimestamp(), $row['event_id']],
                'event' => [
                    'eventId' => $row['event_id'],
                    'title' => $row['title'],
                    'topic' => $row['topic'] ?? '',
                    'startsAt' => $row['starts_at'],
                    'timeZone' => $row['time_zone'] ?? $start->getTimezone()->getName(),
                    'city' => $row['city'] ?? '',
                    'venueName' => $row['venue_name'] ?? '',
                    'priceMinor' => (int) $row['price_minor'],
                    'available' => (int) $row['available'],
                    'registrationPhase' => $this->inventory->schedule($row)['registrationPhase'],
                ],
            ];
        }
        usort($catalog, static fn (array $first, array $second): int => $first['sort'] <=> $second['sort']);

        return array_column($catalog, 'event');
    }
}
