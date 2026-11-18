<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Group free registrations by application and make each active seat unique by email';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE registrations RENAME COLUMN participant_id TO booked_by_id');
        $this->addSql('ALTER TABLE registrations ADD participant_email VARCHAR(254), ADD application_id UUID NOT NULL DEFAULT gen_random_uuid()');
        $this->addSql("UPDATE registrations SET participant_email = booked_by_id || '@eventhub.test'");
        $this->addSql('ALTER TABLE registrations ALTER participant_email SET NOT NULL, ADD CONSTRAINT registrations_email_normalized CHECK (participant_email = lower(btrim(participant_email)))');
        $this->addSql('DROP INDEX registrations_one_active_per_participant');
        $this->addSql('CREATE UNIQUE INDEX registrations_one_active_per_email ON registrations (event_id, participant_email) WHERE cancelled_at IS NULL');
        $this->addSql('CREATE INDEX registrations_active_by_email ON registrations (participant_email) WHERE cancelled_at IS NULL');
        $this->addSql('CREATE INDEX registrations_active_by_author ON registrations (booked_by_id) WHERE cancelled_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne(<<<'SQL'
            SELECT CASE WHEN EXISTS (
                SELECT 1 FROM registrations WHERE participant_email <> booked_by_id || '@eventhub.test'
            ) THEN 1 ELSE 0 END
            SQL), 'The old schema cannot represent seats booked for other participants.');

        $this->addSql('DROP INDEX registrations_one_active_per_email');
        $this->addSql('DROP INDEX registrations_active_by_email');
        $this->addSql('DROP INDEX registrations_active_by_author');
        $this->addSql('ALTER TABLE registrations DROP participant_email, DROP application_id');
        $this->addSql('ALTER TABLE registrations RENAME COLUMN booked_by_id TO participant_id');
        $this->addSql('CREATE UNIQUE INDEX registrations_one_active_per_participant ON registrations (event_id, participant_id) WHERE cancelled_at IS NULL');
    }
}
