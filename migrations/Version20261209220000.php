<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adiciona orders.provider_cost_cents e orders.provider_cost_estimated; estima o custo dos pedidos antigos';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD provider_cost_cents BIGINT DEFAULT NULL, ADD provider_cost_estimated TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql(
            'UPDATE orders o INNER JOIN services s ON s.id = o.service_id '
            . 'SET o.provider_cost_cents = ROUND(o.amount_cents / (1 + s.profit_percent / 100)), o.provider_cost_estimated = 1 '
            . 'WHERE s.profit_percent IS NOT NULL AND o.provider_cost_cents IS NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP provider_cost_cents, DROP provider_cost_estimated');
    }
}
