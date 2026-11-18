<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Assign organizers to events and index the active participant roster';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_inventory ADD organizer_id VARCHAR(100) DEFAULT NULL');
        $this->addSql('CREATE INDEX event_inventory_by_organizer ON event_inventory (organizer_id) WHERE organizer_id IS NOT NULL');
        $this->addSql('CREATE INDEX registrations_active_roster ON registrations (event_id, created_at, id) WHERE cancelled_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX registrations_active_roster');
        $this->addSql('DROP INDEX event_inventory_by_organizer');
        $this->addSql('ALTER TABLE event_inventory DROP organizer_id');
    }
}
