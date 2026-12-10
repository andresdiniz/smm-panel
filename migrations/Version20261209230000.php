<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cria admin_audit_logs e adiciona orders.partial_refund_cents';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD partial_refund_cents BIGINT DEFAULT NULL');

        $table = $schema->createTable('admin_audit_logs');
        $table->addColumn('id', 'bigint', ['autoincrement' => true]);
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('admin_id', 'integer', ['notnull' => false]);
        $table->addColumn('admin_email', 'string', ['length' => 180]);
        $table->addColumn('http_method', 'string', ['length' => 10]);
        $table->addColumn('route', 'string', ['length' => 120, 'notnull' => false]);
        $table->addColumn('path', 'string', ['length' => 255]);
        $table->addColumn('status_code', 'smallint');
        $table->addColumn('ip', 'string', ['length' => 45, 'notnull' => false]);
        $table->addColumn('payload', 'text', ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['created_at'], 'idx_admin_audit_created');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP partial_refund_cents');
        $schema->dropTable('admin_audit_logs');
    }
}
