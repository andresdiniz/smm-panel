<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adiciona services.refill_supported (NULL = desconhecido)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE services ADD refill_supported TINYINT(1) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE services DROP refill_supported');
    }
}
