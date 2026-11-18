<?php

declare(strict_types=1);

namespace App\Registration;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

#[AsMessageHandler]
final readonly class SendRegistrationConfirmationHandler
{
    public function __construct(
        private Connection $database,
        private MailerInterface $mailer,
        #[Autowire(env: 'EVENTHUB_MAIL_FROM')] private string $sender,
        #[Autowire(env: 'EVENTHUB_PUBLIC_URL')] private string $publicUrl,
    ) {
    }

    public function __invoke(SendRegistrationConfirmation $message): void
    {
        $registration = $this->database->fetchAssociative(<<<'SQL'
            SELECT registration.participant_email, registration.event_id, event.content->>'title' AS title
            FROM registrations AS registration
            JOIN event_inventory AS event ON event.event_id = registration.event_id
            WHERE registration.id = ? AND registration.cancelled_at IS NULL
            SQL, [$message->registrationId]);
        if (false === $registration) {
            return;
        }

        $title = $registration['title'] ?: $registration['event_id'];
        $url = rtrim($this->publicUrl, '/').'/events/'.rawurlencode($registration['event_id']);
        $email = (new Email())
            ->from($this->sender)
            ->to($registration['participant_email'])
            ->subject('Запись подтверждена: '.$title)
            ->text("Для вас забронировано место на мероприятие «{$title}».\n\nСтраница мероприятия: {$url}");
        $email->getHeaders()->addIdHeader('Message-ID', $message->registrationId.'@eventhub.test');
        $this->mailer->send($email);
    }
}
