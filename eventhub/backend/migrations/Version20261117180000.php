<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track timed holds, gateway payments and refunds for paid registrations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE payment_bookings (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                event_id VARCHAR(100) NOT NULL REFERENCES event_inventory (event_id),
                participant_id VARCHAR(180) NOT NULL,
                participant_email VARCHAR(254) NOT NULL,
                amount_minor INTEGER NOT NULL CHECK (amount_minor > 0),
                status VARCHAR(24) NOT NULL DEFAULT 'pending' CHECK (status IN (
                    'pending', 'confirmed', 'cancelled', 'cancelled_no_refund', 'refund_pending', 'refunded'
                )),
                created_at TIMESTAMPTZ NOT NULL,
                expires_at TIMESTAMPTZ NOT NULL CHECK (expires_at > created_at),
                gateway_payment_id UUID UNIQUE,
                gateway_refund_id UUID UNIQUE,
                registration_id UUID UNIQUE REFERENCES registrations (id),
                refund_reason VARCHAR(24) CHECK (refund_reason IN ('no_seat', 'cancelled'))
            )
            SQL);
        $this->addSql("CREATE INDEX payment_bookings_pending_event ON payment_bookings (event_id, expires_at) WHERE status = 'pending'");
        $this->addSql('CREATE INDEX payment_bookings_participant ON payment_bookings (event_id, participant_id, created_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM payment_bookings') > 0, 'Archive payment history before rolling back.');
        $this->addSql('DROP TABLE payment_bookings');
    }
}
