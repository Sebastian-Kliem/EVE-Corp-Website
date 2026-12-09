<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Station fees: members, pauses, monthly rates and payments.
 */
final class Version20261209125131 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add station fee management';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE station_fee_member (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, start_month DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX UNIQ_STATION_FEE_MEMBER_USER (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE station_fee_pause (id INT AUTO_INCREMENT NOT NULL, member_id INT NOT NULL, start_month DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', end_month DATE DEFAULT NULL COMMENT \'(DC2Type:date_immutable)\', INDEX IDX_E61190D47597D3FE (member_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE station_fee_payment (id INT AUTO_INCREMENT NOT NULL, member_id INT NOT NULL, created_by_id INT DEFAULT NULL, amount BIGINT NOT NULL, paid_at DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', note VARCHAR(255) DEFAULT NULL, source VARCHAR(16) NOT NULL, journal_ref_id BIGINT DEFAULT NULL, created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX UNIQ_STATION_FEE_PAYMENT_JOURNAL (journal_ref_id), INDEX IDX_8DA259107597D3FE (member_id), INDEX IDX_8DA25910B03A8386 (created_by_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE station_fee_rate (id INT AUTO_INCREMENT NOT NULL, created_by_id INT DEFAULT NULL, amount BIGINT NOT NULL, valid_from DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX UNIQ_STATION_FEE_RATE_VALID_FROM (valid_from), INDEX IDX_3A60E997B03A8386 (created_by_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE station_fee_member ADD CONSTRAINT FK_2FD0F972A76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE station_fee_pause ADD CONSTRAINT FK_E61190D47597D3FE FOREIGN KEY (member_id) REFERENCES station_fee_member (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE station_fee_payment ADD CONSTRAINT FK_8DA259107597D3FE FOREIGN KEY (member_id) REFERENCES station_fee_member (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE station_fee_payment ADD CONSTRAINT FK_8DA25910B03A8386 FOREIGN KEY (created_by_id) REFERENCES `user` (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE station_fee_rate ADD CONSTRAINT FK_3A60E997B03A8386 FOREIGN KEY (created_by_id) REFERENCES `user` (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE station_fee_member DROP FOREIGN KEY FK_2FD0F972A76ED395');
        $this->addSql('ALTER TABLE station_fee_pause DROP FOREIGN KEY FK_E61190D47597D3FE');
        $this->addSql('ALTER TABLE station_fee_payment DROP FOREIGN KEY FK_8DA259107597D3FE');
        $this->addSql('ALTER TABLE station_fee_payment DROP FOREIGN KEY FK_8DA25910B03A8386');
        $this->addSql('ALTER TABLE station_fee_rate DROP FOREIGN KEY FK_3A60E997B03A8386');
        $this->addSql('DROP TABLE station_fee_member');
        $this->addSql('DROP TABLE station_fee_pause');
        $this->addSql('DROP TABLE station_fee_payment');
        $this->addSql('DROP TABLE station_fee_rate');
    }
}
