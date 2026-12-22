<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222130000 extends AbstractMigration
{
  #[\Override]
  public function getDescription(): string
  {
    return 'When a studio join request was made, so admins see the oldest first';
  }

  #[\Override]
  public function up(Schema $schema): void
  {
    // The server default lets the previous release keep inserting while this one rolls out.
    // Existing requests have no known date: they all get the migration time and keep their id order.
    $this->addSql('ALTER TABLE studio_join_requests ADD COLUMN IF NOT EXISTS created_at DATETIME NOT NULL DEFAULT (UTC_TIMESTAMP())');
  }

  #[\Override]
  public function down(Schema $schema): void
  {
    $this->addSql('ALTER TABLE studio_join_requests DROP COLUMN created_at');
  }
}
