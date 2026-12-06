<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * PI plans of a user (planets and production lines as JSON).
 */
final class Version20261206173253 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add PI plans planned on material level';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE pi_plan (id INT AUTO_INCREMENT NOT NULL, user_id INT NOT NULL, name VARCHAR(100) NOT NULL, planets JSON NOT NULL COMMENT \'(DC2Type:json)\', created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_18A28DBCA76ED395 (user_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE pi_plan ADD CONSTRAINT FK_18A28DBCA76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pi_plan DROP FOREIGN KEY FK_18A28DBCA76ED395');
        $this->addSql('DROP TABLE pi_plan');
    }
}
