<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adiciona users.phone e users.phone_updated_at (telefone informado ao adicionar saldo)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD phone VARCHAR(20) DEFAULT NULL, ADD phone_updated_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users DROP phone, DROP phone_updated_at');
    }
}
