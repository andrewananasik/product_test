<?php

declare(strict_types=1);

namespace App\Payment;

use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class RefundPaymentBookingHandler
{
    public function __construct(private Connection $database, private GatewayClient $gateway, private MessageBusInterface $messages)
    {
    }

    public function __invoke(RefundPaymentBooking $message): void
    {
        $booking = $this->database->fetchAssociative("SELECT * FROM payment_bookings WHERE id = ? AND status = 'refund_pending'", [$message->bookingId]);
        if (false === $booking) {
            return;
        }

        $refundId = $this->gateway->refund($booking);
        $this->database->transactional(function () use ($message, $refundId): void {
            $affected = $this->database->executeStatement(<<<'SQL'
                UPDATE payment_bookings SET status = 'refunded', gateway_refund_id = ? WHERE id = ? AND status = 'refund_pending'
                SQL, [$refundId, $message->bookingId]);
            if (1 === $affected) {
                $this->messages->dispatch(new SendRefundNotice($message->bookingId));
            }
        });
    }
}
