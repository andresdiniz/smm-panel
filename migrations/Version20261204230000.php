<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adiciona users.google_id para login com Google';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD google_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_USERS_GOOGLE_ID ON users (google_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_USERS_GOOGLE_ID ON users');
        $this->addSql('ALTER TABLE users DROP google_id');
    }
}
