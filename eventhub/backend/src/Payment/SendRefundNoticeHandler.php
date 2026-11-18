<?php

declare(strict_types=1);

namespace App\Payment;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

#[AsMessageHandler]
final readonly class SendRefundNoticeHandler
{
    public function __construct(
        private Connection $database,
        private MailerInterface $mailer,
        #[Autowire(env: 'EVENTHUB_MAIL_FROM')] private string $sender,
    ) {
    }

    public function __invoke(SendRefundNotice $message): void
    {
        $booking = $this->database->fetchAssociative(<<<'SQL'
            SELECT booking.participant_email, booking.refund_reason, event.event_id, event.content->>'title' AS title
            FROM payment_bookings AS booking JOIN event_inventory AS event ON event.event_id = booking.event_id
            WHERE booking.id = ? AND booking.status = 'refunded'
            SQL, [$message->bookingId]);
        if (false === $booking) {
            return;
        }

        $title = $booking['title'] ?: $booking['event_id'];
        $text = 'no_seat' === $booking['refund_reason']
            ? "Извините, мы не смогли подтвердить место на мероприятии «{$title}». Платёж возвращён полностью."
            : "Запись на мероприятие «{$title}» отменена. Платёж возвращён полностью.";
        $email = (new Email())->from($this->sender)->to($booking['participant_email'])
            ->subject('Возврат оплаты: '.$title)->text($text);
        $email->getHeaders()->addIdHeader('Message-ID', 'refund-'.$message->bookingId.'@eventhub.test');
        $this->mailer->send($email);
    }
}
