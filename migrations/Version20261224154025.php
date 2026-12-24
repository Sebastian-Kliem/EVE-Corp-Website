<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Killmail values fixed at sync time and archive of completed performance ledger days.
 */
final class Version20261224154025 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add killmail valuation and performance ledger archive';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE performance_ledger_archive_entry (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, date DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', character_name VARCHAR(255) NOT NULL, category VARCHAR(32) NOT NULL, type_id INT NOT NULL, type_name VARCHAR(255) NOT NULL, quantity DOUBLE PRECISION NOT NULL, price DOUBLE PRECISION NOT NULL, total_value DOUBLE PRECISION NOT NULL, is_wallet TINYINT(1) DEFAULT 0 NOT NULL, INDEX idx_ledger_archive_user_date (user_id, date), INDEX IDX_FC766A2EA76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE performance_ledger_archive_entry ADD CONSTRAINT FK_FC766A2EA76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE eve_killmail ADD total_value DOUBLE PRECISION DEFAULT NULL, ADD item_prices JSON DEFAULT NULL COMMENT \'(DC2Type:json)\'');
        $this->addSql('ALTER TABLE performance_ledger_snapshot ADD archived_until DATE DEFAULT NULL COMMENT \'(DC2Type:date_immutable)\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE performance_ledger_archive_entry DROP FOREIGN KEY FK_FC766A2EA76ED395');
        $this->addSql('DROP TABLE performance_ledger_archive_entry');
        $this->addSql('ALTER TABLE eve_killmail DROP total_value, DROP item_prices');
        $this->addSql('ALTER TABLE performance_ledger_snapshot DROP archived_until');
    }
}
