<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230053042 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Studio comment notifications know their comment and are deleted with it';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    // The new column is empty, so there is nothing to check. Without the check the table is not locked for writes.
    $this->addSql('SET FOREIGN_KEY_CHECKS = 0');
    $this->addSql('ALTER TABLE CatroNotification ADD COLUMN IF NOT EXISTS studio_comment_id CHAR(36) DEFAULT NULL, ADD INDEX IF NOT EXISTS IDX_22087FCA7639E089 (studio_comment_id), ADD CONSTRAINT FK_22087FCA7639E089 FOREIGN KEY IF NOT EXISTS (studio_comment_id) REFERENCES user_comment (id) ON DELETE CASCADE');
    $this->addSql('SET FOREIGN_KEY_CHECKS = 1');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE CatroNotification DROP FOREIGN KEY FK_22087FCA7639E089');
    $this->addSql('DROP INDEX IDX_22087FCA7639E089 ON CatroNotification');
    $this->addSql('ALTER TABLE CatroNotification DROP studio_comment_id');
  }
}
