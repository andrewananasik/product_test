<?php

declare(strict_types=1);

namespace App\Payment;

use App\Registration\EventInventory;
use App\Registration\SendRegistrationConfirmation;
use App\Security\DemoAccessTokenHandler;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

final readonly class PaymentBookings
{
    public function __construct(
        private Connection $database,
        private EventInventory $inventory,
        private ClockInterface $clock,
        private GatewayClient $gateway,
        private MessageBusInterface $messages,
        private LoggerInterface $logger,
    ) {
    }

    public function checkout(string $eventId, string $participant): array
    {
        $result = $this->reserve($eventId, $participant);
        if (isset($result['error'])) {
            return $result;
        }
        $booking = $result['booking'];
        $paymentId = $booking['gateway_payment_id'];
        if (null === $paymentId) {
            // The hold is committed before calling the gateway. Retries reuse its idempotency key.
            try {
                $paymentId = $this->gateway->create($booking);
            } catch (ExceptionInterface|\UnexpectedValueException $error) {
                $this->logger->warning('Could not obtain checkout for booking {booking}.', ['booking' => $booking['id'], 'exception' => $error]);

                return ['error' => 'gateway_unavailable'];
            }
            $this->database->executeStatement(<<<'SQL'
                UPDATE payment_bookings SET gateway_payment_id = ? WHERE id = ? AND gateway_payment_id IS NULL
                SQL, [$paymentId, $booking['id']]);
        }

        $current = $this->database->fetchAssociative('SELECT * FROM payment_bookings WHERE id = ?', [$booking['id']]);
        if (false === $current) {
            return ['error' => 'hold_inactive'];
        }
        $paymentBooking = $this->view($current, $this->clock->now());
        if ('pending' !== $paymentBooking['status']) {
            return ['error' => 'hold_inactive'];
        }

        return ['paymentBooking' => $paymentBooking, 'created' => $result['created']];
    }

    public function canRefundCancellation(array $event): bool
    {
        $start = $this->inventory->start($event);

        return null !== $start && $this->clock->now() <= $start->sub(new \DateInterval('PT24H'));
    }

    public function cancelHold(string $eventId, string $participant, string $id): ?string
    {
        return $this->database->transactional(function () use ($eventId, $participant, $id): ?string {
            if (null === $this->inventory->lock($eventId)) {
                return 'hold_not_found';
            }
            $status = $this->database->fetchOne(
                'SELECT status FROM payment_bookings WHERE id = ? AND event_id = ? AND participant_id = ?',
                [$id, $eventId, $participant],
            );

            if (false === $status) {
                return 'hold_not_found';
            }
            if ('confirmed' === $status) {
                return 'already_paid';
            }
            if ('pending' === $status) {
                $this->database->update('payment_bookings', ['status' => 'cancelled'], ['id' => $id]);
            }

            return null;
        });
    }

    /** Called while the event row is locked in the cancellation transaction. */
    public function registrationCancelled(string $registrationId, array $event): void
    {
        $booking = $this->database->fetchAssociative("SELECT * FROM payment_bookings WHERE registration_id = ? AND status = 'confirmed'", [$registrationId]);
        if (false === $booking) {
            return;
        }

        if ($this->canRefundCancellation($event)) {
            $this->requestRefund($booking['id'], 'cancelled');
        } else {
            $this->database->update('payment_bookings', ['status' => 'cancelled_no_refund'], ['id' => $booking['id']]);
        }
    }

    public function cancellationRefundStatus(string $registrationId): ?string
    {
        $status = $this->database->fetchOne(<<<'SQL'
            SELECT status FROM payment_bookings
            WHERE registration_id = ? AND status IN ('refund_pending', 'refunded', 'cancelled_no_refund')
            SQL, [$registrationId]);

        return false === $status ? null : $status;
    }

    public function notification(string $type, array $payment): void
    {
        $expectedStatus = match ($type) {
            'payment.succeeded' => 'succeeded',
            'payment.canceled' => 'canceled',
            default => null,
        };
        if (null === $expectedStatus) {
            return;
        }
        $id = $payment['metadata']['order_id'] ?? null;
        $gatewayId = $payment['id'] ?? null;
        if (!GatewayClient::isUuid($id) || !GatewayClient::isUuid($gatewayId) || $expectedStatus !== ($payment['status'] ?? null)) {
            throw new \UnexpectedValueException('Invalid payment notification.');
        }

        $this->database->transactional(function () use ($id, $gatewayId, $expectedStatus, $payment): void {
            $eventId = $this->database->fetchOne('SELECT event_id FROM payment_bookings WHERE id = ?', [$id]);
            if (false === $eventId) {
                return;
            }
            $event = $this->inventory->lock($eventId);
            $booking = $this->database->fetchAssociative('SELECT * FROM payment_bookings WHERE id = ? FOR UPDATE', [$id]);
            if (null === $event || false === $booking) {
                return;
            }
            if (!GatewayClient::matchesAmount($payment['amount'] ?? null, (int) $booking['amount_minor'])
                || (null !== $booking['gateway_payment_id'] && $booking['gateway_payment_id'] !== $gatewayId)) {
                throw new \UnexpectedValueException('Payment does not match booking.');
            }
            $cancelled = 'cancelled' === $booking['status'];
            if ('pending' !== $booking['status'] && !($cancelled && 'succeeded' === $expectedStatus)) {
                return;
            }

            $this->database->update('payment_bookings', ['gateway_payment_id' => $gatewayId], ['id' => $id]);
            if ('canceled' === $expectedStatus) {
                $this->database->update('payment_bookings', ['status' => 'cancelled'], ['id' => $id]);

                return;
            }

            $captured = $payment['captured_at'] ?? null;
            $capturedAt = \is_string($captured) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $captured, new \DateTimeZone('UTC')) : false;
            if (false === $capturedAt || false !== \DateTimeImmutable::getLastErrors()) {
                throw new \UnexpectedValueException('Gateway capture time is invalid.');
            }
            if ($cancelled) {
                $this->requestRefund($id, 'cancelled');

                return;
            }
            $this->confirm($booking, $event, $capturedAt);
        });
    }

    private function reserve(string $eventId, string $participant): array
    {
        return $this->database->transactional(function () use ($eventId, $participant): array {
            $event = $this->inventory->lock($eventId);
            if (null === $event) {
                return ['error' => 'event_not_found'];
            }
            $now = $this->clock->now();
            $current = $this->database->fetchAssociative(<<<'SQL'
                SELECT * FROM payment_bookings WHERE event_id = ? AND participant_id = ? AND status = 'pending' AND expires_at > ?
                SQL, [$eventId, $participant, EventInventory::timestamp($now)]);
            if (false !== $current) {
                return ['booking' => $current, 'created' => false];
            }
            if (null !== $error = $this->inventory->registrationBlock($event)) {
                return ['error' => $error];
            }
            $amount = (int) $event['price_minor'];
            if ($amount <= 0) {
                return ['error' => 'event_is_free'];
            }
            $email = DemoAccessTokenHandler::emailFor($participant);
            if ($this->hasRegistration($eventId, $email)) {
                return ['error' => 'already_registered'];
            }
            if ($this->inventory->occupied($eventId, $now) >= (int) $event['capacity']) {
                return ['error' => 'sold_out'];
            }

            $expiresAt = $now->add(new \DateInterval('PT15M'));
            $booking = $this->database->fetchAssociative(<<<'SQL'
                INSERT INTO payment_bookings (event_id, participant_id, participant_email, amount_minor, created_at, expires_at)
                VALUES (?, ?, ?, ?, ?, ?) RETURNING *
                SQL, [$eventId, $participant, $email, $amount, EventInventory::timestamp($now), EventInventory::timestamp($expiresAt)]);

            return ['booking' => $booking, 'created' => true];
        });
    }

    private function confirm(array $booking, array $event, \DateTimeImmutable $capturedAt): void
    {
        $id = $booking['id'];
        $eventId = $booking['event_id'];
        $email = $booking['participant_email'];
        $now = $this->clock->now();
        $start = $this->inventory->start($event);
        $otherHold = $this->database->fetchOne(<<<'SQL'
            SELECT 1 FROM payment_bookings
            WHERE event_id = ? AND participant_email = ? AND status = 'pending' AND expires_at > ? AND id <> ?
            LIMIT 1
            SQL, [$eventId, $email, EventInventory::timestamp($now), $id]);
        if (null === $start || $capturedAt >= $start || false !== $otherHold || $this->hasRegistration($eventId, $email)
            || $this->inventory->occupied($eventId, $now, $id) >= (int) $event['capacity']) {
            $this->requestRefund($id, 'no_seat');

            return;
        }

        $registrationId = $this->database->fetchOne(<<<'SQL'
            INSERT INTO registrations (event_id, booked_by_id, participant_email) VALUES (?, ?, ?) RETURNING id
            SQL, [$eventId, $booking['participant_id'], $email]);
        $this->database->update('payment_bookings', ['status' => 'confirmed', 'registration_id' => $registrationId], ['id' => $id]);
        $this->messages->dispatch(new SendRegistrationConfirmation($registrationId));
    }

    private function requestRefund(string $id, string $reason): void
    {
        $this->database->update('payment_bookings', ['status' => 'refund_pending', 'refund_reason' => $reason], ['id' => $id]);
        $this->messages->dispatch(new RefundPaymentBooking($id));
    }

    private function hasRegistration(string $eventId, string $email): bool
    {
        return false !== $this->database->fetchOne('SELECT 1 FROM registrations WHERE event_id = ? AND participant_email = ? AND cancelled_at IS NULL', [$eventId, $email]);
    }

    public function view(array $booking, \DateTimeImmutable $asOf): array
    {
        $expiresAt = new \DateTimeImmutable($booking['expires_at']);
        $status = 'pending' === $booking['status'] && $expiresAt <= $asOf ? 'expired' : $booking['status'];

        return [
            'id' => $booking['id'],
            'status' => $status,
            'amountMinor' => (int) $booking['amount_minor'],
            'expiresAt' => $expiresAt->format('Y-m-d\TH:i:s.vP'),
            'checkoutUrl' => 'pending' === $status && null !== $booking['gateway_payment_id'] ? $this->gateway->checkoutUrl($booking['gateway_payment_id']) : null,
        ];
    }
}
