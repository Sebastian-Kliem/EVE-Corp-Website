<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204173814 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store precalculated performance ledger per user';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE performance_ledger_snapshot (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, ledger JSON NOT NULL COMMENT \'(DC2Type:json)\', range_start DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', calculated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX UNIQ_DB8F2EA3A76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE performance_ledger_snapshot ADD CONSTRAINT FK_DB8F2EA3A76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE performance_ledger_snapshot DROP FOREIGN KEY FK_DB8F2EA3A76ED395');
        $this->addSql('DROP TABLE performance_ledger_snapshot');
    }
}
