<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store event content and publication status from Bitrix';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_inventory ADD content JSONB DEFAULT NULL, ADD published BOOLEAN NOT NULL DEFAULT TRUE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event_inventory DROP content, DROP published');
    }
}
