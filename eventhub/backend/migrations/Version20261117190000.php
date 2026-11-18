<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Identify events managed by the Bitrix catalog sync';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_inventory ADD bitrix_managed BOOLEAN NOT NULL DEFAULT FALSE');
        $this->addSql("UPDATE event_inventory SET bitrix_managed = TRUE WHERE event_id IN ('demo-one-seat', 'demo-paid-one-seat') AND content IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_inventory DROP bitrix_managed');
    }
}
