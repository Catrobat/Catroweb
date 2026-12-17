<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215140000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'Since when an account is unverified because its email address changed';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    $this->addSql('ALTER TABLE fos_user ADD COLUMN IF NOT EXISTS unverified_since DATETIME DEFAULT NULL');
    // Nobody knows which of these just changed their address: all get the full time from now on.
    $this->addSql('UPDATE fos_user SET unverified_since = UTC_TIMESTAMP() WHERE verified = 0');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE fos_user DROP COLUMN unverified_since');
  }
}
