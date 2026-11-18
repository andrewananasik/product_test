<?php

declare(strict_types=1);

namespace App\Registration;

use Doctrine\DBAL\Connection;

final readonly class StaffRoster
{
    public const int PAGE_SIZE = 50;

    private const string EVENT_COLUMNS = <<<'SQL'
        event.event_id, event.content->>'title' AS title, event.content->>'startsAt' AS starts_at,
        event.content->>'timeZone' AS time_zone, event.capacity, event.published::int AS published,
        (SELECT COUNT(*) FROM registrations
            WHERE event_id = event.event_id AND cancelled_at IS NULL) AS registered
        SQL;

    private const string SCOPE = '(CAST(? AS varchar) IS NULL OR event.organizer_id = ?)';

    private const string ACTIVE_ROSTER = <<<'SQL'
        SELECT seat.participant_email, seat.created_at
        FROM registrations AS seat
        JOIN event_inventory AS event USING (event_id)
        WHERE seat.event_id = ? AND seat.cancelled_at IS NULL
        SQL;

    public function __construct(private Connection $database)
    {
    }

    public function events(?string $owner): array
    {
        $rows = $this->database->fetchAllAssociative(
            'SELECT '.self::EVENT_COLUMNS.' FROM event_inventory AS event WHERE '.self::SCOPE
            .' ORDER BY starts_at DESC NULLS LAST, event.event_id',
            [$owner, $owner],
        );

        return array_map(self::eventData(...), $rows);
    }

    public function page(string $eventId, ?string $owner, int $page): ?array
    {
        $event = $this->findEvent($eventId, $owner);
        if (null === $event) {
            return null;
        }

        $pageCount = max(1, (int) ceil($event['registered'] / self::PAGE_SIZE));
        $page = min($page, $pageCount);
        $rows = $this->database->fetchAllAssociative(
            self::ACTIVE_ROSTER.' AND '.self::SCOPE.' ORDER BY seat.created_at, seat.id LIMIT '.self::PAGE_SIZE.' OFFSET ?',
            [$eventId, $owner, $owner, ($page - 1) * self::PAGE_SIZE],
        );

        return [
            'event' => $event,
            'participants' => array_map(static fn (array $row): array => [
                'email' => $row['participant_email'],
                'registeredAt' => (new \DateTimeImmutable($row['created_at']))->format(\DATE_ATOM),
            ], $rows),
            'page' => $page,
            'pageCount' => $pageCount,
        ];
    }

    /** @return resource|null */
    public function csv(string $eventId, ?string $owner)
    {
        return $this->database->transactional(function () use ($eventId, $owner) {
            if (null === $this->findEvent($eventId, $owner)) {
                return null;
            }

            // Spool larger exports to disk and finish the database read before sending HTTP headers.
            $file = fopen('php://temp/maxmemory:262144', 'w+b');
            if (false === $file) {
                throw new \RuntimeException('Could not open the participant export.');
            }

            try {
                if (3 !== fwrite($file, "\xEF\xBB\xBF")
                    || false === fputcsv($file, ['Email', 'Дата записи (ISO 8601)'], ';', escape: '', eol: "\r\n")) {
                    throw new \RuntimeException('Could not write the participant export header.');
                }
                $this->database->executeStatement(
                    'DECLARE staff_roster NO SCROLL CURSOR FOR '.self::ACTIVE_ROSTER.' AND '.self::SCOPE.' ORDER BY seat.created_at, seat.id',
                    [$eventId, $owner, $owner],
                );
                while ($rows = $this->database->fetchAllAssociative('FETCH FORWARD 500 FROM staff_roster')) {
                    foreach ($rows as $row) {
                        $email = $row['participant_email'];
                        if (preg_match('/\A(?:[\t\r\n]|[\s\p{Cf}]*[=+@-])/u', $email)) {
                            $email = "'".$email;
                        }
                        if (false === fputcsv($file, [
                            $email, (new \DateTimeImmutable($row['created_at']))->format(\DATE_ATOM),
                        ], ';', escape: '', eol: "\r\n")) {
                            throw new \RuntimeException('Could not write the participant export.');
                        }
                    }
                }
                $this->database->executeStatement('CLOSE staff_roster');
                rewind($file);

                return $file;
            } catch (\Throwable $error) {
                fclose($file);
                throw $error;
            }
        });
    }

    private function findEvent(string $eventId, ?string $owner): ?array
    {
        $row = $this->database->fetchAssociative(
            'SELECT '.self::EVENT_COLUMNS.' FROM event_inventory AS event WHERE event.event_id = ? AND '.self::SCOPE,
            [$eventId, $owner, $owner],
        );

        return false === $row ? null : self::eventData($row);
    }

    private static function eventData(array $row): array
    {
        $capacity = (int) $row['capacity'];
        $registered = (int) $row['registered'];

        return [
            'eventId' => $row['event_id'],
            'title' => $row['title'] ?: $row['event_id'],
            'startsAt' => $row['starts_at'],
            'timeZone' => $row['time_zone'],
            'published' => (bool) $row['published'],
            'capacity' => $capacity,
            'registered' => $registered,
            'overCapacityBy' => max(0, $registered - $capacity),
        ];
    }
}
