<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223150000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Hashed emails of deleted suspended accounts, so that deleting an account does not end its suspension';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('CREATE TABLE suspended_email (email_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, INDEX idx_suspended_email_expires (expires_at), PRIMARY KEY (email_hash)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('DROP TABLE suspended_email');
  }
}
