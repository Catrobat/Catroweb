<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217170000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Keep studio members and bans when the admin who let them in deletes their account';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE studio_user DROP FOREIGN KEY IF EXISTS FK_EC686DD1AC74095A');
    $this->addSql('ALTER TABLE studio_user CHANGE activity activity CHAR(36) DEFAULT NULL');
    $this->addSql('ALTER TABLE studio_user ADD CONSTRAINT FK_EC686DD1AC74095A FOREIGN KEY (activity) REFERENCES studio_activity (id) ON DELETE SET NULL');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    // The column stays nullable: members whose activity is gone cannot get it back.
    $this->addSql('ALTER TABLE studio_user DROP FOREIGN KEY IF EXISTS FK_EC686DD1AC74095A');
    $this->addSql('ALTER TABLE studio_user ADD CONSTRAINT FK_EC686DD1AC74095A FOREIGN KEY (activity) REFERENCES studio_activity (id) ON DELETE CASCADE');
  }
}
