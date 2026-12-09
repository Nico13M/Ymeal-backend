<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126233323 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute is_draft et steps pour la gestion des brouillons de recettes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE recipe ADD is_draft BOOLEAN DEFAULT false NOT NULL'
        );

        $this->addSql(
            'ALTER TABLE recipe ADD steps JSON DEFAULT NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recipe DROP is_draft');
        $this->addSql('ALTER TABLE recipe DROP steps');
    }
}
