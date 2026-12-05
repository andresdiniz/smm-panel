<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cria tabela de chaves de API';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_tokens (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, token_hash VARCHAR(64) NOT NULL, name VARCHAR(100) NOT NULL, created_at DATETIME NOT NULL COMMENT "(DC2Type:datetime_immutable)", last_used_at DATETIME DEFAULT NULL COMMENT "(DC2Type:datetime_immutable)", revoked_at DATETIME DEFAULT NULL COMMENT "(DC2Type:datetime_immutable)", UNIQUE INDEX UNIQ_API_TOKENS_HASH (token_hash), INDEX IDX_API_TOKENS_USER (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE api_tokens ADD CONSTRAINT FK_API_TOKENS_USER FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE api_tokens');
    }
}
