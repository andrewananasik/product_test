<?php

declare(strict_types=1);

namespace App\Registration;

use App\Payment\PaymentBookings;
use App\Security\DemoAccessTokenHandler;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class EventRegistrations
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private MessageBusInterface $messages,
        private EventInventory $events,
        private PaymentBookings $payments,
    ) {
    }

    /** @return array{eventId: string, capacity: int, available: int, registered: int}|array{error: string}|null */
    public function availability(string $eventId): ?array
    {
        $snapshot = $this->inventory($eventId, null);
        if (null !== $snapshot) {
            unset($snapshot['registrationId']);
        }

        return $snapshot;
    }

    /** @return array{eventId: string, capacity: int, available: int, registered: int, registrationId: string|null, published?: bool, registrationPhase?: string, canCancel?: bool, content?: array}|array{error: string}|null */
    public function inventory(string $eventId, ?string $participantId, bool $includeContent = false): ?array
    {
        $contentColumns = $includeContent
            ? ", event.content::text AS content, event.content->>'startsAt' AS starts_at, event.content->>'registrationOpensAt' AS opens_at"
            : '';
        $asOf = $this->clock->now();
        $timestamp = EventInventory::timestamp($asOf);
        $paymentColumn = '';
        $parameters = [$timestamp, null === $participantId ? null : DemoAccessTokenHandler::emailFor($participantId), $participantId];
        if ($includeContent && null !== $participantId) {
            $paymentColumn = <<<'SQL'
                , (SELECT row_to_json(booking)::text FROM payment_bookings AS booking
                    WHERE booking.event_id = event.event_id AND booking.participant_id = ?
                    ORDER BY (status = 'confirmed') DESC, (status = 'pending' AND expires_at > ?) DESC, created_at DESC, id DESC
                    LIMIT 1) AS payment_booking
                SQL;
            array_push($parameters, $participantId, $timestamp);
        }
        $parameters[] = $eventId;
        $inventory = $this->database->fetchAssociative(<<<SQL
            SELECT event.capacity, event.published::int AS published,
                COUNT(registration.id) AS registered,
                GREATEST(0, event.capacity - COUNT(registration.id) - (
                    SELECT COUNT(*) FROM payment_bookings AS hold
                    WHERE hold.event_id = event.event_id AND hold.status = 'pending' AND hold.expires_at > ?
                )) AS available,
                MAX(registration.id::text) FILTER (WHERE registration.participant_email = ?) AS registration_id,
                BOOL_OR(registration.booked_by_id = ?)::int AS is_author
                $contentColumns
                $paymentColumn
            FROM event_inventory AS event
            LEFT JOIN registrations AS registration
                ON registration.event_id = event.event_id AND registration.cancelled_at IS NULL
            WHERE event.event_id = ?
            GROUP BY event.event_id
            SQL, $parameters);

        if (false === $inventory) {
            return null;
        }
        if (!(bool) $inventory['published'] && null === $inventory['registration_id'] && !(bool) $inventory['is_author']) {
            return ['error' => 'event_unpublished'];
        }

        $snapshot = [
            'eventId' => $eventId,
            'capacity' => (int) $inventory['capacity'],
            'available' => (int) $inventory['available'],
            'registered' => (int) $inventory['registered'],
            'registrationId' => $inventory['registration_id'],
        ];
        if ($includeContent) {
            $snapshot['published'] = (bool) $inventory['published'];
            $snapshot += $this->events->schedule($inventory);
        }
        if (isset($inventory['payment_booking'])) {
            $snapshot['paymentBooking'] = $this->payments->view(json_decode($inventory['payment_booking'], true, flags: \JSON_THROW_ON_ERROR), $asOf);
        }
        if (isset($inventory['content'])) {
            $snapshot['content'] = json_decode($inventory['content'], true, flags: \JSON_THROW_ON_ERROR);
        }

        return $snapshot;
    }

    /**
     * @return array{status: 'created'|'existing', registrationId: string}|array{status: string}
     */
    public function register(string $eventId, string $participantId): array
    {
        $result = $this->reserve($eventId, $participantId, [DemoAccessTokenHandler::emailFor($participantId)], selfBooking: true);
        if ('created' === $result['status']) {
            return ['status' => 'created', 'registrationId' => $result['registrationIds'][0]];
        }

        return $result;
    }

    /** @param list<string> $submittedEmails */
    public function registerGroup(string $eventId, string $authorId, array $submittedEmails): array
    {
        $emails = array_map(static fn (string $email): string => strtolower(trim($email)), $submittedEmails);
        if (\count($emails) !== \count(array_unique($emails))) {
            return ['status' => 'duplicate_email'];
        }

        return $this->reserve($eventId, $authorId, $emails);
    }

    /** @param non-empty-list<string> $emails */
    private function reserve(string $eventId, string $authorId, array $emails, bool $selfBooking = false): array
    {
        return $this->database->transactional(function (Connection $database) use ($eventId, $authorId, $emails, $selfBooking): array {
            $event = $this->events->lock($eventId);
            if (null === $event) {
                return ['status' => 'event_not_found'];
            }

            if ($selfBooking) {
                $existingId = $database->fetchOne(<<<'SQL'
                    SELECT id FROM registrations
                    WHERE event_id = ? AND participant_email = ? AND cancelled_at IS NULL
                    SQL, [$eventId, $emails[0]]);
                if (false !== $existingId) {
                    return ['status' => 'existing', 'registrationId' => $existingId];
                }
            }
            $blocked = $this->events->registrationBlock($event);
            if (null !== $blocked) {
                return ['status' => $blocked];
            }
            if ((int) $event['price_minor'] > 0) {
                return ['status' => 'payment_required'];
            }
            if (!$selfBooking && false !== $database->fetchOne(<<<'SQL'
                SELECT 1 FROM registrations
                WHERE event_id = ? AND participant_email IN (?) AND cancelled_at IS NULL
                LIMIT 1
                SQL, [$eventId, $emails], [ParameterType::STRING, ArrayParameterType::STRING])) {
                return ['status' => 'email_already_registered'];
            }

            $now = $this->clock->now();
            if (false !== $database->fetchOne(<<<'SQL'
                SELECT 1 FROM payment_bookings
                WHERE event_id = ? AND participant_email IN (?) AND status = 'pending' AND expires_at > ?
                LIMIT 1
                SQL, [$eventId, $emails, EventInventory::timestamp($now)], [ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING])) {
                return ['status' => 'email_has_payment_hold'];
            }

            $occupied = $this->events->occupied($eventId, $now);
            $available = max(0, (int) $event['capacity'] - $occupied);
            if (\count($emails) > $available) {
                return ['status' => 'sold_out', 'available' => $available];
            }

            $applicationId = $database->fetchOne('SELECT gen_random_uuid()');
            $registrationIds = [];
            foreach ($emails as $email) {
                $registrationId = $database->fetchOne(<<<'SQL'
                    INSERT INTO registrations (event_id, booked_by_id, participant_email, application_id)
                    VALUES (?, ?, ?, ?) RETURNING id
                    SQL, [$eventId, $authorId, $email, $applicationId]);
                $registrationIds[] = $registrationId;
                if (!$selfBooking) {
                    $this->messages->dispatch(new SendRegistrationConfirmation($registrationId));
                }
            }

            return ['status' => 'created', 'applicationId' => $applicationId, 'registrationIds' => $registrationIds];
        });
    }

    public function forParticipant(string $participantId): array
    {
        $email = DemoAccessTokenHandler::emailFor($participantId);
        $rows = $this->database->fetchAllAssociative(<<<'SQL'
            SELECT registration.id, registration.application_id, registration.participant_email,
                event.event_id, event.published::int AS published, event.content::text AS content,
                event.content->>'startsAt' AS starts_at, event.content->>'registrationOpensAt' AS opens_at,
                payment.status AS payment_status
            FROM registrations AS registration
            JOIN event_inventory AS event ON event.event_id = registration.event_id
            LEFT JOIN payment_bookings AS payment ON payment.registration_id = registration.id
            WHERE (registration.booked_by_id = ? OR registration.participant_email = ?) AND registration.cancelled_at IS NULL
            ORDER BY registration.created_at DESC, registration.id
            SQL, [$participantId, $email]);

        return array_map(fn (array $row): array => [
            'registrationId' => $row['id'],
            'applicationId' => $row['application_id'],
            'email' => $row['participant_email'],
            'isOwnSeat' => $row['participant_email'] === $email,
            'canCancel' => $this->events->schedule($row)['canCancel'],
            'refundOnCancellation' => 'confirmed' === $row['payment_status'] ? $this->payments->canRefundCancellation($row) : null,
            'eventId' => $row['event_id'],
            'published' => (bool) $row['published'],
            'content' => null === $row['content'] ? null : json_decode($row['content'], true, flags: \JSON_THROW_ON_ERROR),
        ], $rows);
    }

    /** @return 'cancelled'|'registration_not_found'|'event_started'|'schedule_unavailable' */
    public function cancel(string $eventId, string $registrationId, string $participantId): string
    {
        return $this->database->transactional(function (Connection $database) use ($eventId, $registrationId, $participantId): string {
            $event = $this->events->lock($eventId);
            if (null === $event) {
                return 'registration_not_found';
            }

            $cancelledAt = $database->fetchOne(<<<'SQL'
                SELECT cancelled_at FROM registrations
                WHERE event_id = ? AND id = ? AND (booked_by_id = ? OR participant_email = ?)
                SQL, [$eventId, $registrationId, $participantId, DemoAccessTokenHandler::emailFor($participantId)]);
            if (false === $cancelledAt) {
                return 'registration_not_found';
            }
            if (null !== $cancelledAt) {
                return 'cancelled';
            }

            $schedule = $this->events->schedule($event);
            if (!$schedule['canCancel']) {
                return 'started' === $schedule['registrationPhase'] ? 'event_started' : 'schedule_unavailable';
            }

            $database->executeStatement('UPDATE registrations SET cancelled_at = clock_timestamp() WHERE id = ?', [$registrationId]);
            $this->payments->registrationCancelled($registrationId, $event);

            return 'cancelled';
        });
    }
}
