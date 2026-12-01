<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201140902 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add fitting sharing consent per user and mark imported fittings';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE fitting ADD imported TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE user ADD share_fittings TINYINT(1) DEFAULT 0 NOT NULL');
        // So far only the in-game import created fittings that have in-game copies
        $this->addSql('UPDATE fitting f SET f.imported = 1 WHERE EXISTS (SELECT 1 FROM fitting_ingame_copy c WHERE c.fitting_id = f.id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE `user` DROP share_fittings');
        $this->addSql('ALTER TABLE fitting DROP imported');
    }
}
