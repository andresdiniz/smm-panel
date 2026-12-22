<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adiciona checkout de visitante vinculado ao pagamento Pix';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE guest_checkouts (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, service_id INT NOT NULL, order_id INT DEFAULT NULL, target_url VARCHAR(512) NOT NULL, quantity INT NOT NULL, amount_cents BIGINT NOT NULL, created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_GUEST_CHECKOUT_USER (user_id), INDEX IDX_GUEST_CHECKOUT_SERVICE (service_id), UNIQUE INDEX UNIQ_GUEST_CHECKOUT_ORDER (order_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE guest_checkouts ADD CONSTRAINT FK_GUEST_CHECKOUT_USER FOREIGN KEY (user_id) REFERENCES users (id)');
        $this->addSql('ALTER TABLE guest_checkouts ADD CONSTRAINT FK_GUEST_CHECKOUT_SERVICE FOREIGN KEY (service_id) REFERENCES services (id)');
        $this->addSql('ALTER TABLE guest_checkouts ADD CONSTRAINT FK_GUEST_CHECKOUT_ORDER FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE payments ADD guest_checkout_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE payments ADD CONSTRAINT FK_PAYMENT_GUEST_CHECKOUT FOREIGN KEY (guest_checkout_id) REFERENCES guest_checkouts (id) ON DELETE SET NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_PAYMENT_GUEST_CHECKOUT ON payments (guest_checkout_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE payments DROP FOREIGN KEY FK_PAYMENT_GUEST_CHECKOUT');
        $this->addSql('DROP INDEX UNIQ_PAYMENT_GUEST_CHECKOUT ON payments');
        $this->addSql('ALTER TABLE payments DROP guest_checkout_id');
        $this->addSql('ALTER TABLE guest_checkouts DROP FOREIGN KEY FK_GUEST_CHECKOUT_USER');
        $this->addSql('ALTER TABLE guest_checkouts DROP FOREIGN KEY FK_GUEST_CHECKOUT_SERVICE');
        $this->addSql('ALTER TABLE guest_checkouts DROP FOREIGN KEY FK_GUEST_CHECKOUT_ORDER');
        $this->addSql('DROP TABLE guest_checkouts');
    }
}
