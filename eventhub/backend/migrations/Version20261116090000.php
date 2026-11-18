<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261116090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create event capacity and free registrations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE event_inventory (
                event_id VARCHAR(100) PRIMARY KEY,
                capacity INTEGER NOT NULL CHECK (capacity >= 0)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE registrations (
                id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
                event_id VARCHAR(100) NOT NULL REFERENCES event_inventory (event_id),
                participant_id VARCHAR(180) NOT NULL,
                created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                cancelled_at TIMESTAMPTZ
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE UNIQUE INDEX registrations_one_active_per_participant
            ON registrations (event_id, participant_id)
            WHERE cancelled_at IS NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE registrations');
        $this->addSql('DROP TABLE event_inventory');
    }
}
