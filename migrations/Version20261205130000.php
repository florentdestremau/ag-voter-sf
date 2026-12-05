<?php

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Participant: claimed_at (nom pris par une personne). Les participants existants sont considérés comme pris.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE participant ADD COLUMN claimed_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE participant SET claimed_at = joined_at');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE participant DROP COLUMN claimed_at');
    }
}
