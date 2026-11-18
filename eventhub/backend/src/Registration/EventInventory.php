<?php

declare(strict_types=1);

namespace App\Registration;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

final readonly class EventInventory
{
    public function __construct(private Connection $database, private ClockInterface $clock)
    {
    }

    public function lock(string $eventId): ?array
    {
        // Free bookings, paid holds, confirmations, cancellations and Bitrix updates serialize on this row.
        $event = $this->database->fetchAssociative(<<<'SQL'
            SELECT capacity, published::int AS published,
                content->>'startsAt' AS starts_at, content->>'registrationOpensAt' AS opens_at,
                COALESCE((content->>'priceMinor')::int, 0) AS price_minor
            FROM event_inventory WHERE event_id = ? FOR UPDATE
            SQL, [$eventId]);

        return false === $event ? null : $event;
    }

    public function occupied(string $eventId, \DateTimeImmutable $now, ?string $excludeBooking = null): int
    {
        return (int) $this->database->fetchOne(<<<'SQL'
            SELECT (SELECT COUNT(*) FROM registrations WHERE event_id = ? AND cancelled_at IS NULL)
                + (SELECT COUNT(*) FROM payment_bookings
                    WHERE event_id = ? AND status = 'pending' AND expires_at > ?
                    AND id IS DISTINCT FROM CAST(? AS uuid))
            SQL, [$eventId, $eventId, self::timestamp($now), $excludeBooking]);
    }

    public function registrationBlock(array $event): ?string
    {
        if (!(bool) $event['published']) {
            return 'event_unpublished';
        }

        return match ($this->schedule($event)['registrationPhase']) {
            'scheduled' => 'registration_not_open',
            'started' => 'event_started',
            'unavailable' => 'schedule_unavailable',
            'open' => null,
        };
    }

    /** @return array{registrationPhase: 'unavailable'|'scheduled'|'open'|'started', canCancel: bool} */
    public function schedule(array $event): array
    {
        $startsAt = $this->start($event);
        if (null === $startsAt) {
            return ['registrationPhase' => 'unavailable', 'canCancel' => false];
        }

        $now = $this->clock->now();
        if ($now >= $startsAt) {
            return ['registrationPhase' => 'started', 'canCancel' => false];
        }
        $opensAt = $this->parseContentDate($event['opens_at']);
        if (null !== $event['opens_at'] && (null === $opensAt || $opensAt >= $startsAt)) {
            return ['registrationPhase' => 'unavailable', 'canCancel' => true];
        }

        return [
            'registrationPhase' => null !== $opensAt && $now < $opensAt ? 'scheduled' : 'open',
            'canCancel' => true,
        ];
    }

    public function start(array $event): ?\DateTimeImmutable
    {
        return $this->parseContentDate($event['starts_at']);
    }

    public static function timestamp(\DateTimeImmutable $value): string
    {
        return $value->format('Y-m-d\TH:i:s.uP');
    }

    private function parseContentDate(?string $value): ?\DateTimeImmutable
    {
        if (null === $value || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:\d{2}|Z)\z/', $value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $value);

        return false !== $date && false === \DateTimeImmutable::getLastErrors() ? $date : null;
    }
}
