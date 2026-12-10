<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cria asaas_ledger_entries (extrato real importado do Asaas)';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('asaas_ledger_entries');
        $table->addColumn('id', 'bigint', ['autoincrement' => true]);
        $table->addColumn('asaas_id', 'string', ['length' => 64]);
        $table->addColumn('entry_type', 'string', ['length' => 80]);
        $table->addColumn('value_cents', 'bigint');
        $table->addColumn('balance_cents', 'bigint', ['notnull' => false]);
        $table->addColumn('entry_date', 'date_immutable');
        $table->addColumn('description', 'string', ['length' => 255, 'notnull' => false]);
        $table->addColumn('payment_external_id', 'string', ['length' => 64, 'notnull' => false]);
        $table->addColumn('imported_at', 'datetime_immutable');
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['asaas_id'], 'uniq_asaas_ledger_asaas_id');
        $table->addIndex(['entry_date'], 'idx_asaas_ledger_date');
        $table->addIndex(['payment_external_id'], 'idx_asaas_ledger_payment');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('asaas_ledger_entries');
    }
}
